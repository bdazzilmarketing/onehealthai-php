<?php

namespace App\Http\Support;

use Illuminate\Cache\RateLimiter;

/**
 * Limits how often one caller can send the home page contact form
 * (submitContactForm). Every accepted request sends an email, so repeated or
 * scripted requests would flood the team's inbox.
 *
 * Same approach as EstimateRateLimit: the caller is the trusted client address
 * from ClientIp, callers without one share a bucket, and addresses are kept
 * only as keyed hashes in the cache.
 */
final class ContactRateLimit
{
    /** Per caller: [max attempts, window in seconds]. */
    public const PER_CALLER = [[3, 60], [10, 3600]];

    /** All callers without a verifiable address together. */
    public const SHARED = [[10, 60], [50, 3600]];

    public const MESSAGE = 'Too many messages. Please wait a little and try again.';

    public function __construct(private readonly RateLimiter $limiter) {}

    /** Counts this attempt. Returns null when allowed, or the seconds to wait. */
    public function attempt(?string $clientIp): ?int
    {
        $limits = $clientIp === null ? self::SHARED : self::PER_CALLER;
        $caller = $clientIp === null ? 'shared' : hash_hmac('sha256', $clientIp, (string) config('app.key'));

        $keys = [];
        foreach ($limits as [$max, $window]) {
            $key = "contact-form:{$window}:{$caller}";
            if ($this->limiter->tooManyAttempts($key, $max)) {
                return max(1, $this->limiter->availableIn($key));
            }
            $keys[] = [$key, $window];
        }
        foreach ($keys as [$key, $window]) {
            $this->limiter->hit($key, $window);
        }

        return null;
    }
}
