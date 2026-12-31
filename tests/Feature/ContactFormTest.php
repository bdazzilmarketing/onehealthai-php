<?php

namespace Tests\Feature;

use App\Contact\ContactRequests;
use App\Http\Support\ContactRateLimit;
use App\Mail\EmailTemplates;
use App\Mail\TemplateMailer;
use Tests\TestCase;

/** Client finding 3 (2026-12-24): the "Get in touch" form sent nothing. */
final class ContactFormTest extends TestCase
{
    /** @var list<array{template: string, to: string, data: array, replyTo: ?string}> */
    public static array $sent = [];

    public static bool $fail = false;

    protected function setUp(): void
    {
        parent::setUp();
        self::$sent = [];
        self::$fail = false;
        config(['onehealth.env.CONTACT_FORM_RECIPIENT' => 'team@example.com']);
        $this->app->singleton(TemplateMailer::class, fn () => new class implements TemplateMailer
        {
            public function send(string $template, string $to, array $templateData, ?string $idempotencyKey = null, ?string $replyTo = null): bool
            {
                if (ContactFormTest::$fail) {
                    throw new \RuntimeException('SMTP down: secret detail');
                }
                ContactFormTest::$sent[] = ['template' => $template, 'to' => $to, 'data' => $templateData, 'replyTo' => $replyTo];

                return true;
            }
        });
        $this->app->forgetInstance(ContactRequests::class);
    }

    private function submit(array $body, string $ip = '198.51.100.20')
    {
        return $this->call('POST', '/api/fn/submitContactForm', [], [], [],
            ['REMOTE_ADDR' => $ip, 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            json_encode($body));
    }

    public function test_a_valid_request_is_emailed_to_the_configured_recipient_with_reply_to_the_visitor(): void
    {
        config(['onehealth.env.TRUSTED_PROXY_MODE' => 'direct']);
        $this->submit(['name' => "  Jane \r\n Doe ", 'email' => ' Jane@Example.COM '])
            ->assertOk()->assertExactJson(['ok' => true]);

        $this->assertCount(1, self::$sent);
        $this->assertSame('contact-request', self::$sent[0]['template']);
        $this->assertSame('team@example.com', self::$sent[0]['to']);
        $this->assertSame('jane@example.com', self::$sent[0]['replyTo']);
        $this->assertSame('Jane Doe', self::$sent[0]['data']['name']);
    }

    public function test_invalid_input_is_refused_without_sending(): void
    {
        $this->submit(['name' => 'J', 'email' => 'not-an-email'])->assertOk()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('errors.name', 'Please enter your name.')
            ->assertJsonPath('errors.email', 'Please enter a valid email address.');
        $this->submit(['name' => str_repeat('a', 101), 'email' => 'a@b.co'])->assertJsonPath('errors.name', 'That name is too long.');
        $this->submit(['name' => 'Jane', 'email' => 'a@b.co>, x@evil.example'])->assertJsonPath('errors.email', 'Please enter a valid email address.');
        $this->submit(['name' => ['x'], 'email' => ['a@b.co']])->assertJsonPath('ok', false);
        $this->assertSame([], self::$sent);
    }

    public function test_without_a_recipient_or_when_sending_fails_the_visitor_sees_a_plain_message(): void
    {
        config(['onehealth.env.CONTACT_FORM_RECIPIENT' => '']);
        $this->submit(['name' => 'Jane', 'email' => 'jane@example.com'])
            ->assertStatus(500)->assertExactJson(['message' => ContactRequests::UNAVAILABLE]);

        config(['onehealth.env.CONTACT_FORM_RECIPIENT' => 'team@example.com']);
        self::$fail = true;
        $response = $this->submit(['name' => 'Jane', 'email' => 'jane@example.com']);
        $response->assertStatus(500)->assertExactJson(['message' => ContactRequests::UNAVAILABLE]);
        $this->assertStringNotContainsString('secret', $response->getContent());
    }

    public function test_repeated_requests_are_limited_per_caller(): void
    {
        config(['onehealth.env.TRUSTED_PROXY_MODE' => 'direct']);
        for ($i = 0; $i < 3; $i++) {
            $this->submit(['name' => 'Jane', 'email' => 'jane@example.com'])->assertOk();
        }
        $response = $this->submit(['name' => 'Jane', 'email' => 'jane@example.com']);
        $response->assertStatus(429)->assertExactJson(['message' => ContactRateLimit::MESSAGE]);
        $this->assertNotEmpty($response->headers->get('Retry-After'));
        $this->assertCount(3, self::$sent);
        // Another caller is not affected.
        $this->submit(['name' => 'Jane', 'email' => 'jane@example.com'], '198.51.100.21')->assertOk();
    }

    public function test_other_sites_cannot_call_it(): void
    {
        $this->call('POST', '/api/fn/submitContactForm', [], [], [],
            ['HTTP_SEC_FETCH_SITE' => 'cross-site', 'CONTENT_TYPE' => 'application/json'],
            json_encode(['name' => 'Jane', 'email' => 'jane@example.com']))->assertForbidden();
        $this->assertSame([], self::$sent);
    }

    public function test_the_email_escapes_visitor_text(): void
    {
        $email = EmailTemplates::render('contact-request', ['name' => '<script>x</script>', 'email' => 'a@b.co', 'receivedAt' => '1 Jan 2027, 09:00 UTC']);
        $this->assertStringNotContainsString('<script>', $email['html']);
        $this->assertStringContainsString('&lt;script&gt;', $email['html']);
        $this->assertStringContainsString('Name: <script>x</script>', $email['text']);
        $this->assertStringContainsString('contact request from <script>x</script>', $email['subject']);
    }
}
