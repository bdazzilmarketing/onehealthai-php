<?php

namespace App\Security;

use App\Auth\Crypto;
use Illuminate\Support\Facades\Http;

/**
 * Cloudflare Turnstile bot check on the public forms (the calculator and the
 * "Get in touch" form). The browser shows the widget and sends its token with
 * the form; the token is checked here with Cloudflare's siteverify API before
 * anything is stored or sent.
 *
 * Off while TURNSTILE_SITE_KEY and TURNSTILE_SECRET_KEY are both empty. As soon
 * as either is set the check is on and fails closed: a missing secret, an
 * unreachable Cloudflare, a reused or expired token, a token from another
 * form or another hostname is refused.
 */
final class Turnstile
{
    public const SCRIPT_ORIGIN = 'https://challenges.cloudflare.com';

    public const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    public const MESSAGE = 'Please complete the security check and try again.';

    /** Longest token Cloudflare issues. */
    public const MAX_TOKEN_LENGTH = 2048;

    /** Form names, sent as the widget "action" and required back from siteverify. */
    public const ACTIONS = ['calculator', 'contact'];

    /** @param  \Closure(string): mixed  $env */
    public function __construct(private readonly \Closure $env) {}

    private function setting(string $name): string
    {
        return trim((string) (($this->env)($name) ?? ''));
    }

    public function enabled(): bool
    {
        return $this->setting('TURNSTILE_SITE_KEY') !== '' || $this->setting('TURNSTILE_SECRET_KEY') !== '';
    }

    /** The public site key the browser needs, or null while the check is off. */
    public function siteKey(): ?string
    {
        return $this->enabled() ? $this->setting('TURNSTILE_SITE_KEY') : null;
    }

    /**
     * Hostnames a token may come from: TURNSTILE_HOSTNAMES (comma-separated),
     * else the host of PUBLIC_SITE_URL. Empty means any hostname of the widget.
     *
     * @return list<string>
     */
    public function hostnames(): array
    {
        $list = $this->setting('TURNSTILE_HOSTNAMES');
        if ($list === '') {
            $host = parse_url($this->setting('PUBLIC_SITE_URL'), PHP_URL_HOST);
            $list = is_string($host) ? $host : '';
        }

        return array_values(array_filter(array_map(fn ($h) => strtolower(trim($h)), explode(',', $list))));
    }

    /** True when the form may go ahead: the check is off, or the token is valid for this form. */
    public function passes(mixed $token, string $action, ?string $clientIp): bool
    {
        if (! $this->enabled()) {
            return true;
        }
        $secret = $this->setting('TURNSTILE_SECRET_KEY');
        if ($secret === '' || $this->setting('TURNSTILE_SITE_KEY') === '') {
            error_log('[turnstile] TURNSTILE_SITE_KEY and TURNSTILE_SECRET_KEY must both be set; form refused');

            return false;
        }
        if (! is_string($token) || $token === '' || strlen($token) > self::MAX_TOKEN_LENGTH) {
            return false;
        }

        try {
            $response = Http::asForm()->timeout(10)->connectTimeout(5)->post(self::VERIFY_URL, array_filter([
                'secret' => $secret,
                'response' => $token,
                'remoteip' => $clientIp,
                'idempotency_key' => Crypto::uuid(),
            ], fn ($value) => $value !== null));
        } catch (\Throwable $error) {
            error_log('[turnstile] siteverify unreachable: '.$error::class);

            return false;
        }
        $result = $response->json();
        if (! $response->successful() || ! is_array($result)) {
            error_log('[turnstile] siteverify answered HTTP '.$response->status());

            return false;
        }
        if (($result['success'] ?? false) !== true) {
            $codes = array_filter((array) ($result['error-codes'] ?? []), 'is_string');
            // A wrong or missing secret is a server setting problem, not a visitor's.
            if (array_intersect($codes, ['missing-input-secret', 'invalid-input-secret']) !== []) {
                error_log('[turnstile] TURNSTILE_SECRET_KEY was refused by Cloudflare');
            }

            return false;
        }
        if (($result['action'] ?? null) !== $action) {
            return false;
        }
        $hostnames = $this->hostnames();

        return $hostnames === [] || in_array(strtolower((string) ($result['hostname'] ?? '')), $hostnames, true);
    }
}
