<?php

namespace Tests\Feature;

use App\Http\Support\EstimateRateLimit;
use Tests\TestCase;

/** Client finding (2026-12-24): calculateEstimate accepted any number of submissions. */
final class EstimateRateLimitTest extends TestCase
{
    public function test_each_caller_gets_five_a_minute_and_twenty_an_hour(): void
    {
        $limit = app(EstimateRateLimit::class);
        for ($i = 0; $i < 5; $i++) {
            $this->assertNull($limit->attempt('203.0.113.7'));
        }
        $wait = $limit->attempt('203.0.113.7');
        $this->assertNotNull($wait);
        $this->assertGreaterThan(0, $wait);
        $this->assertLessThanOrEqual(60, $wait);
        // Another caller is not affected.
        $this->assertNull($limit->attempt('203.0.113.8'));

        $this->travel(61)->seconds();
        for ($i = 0; $i < 15; $i++) {
            if ($i > 0 && $i % 5 === 0) {
                $this->travel(61)->seconds();
            }
            $this->assertNull($limit->attempt('203.0.113.7'), "attempt {$i}");
        }
        $this->travel(61)->seconds();
        // Twenty in the hour: refused until the hour has passed.
        $this->assertGreaterThan(60, $limit->attempt('203.0.113.7'));
    }

    public function test_callers_without_a_verified_address_share_one_larger_bucket(): void
    {
        $limit = app(EstimateRateLimit::class);
        for ($i = 0; $i < 20; $i++) {
            $this->assertNull($limit->attempt(null));
        }
        $this->assertNotNull($limit->attempt(null));
        $this->assertNull($limit->attempt('203.0.113.7'));
    }

    public function test_the_endpoint_answers_429_before_anything_is_calculated_or_stored(): void
    {
        // The test client has no verified address (TRUSTED_PROXY_MODE none).
        $limit = app(EstimateRateLimit::class);
        for ($i = 0; $i < 20; $i++) {
            $limit->attempt(null);
        }
        $response = $this->postJson('/api/fn/calculateEstimate', ['selection' => [], 'lead' => []], ['Sec-Fetch-Site' => 'same-origin']);
        $response->assertStatus(429)->assertExactJson(['message' => EstimateRateLimit::MESSAGE]);
        $this->assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
        $this->assertSame([], $response->headers->getCookies());
    }
}
