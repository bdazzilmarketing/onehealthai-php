<?php

namespace Tests\Feature;

use App\Contact\ContactRequests;
use App\Http\Middleware\SecurityHeaders;
use App\Mail\TemplateMailer;
use App\Security\Turnstile;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Client finding 8 (2026-12-30, answered 2026-12-31): Cloudflare Turnstile on the public forms. */
final class TurnstileTest extends TestCase
{
    public static int $sent = 0;

    /** @var array{0: array, 1: int} */
    private static array $answer = [[], 200];

    private int $caller = 30;

    protected function setUp(): void
    {
        parent::setUp();
        self::$sent = 0;
        config([
            'onehealth.env.TURNSTILE_SITE_KEY' => '0x4AAAAAAAsite',
            'onehealth.env.TURNSTILE_SECRET_KEY' => '0x4AAAAAAAsecret',
            'onehealth.env.PUBLIC_SITE_URL' => 'https://calc.example.com',
            'onehealth.env.CONTACT_FORM_RECIPIENT' => 'team@example.com',
            'onehealth.env.TRUSTED_PROXY_MODE' => 'direct',
        ]);
        $this->app->singleton(TemplateMailer::class, fn () => new class implements TemplateMailer
        {
            public function send(string $template, string $to, array $templateData, ?string $idempotencyKey = null, ?string $replyTo = null): bool
            {
                TurnstileTest::$sent++;

                return true;
            }
        });
        foreach ([Turnstile::class, ContactRequests::class] as $class) {
            $this->app->forgetInstance($class);
        }
    }

    private function cloudflare(array $answer, int $status = 200): void
    {
        self::$answer = [$answer, $status];
        Http::fake([Turnstile::VERIFY_URL => fn () => Http::response(self::$answer[0], self::$answer[1])]);
    }

    private function contact(?string $token, bool $sameCaller = false)
    {
        $ip = '198.51.100.'.($sameCaller ? 30 : $this->caller++);

        return $this->call('POST', '/api/fn/submitContactForm', [], [], [],
            ['REMOTE_ADDR' => $ip, 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/json'],
            json_encode(['name' => 'Jane', 'email' => 'jane@example.com'] + ($token === null ? [] : ['turnstileToken' => $token])));
    }

    public function test_a_valid_token_lets_the_form_through_and_is_checked_with_the_secret(): void
    {
        $this->cloudflare(['success' => true, 'action' => 'contact', 'hostname' => 'calc.example.com']);
        $this->contact('token-1')->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSame(1, self::$sent);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === Turnstile::VERIFY_URL
            && $r['secret'] === '0x4AAAAAAAsecret' && $r['response'] === 'token-1' && $r['remoteip'] === '198.51.100.30'
            && is_string($r['idempotency_key']));
    }

    public function test_missing_failed_wrong_form_or_wrong_host_tokens_are_refused(): void
    {
        $this->cloudflare(['success' => true, 'action' => 'contact', 'hostname' => 'calc.example.com']);
        $this->contact(null)->assertStatus(403)->assertExactJson(['message' => Turnstile::MESSAGE]);
        $this->contact(str_repeat('a', 2049))->assertStatus(403);

        $this->cloudflare(['success' => false, 'error-codes' => ['timeout-or-duplicate']]);
        $this->contact('reused')->assertStatus(403);

        $this->cloudflare(['success' => true, 'action' => 'calculator', 'hostname' => 'calc.example.com']);
        $this->contact('from-calculator')->assertStatus(403);

        $this->cloudflare(['success' => true, 'action' => 'contact', 'hostname' => 'evil.example']);
        $this->contact('other-site')->assertStatus(403);

        $this->cloudflare(['error' => 'down'], 500);
        $this->contact('cloudflare-down')->assertStatus(403);

        Http::fake(fn () => throw new ConnectionException('no route'));
        $this->contact('no-network')->assertStatus(403);

        $this->assertSame(0, self::$sent);
    }

    public function test_only_one_key_set_fails_closed(): void
    {
        config(['onehealth.env.TURNSTILE_SECRET_KEY' => '']);
        $this->cloudflare(['success' => true, 'action' => 'contact', 'hostname' => 'calc.example.com']);
        $this->contact('token')->assertStatus(403);
        Http::assertNothingSent();
    }

    public function test_the_calculator_needs_a_token_too(): void
    {
        $this->cloudflare(['success' => false, 'error-codes' => ['invalid-input-response']]);
        $this->call('POST', '/api/fn/calculateEstimate', [], [], [],
            ['REMOTE_ADDR' => '198.51.100.31', 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/json'],
            json_encode(['selection' => [], 'lead' => [], 'turnstileToken' => 'bad']))
            ->assertStatus(403)->assertExactJson(['message' => Turnstile::MESSAGE]);
        Http::assertSent(fn (HttpRequest $r) => $r['response'] === 'bad');
    }

    public function test_the_site_key_is_published_and_the_policy_allows_cloudflare(): void
    {
        $this->get('/api/fn/getTurnstileConfig', ['Sec-Fetch-Site' => 'same-origin'])
            ->assertOk()->assertExactJson(['siteKey' => '0x4AAAAAAAsite']);
        $csp = $this->get('/')->headers->get('Content-Security-Policy');
        $this->assertSame(SecurityHeaders::withTurnstile(SecurityHeaders::CONTENT_SECURITY_POLICY), $csp);
        $this->assertStringContainsString("script-src 'self' 'unsafe-inline' https://challenges.cloudflare.com;", $csp);
        $this->assertStringContainsString('frame-src https://challenges.cloudflare.com;', $csp);
        $this->assertStringNotContainsString('secret', $this->get('/api/fn/getTurnstileConfig', ['Sec-Fetch-Site' => 'same-origin'])->getContent());
    }

    public function test_without_keys_the_check_is_off_and_nothing_changes(): void
    {
        config(['onehealth.env.TURNSTILE_SITE_KEY' => '', 'onehealth.env.TURNSTILE_SECRET_KEY' => '']);
        Http::fake();
        $this->contact(null)->assertOk();
        Http::assertNothingSent();
        $this->get('/api/fn/getTurnstileConfig', ['Sec-Fetch-Site' => 'same-origin'])->assertExactJson(['siteKey' => null]);
        $this->assertSame(SecurityHeaders::CONTENT_SECURITY_POLICY, $this->get('/')->headers->get('Content-Security-Policy'));
    }

    public function test_rate_limits_still_apply_before_cloudflare_is_asked(): void
    {
        $this->cloudflare(['success' => true, 'action' => 'contact', 'hostname' => 'calc.example.com']);
        for ($i = 0; $i < 3; $i++) {
            $this->contact("t{$i}", true)->assertOk();
        }
        $this->contact('t3', true)->assertStatus(429);
        Http::assertSentCount(3);
    }

    private function fn(string $name, array $body, ?string $token = null, array $cookies = [], string $ip = '198.51.100.90')
    {
        return $this->call('POST', "/api/fn/{$name}", [], $cookies, [],
            ['REMOTE_ADDR' => $ip, 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/json']
                + ($token === null ? [] : ['HTTP_X_TURNSTILE_TOKEN' => $token]),
            json_encode($body));
    }

    public function test_ai_chat_endpoints_need_a_check_and_then_accept_the_human_pass(): void
    {
        $this->cloudflare(['success' => true, 'action' => 'ai', 'hostname' => 'calc.example.com']);
        foreach (['sendAiMessage', 'sendAiChoice', 'finalizeAiSelection'] as $name) {
            $this->fn($name, ['message' => 'hi'])->assertStatus(403)
                ->assertJsonPath('code', 'TURNSTILE_REQUIRED')->assertJsonPath('message', Turnstile::MESSAGE);
        }
        Http::assertNothingSent();

        // A valid token (in the header) lets the request reach the AI handler and issues a pass.
        $first = $this->fn('finalizeAiSelection', ['sessionId' => 'x'], 'ai-token');
        $this->assertNotSame(403, $first->getStatusCode());
        $pass = collect($first->headers->getCookies())->first(fn ($c) => $c->getName() === Turnstile::PASS_COOKIE);
        $this->assertNotNull($pass);
        $this->assertTrue($pass->isHttpOnly());
        $this->assertSame('strict', $pass->getSameSite());
        $this->assertSame('/api', $pass->getPath());

        // With the pass, no token and no further Cloudflare call is needed.
        Http::fake();
        $this->assertNotSame(403, $this->fn('finalizeAiSelection', ['sessionId' => 'x'], null, [Turnstile::PASS_COOKIE => $pass->getValue()])->getStatusCode());
        Http::assertNothingSent();
        // The pass is bound to the address it was issued to, and cannot be forged.
        $this->fn('finalizeAiSelection', ['sessionId' => 'x'], null, [Turnstile::PASS_COOKIE => $pass->getValue()], '198.51.100.91')->assertStatus(403);
        $this->fn('finalizeAiSelection', ['sessionId' => 'x'], null, [Turnstile::PASS_COOKIE => (time() + 600).'.'.str_repeat('a', 64)])->assertStatus(403);
        // Not accepted where a fresh check is required.
        $this->call('POST', '/api/fn/submitContactForm', [], [Turnstile::PASS_COOKIE => $pass->getValue()], [],
            ['REMOTE_ADDR' => '198.51.100.90', 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/json'],
            json_encode(['name' => 'Jane', 'email' => 'jane@example.com']))->assertStatus(403);
    }

    public function test_an_expired_pass_is_refused(): void
    {
        $turnstile = app(Turnstile::class);
        $cookie = $turnstile->passCookie('198.51.100.90', true)->getValue();
        $this->assertTrue($turnstile->passValid($cookie, '198.51.100.90'));
        $this->travel(Turnstile::PASS_SECONDS + 1)->seconds();
        $this->assertFalse($turnstile->passValid($cookie, '198.51.100.90'));
    }

    public function test_every_auth_endpoint_in_the_finding_is_covered(): void
    {
        $this->assertSame([
            '/sign-in/email', '/reset-password', '/change-password',
            '/two-factor/enable', '/two-factor/verify-totp', '/two-factor/verify-backup-code',
        ], array_keys(Turnstile::AUTH_PATHS));
        $this->assertSame([false, false, true, true, true, true], array_column(Turnstile::AUTH_PATHS, 1));
    }
}
