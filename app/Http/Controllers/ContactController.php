<?php

namespace App\Http\Controllers;

use App\Contact\ContactRequests;
use App\Http\Support\ClientIp;
use App\Http\Support\ContactRateLimit;
use App\Http\Support\ServerFn;
use App\Security\Turnstile;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The "Get in touch" form on the home page. */
final class ContactController
{
    /** The public Turnstile site key for the browser (null while the check is off). */
    public function turnstileConfig(Turnstile $turnstile): Response
    {
        return ServerFn::json(['siteKey' => $turnstile->siteKey()]);
    }

    public function submit(Request $request, ContactRequests $contacts, ContactRateLimit $limit, Turnstile $turnstile): Response
    {
        $clientIp = ClientIp::resolveWithSource(
            $request->server->get('REMOTE_ADDR'),
            fn (string $name) => $request->headers->get($name),
        )['ip'];
        $retryAfter = $limit->attempt($clientIp);
        if ($retryAfter !== null) {
            $response = ServerFn::json(['message' => ContactRateLimit::MESSAGE], 429);
            $response->headers->set('Retry-After', (string) $retryAfter);

            return $response;
        }

        [$human, $passCookie] = $turnstile->gate($request, 'contact', $clientIp, false);
        if (! $human) {
            return ServerFn::json(['message' => Turnstile::MESSAGE], 403);
        }
        $raw = json_decode($request->getContent(), true);
        $response = ServerFn::respond(fn () => $contacts->submit(is_array($raw) ? $raw : []));
        if ($passCookie !== null) {
            $response->headers->setCookie($passCookie);
        }

        return $response;
    }
}
