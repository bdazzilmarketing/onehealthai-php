<?php

namespace App\Http\Support;

use Illuminate\Cache\RateLimiter;

/**
 * Limits how often one caller can submit the calculator (calculateEstimate).
 * Every accepted submission stores a lead and a submission and starts a sales
 * report, so repeated or scripted submissions would fill the admin and sales
 * data with junk.
 *
 * The caller is the trusted client address from ClientIp (TRUSTED_PROXY_MODE).
 * Without a verifiable address, all such callers share one bucket with higher
 * limits. Addresses are kept only as keyed hashes in the cache.
 */
final class EstimateRateLimit
{
    /** Per caller: [max attempts, window in seconds]. */
    public const PER_CALLER = [[5, 60], [20, 3600]];

    /** All callers without a verifiable address together. */
    public const SHARED = [[20, 60], [100, 3600]];

    public const MESSAGE = 'Too many estimate requests. Please wait a little and try again.';

    public function __construct(private readonly RateLimiter $limiter) {}

    /** Counts this attempt. Returns null when allowed, or the seconds to wait. */
    public function attempt(?string $clientIp): ?int
    {
        $limits = $clientIp === null ? self::SHARED : self::PER_CALLER;
        $caller = $clientIp === null ? 'shared' : hash_hmac('sha256', $clientIp, (string) config('app.key'));

        $keys = [];
        foreach ($limits as [$max, $window]) {
            $key = "calculate-estimate:{$window}:{$caller}";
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
