<?php

namespace App\Http\Controllers;

use App\Contact\ContactRequests;
use App\Http\Support\ClientIp;
use App\Http\Support\ContactRateLimit;
use App\Http\Support\ServerFn;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The "Get in touch" form on the home page. */
final class ContactController
{
    public function submit(Request $request, ContactRequests $contacts, ContactRateLimit $limit): Response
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

        return ServerFn::respond(function () use ($request, $contacts) {
            $raw = json_decode($request->getContent(), true);

            return $contacts->submit(is_array($raw) ? $raw : []);
        });
    }
}
