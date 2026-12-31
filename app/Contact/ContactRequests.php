<?php

namespace App\Contact;

use App\Mail\TemplateMailer;
use App\Support\AppError;
use App\Support\Js;

/**
 * The "Get in touch" form on the home page. A valid request is emailed to the
 * address in CONTACT_FORM_RECIPIENT, with Reply-To set to the visitor, so the
 * team can answer directly. Nothing is stored in the database.
 */
final class ContactRequests
{
    public const LIMITS = ['name' => 100, 'email' => 254];

    public const UNAVAILABLE = 'The contact form is not available right now. Please try again later.';

    /** @param  \Closure(string): mixed  $env */
    public function __construct(private readonly TemplateMailer $mailer, private readonly \Closure $env) {}

    /** @return array{name: string, email: string} */
    public static function normalize(mixed $input): array
    {
        $input = is_array($input) ? $input : [];
        $text = fn (string $key) => Js::trim(Js::string(is_string($input[$key] ?? null) ? $input[$key] : ''));
        // Control characters (line breaks included) never reach a header or the email.
        $clean = fn (string $value) => Js::collapseSpaces(preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{2028}\x{2029}]+/u', ' ', $value) ?? '');

        return [
            'name' => Js::trim($clean($text('name'))),
            'email' => mb_strtolower(Js::trim($clean($text('email'))), 'UTF-8'),
        ];
    }

    /**
     * @param  array{name: string, email: string}  $input
     * @return array<string, string> field name to message; empty when valid
     */
    public static function validate(array $input): array
    {
        $errors = [];
        $space = Js::SPACE;

        $length = Js::length($input['name']);
        if ($length < 2) {
            $errors['name'] = 'Please enter your name.';
        } elseif ($length > self::LIMITS['name']) {
            $errors['name'] = 'That name is too long.';
        }

        $length = Js::length($input['email']);
        if ($length === 0) {
            $errors['email'] = 'Please enter your email address.';
        } elseif ($length > self::LIMITS['email']) {
            $errors['email'] = 'That email address is too long.';
        } elseif (preg_match("/^[^{$space}@\"<>,;]+@[^{$space}@.\"<>,;]+(\\.[^{$space}@.\"<>,;]+)+\\z/u", $input['email']) !== 1) {
            $errors['email'] = 'Please enter a valid email address.';
        }

        return $errors;
    }

    /**
     * @return array{ok: true}|array{ok: false, errors: array<string, string>}
     */
    public function submit(mixed $raw): array
    {
        $input = self::normalize($raw);
        $errors = self::validate($input);
        if (count($errors) > 0) {
            return ['ok' => false, 'errors' => $errors];
        }

        $recipient = Js::trim((string) (($this->env)('CONTACT_FORM_RECIPIENT') ?? ''));
        if ($recipient === '') {
            error_log('[contact] CONTACT_FORM_RECIPIENT is not set; contact request not sent');
            throw new AppError(self::UNAVAILABLE);
        }

        try {
            $this->mailer->send('contact-request', $recipient, [
                'name' => $input['name'],
                'email' => $input['email'],
                'receivedAt' => gmdate('j M Y, H:i').' UTC',
            ], null, $input['email']);
        } catch (\Throwable $error) {
            error_log('[contact] sending failed: '.$error::class);
            throw new AppError(self::UNAVAILABLE);
        }

        return ['ok' => true];
    }
}
