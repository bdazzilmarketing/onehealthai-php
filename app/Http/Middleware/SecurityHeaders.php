<?php

namespace App\Http\Middleware;

use App\Security\Turnstile;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Browser security headers on every response (port of
 * src/lib/security-headers.ts).
 *
 * script-src keeps 'unsafe-inline' because the page shell carries inline
 * start-up scripts. Everything else is same-origin only (fonts are served from
 * this site). A header the route already set (for example a stricter one on
 * file downloads) is left as it is, except Referrer-Policy: password and invite
 * links carry one-time tokens, so the page address must never reach another
 * site, and that header is always set here.
 *
 * While the Cloudflare Turnstile check is on, its script and frame origin
 * (challenges.cloudflare.com) is added to script-src and frame-src.
 */
final class SecurityHeaders
{
    public const CONTENT_SECURITY_POLICY = "default-src 'self'; script-src 'self' 'unsafe-inline'; "
        ."style-src 'self' 'unsafe-inline'; font-src 'self' data:; "
        ."img-src 'self' data: blob:; connect-src 'self'; worker-src 'self' blob:; object-src 'none'; "
        ."base-uri 'self'; form-action 'self'; frame-ancestors 'none'";

    public const HEADERS = [
        'content-security-policy' => self::CONTENT_SECURITY_POLICY,
        'strict-transport-security' => 'max-age=31536000; includeSubDomains',
        'x-content-type-options' => 'nosniff',
        'x-frame-options' => 'DENY',
        'referrer-policy' => 'strict-origin-when-cross-origin',
        'permissions-policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
        'cross-origin-opener-policy' => 'same-origin',
    ];

    /** The policy with the Turnstile origin allowed for scripts and frames. */
    public static function withTurnstile(string $policy): string
    {
        $origin = Turnstile::SCRIPT_ORIGIN;
        $policy = str_replace("script-src 'self' 'unsafe-inline';", "script-src 'self' 'unsafe-inline' {$origin};", $policy);

        return str_replace("object-src 'none';", "frame-src {$origin}; object-src 'none';", $policy);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = self::HEADERS;
        if (app(Turnstile::class)->enabled()) {
            $headers['content-security-policy'] = self::withTurnstile(self::CONTENT_SECURITY_POLICY);
        }
        foreach ($headers as $name => $value) {
            if ($name === 'referrer-policy' || ! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }
}
