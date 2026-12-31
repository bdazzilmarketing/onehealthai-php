<?php

namespace App\Security;

use App\Auth\Crypto;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Cloudflare Turnstile bot check (client finding 8). The browser shows the
 * widget and sends its token with the request (body field turnstileToken or
 * header X-Turnstile-Token); the token is checked here with Cloudflare's
 * siteverify API before anything is stored, sent or checked.
 *
 * Forms that start something (calculator, contact form, sign-in, password
 * links) need a fresh token every time. Steps that follow (the AI chat,
 * two-step sign-in, two-step setup, password change) also accept a "human
 * pass": a short-lived signed HttpOnly cookie issued after any successful
 * check, bound to the caller's address, so a visitor is not challenged on
 * every message.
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
    public const ACTIONS = ['calculator', 'contact', 'ai', 'signin', 'password', 'account'];

    public const TOKEN_HEADER = 'X-Turnstile-Token';

    public const PASS_COOKIE = 'oh_human';

    public const PASS_SECONDS = 30 * 60;

    /**
     * Staff authentication endpoints (finding 8 list): [action, accepts the human pass].
     */
    public const AUTH_PATHS = [
        '/sign-in/email' => ['signin', false],
        '/reset-password' => ['password', false],
        '/change-password' => ['account', true],
        '/two-factor/enable' => ['account', true],
        '/two-factor/verify-totp' => ['account', true],
        '/two-factor/verify-backup-code' => ['account', true],
    ];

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

    private function passSignature(int $expires, ?string $clientIp): string
    {
        $key = hash_hmac('sha256', 'turnstile-human-pass', (string) config('app.key'), true);

        return hash_hmac('sha256', $expires.'|'.($clientIp ?? 'unknown'), $key);
    }

    /** True for an unexpired pass issued to this caller's address. */
    public function passValid(?string $cookie, ?string $clientIp): bool
    {
        if (! is_string($cookie) || preg_match('/^(\d{10})\.([0-9a-f]{64})\z/', $cookie, $m) !== 1) {
            return false;
        }
        $expires = (int) $m[1];

        return $expires > now()->getTimestamp() && $expires <= now()->getTimestamp() + self::PASS_SECONDS
            && hash_equals($this->passSignature($expires, $clientIp), $m[2]);
    }

    public function passCookie(?string $clientIp, bool $secure): Cookie
    {
        $expires = now()->getTimestamp() + self::PASS_SECONDS;

        return Cookie::create(self::PASS_COOKIE, $expires.'.'.$this->passSignature($expires, $clientIp), $expires, '/api', null, $secure, true, false, Cookie::SAMESITE_STRICT);
    }

    /**
     * Checks one request. Returns [allowed, cookie to set]: a pass cookie is
     * issued after every successful token check.
     *
     * @return array{0: bool, 1: ?Cookie}
     */
    public function gate(Request $request, string $action, ?string $clientIp, bool $acceptsPass): array
    {
        if (! $this->enabled()) {
            return [true, null];
        }
        if ($acceptsPass && $this->passValid($request->cookies->get(self::PASS_COOKIE), $clientIp)) {
            return [true, null];
        }
        $token = $request->headers->get(self::TOKEN_HEADER);
        if ($token === null || $token === '') {
            $body = json_decode($request->getContent(), true);
            $token = is_array($body) ? ($body['turnstileToken'] ?? null) : null;
        }
        if (! $this->passes($token, $action, $clientIp)) {
            return [false, null];
        }

        return [true, $this->passCookie($clientIp, $request->isSecure())];
    }
}
