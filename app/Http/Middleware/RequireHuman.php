<?php

namespace App\Http\Middleware;

use App\Http\Support\ClientIp;
use App\Http\Support\ServerFn;
use App\Security\Turnstile;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cloudflare Turnstile on a server function: route middleware "human:<action>"
 * (fresh token every time) or "human:<action>,pass" (a valid human pass is
 * enough). Does nothing while Turnstile is off.
 */
final class RequireHuman
{
    public function __construct(private readonly Turnstile $turnstile) {}

    public function handle(Request $request, Closure $next, string $action, string $mode = 'fresh'): Response
    {
        $clientIp = ClientIp::resolveWithSource(
            $request->server->get('REMOTE_ADDR'),
            fn (string $name) => $request->headers->get($name),
        )['ip'];
        [$human, $passCookie] = $this->turnstile->gate($request, $action, $clientIp, $mode === 'pass');
        if (! $human) {
            return ServerFn::json(['code' => 'TURNSTILE_REQUIRED', 'message' => Turnstile::MESSAGE], 403);
        }
        $response = $next($request);
        if ($passCookie !== null) {
            $response->headers->setCookie($passCookie);
        }

        return $response;
    }
}
