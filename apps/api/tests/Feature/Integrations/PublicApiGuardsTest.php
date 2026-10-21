<?php

namespace Tests\Feature\Integrations;

use App\Modules\Tenancy\Contracts\TenantContext;
use App\Support\Http\ApiResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithAccounts;
use Tests\TestCase;

/**
 * Scope checks, idempotency and rate limiting on the public API, exercised through a
 * test-only endpoint that creates a customer (so duplicate execution is observable).
 */
class PublicApiGuardsTest extends TestCase
{
    use InteractsWithAccounts, RefreshDatabase;

    private const ENDPOINT = '/api/v1/_test/customers';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccessControl();

        Route::prefix('api/v1')->middleware(['api', 'api.key', 'throttle:public-api', 'api.scope:customers:write', 'idempotent'])
            ->post('_test/customers', function (Request $request) {
                $id = (string) Str::uuid7();
                DB::table('customers')->insert([
                    'id' => $id,
                    'organization_id' => app(TenantContext::class)->require(),
                    'name' => $request->input('name'),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                return ApiResponse::ok(['id' => $id], 201);
            });
    }

    #[Test]
    public function keys_without_the_required_scope_are_refused(): void
    {
        ['organization' => $org] = $this->registerAccount();
        $key = $this->issueApiKey($org, ['customers:read']);

        $this->withToken($key)->withHeader('Idempotency-Key', 'k1')->postJson(self::ENDPOINT, ['name' => 'A'])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'INSUFFICIENT_SCOPE');
    }

    #[Test]
    public function idempotency_key_is_required(): void
    {
        ['organization' => $org] = $this->registerAccount();

        $this->withToken($this->issueApiKey($org, ['customers:write']))->postJson(self::ENDPOINT, ['name' => 'A'])
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REQUIRED');
    }

    #[Test]
    public function repeating_a_request_replays_the_first_response_without_executing_again(): void
    {
        ['organization' => $org] = $this->registerAccount();
        $key = $this->issueApiKey($org, ['customers:write']);

        $first = $this->withToken($key)->withHeader('Idempotency-Key', 'order-1001')
            ->postJson(self::ENDPOINT, ['name' => 'A'])->assertCreated();
        $second = $this->withToken($key)->withHeader('Idempotency-Key', 'order-1001')
            ->postJson(self::ENDPOINT, ['name' => 'A'])->assertCreated();

        $second->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, DB::table('customers')->where('organization_id', $org->id)->count());
    }

    #[Test]
    public function reusing_a_key_with_a_different_body_is_a_conflict(): void
    {
        ['organization' => $org] = $this->registerAccount();
        $key = $this->issueApiKey($org, ['customers:write']);

        $this->withToken($key)->withHeader('Idempotency-Key', 'k1')->postJson(self::ENDPOINT, ['name' => 'A'])->assertCreated();
        $this->withToken($key)->withHeader('Idempotency-Key', 'k1')->postJson(self::ENDPOINT, ['name' => 'B'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');
    }

    #[Test]
    public function idempotency_keys_are_scoped_per_organization(): void
    {
        ['organization' => $orgA] = $this->registerAccount();
        ['organization' => $orgB] = $this->registerAccount();

        $this->withToken($this->issueApiKey($orgA, ['customers:write']))->withHeader('Idempotency-Key', 'same')
            ->postJson(self::ENDPOINT, ['name' => 'A'])->assertCreated();
        $this->withToken($this->issueApiKey($orgB, ['customers:write']))->withHeader('Idempotency-Key', 'same')
            ->postJson(self::ENDPOINT, ['name' => 'A'])->assertCreated()->assertHeaderMissing('Idempotent-Replayed');

        $this->assertSame(2, DB::table('customers')->count());
    }

    #[Test]
    public function in_flight_requests_with_the_same_key_are_rejected(): void
    {
        ['organization' => $org] = $this->registerAccount();
        $key = $this->issueApiKey($org, ['customers:write']);
        $body = json_encode(['name' => 'A']);
        DB::table('idempotency_keys')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $org->id,
            'key' => 'busy',
            'endpoint' => 'POST api/v1/_test/customers',
            'request_hash' => hash('sha256', "POST\napi/v1/_test/customers\n".$body),
            'state' => 'processing',
            'expires_at' => now()->addHour(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withToken($key)->withHeader('Idempotency-Key', 'busy')->postJson(self::ENDPOINT, ['name' => 'A'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_IN_PROGRESS');
    }

    #[Test]
    public function exceeding_the_per_key_rate_limit_returns_429(): void
    {
        config(['fatoora.api.rate_limits.per_key_per_minute' => 2]);
        ['organization' => $org] = $this->registerAccount();
        $key = $this->issueApiKey($org);

        $this->withToken($key)->getJson('/api/v1/ping')->assertOk();
        $this->withToken($key)->getJson('/api/v1/ping')->assertOk();
        $this->withToken($key)->getJson('/api/v1/ping')
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'RATE_LIMITED')
            ->assertHeader('Retry-After');
    }

    #[Test]
    public function the_organization_limit_applies_across_its_keys(): void
    {
        config(['fatoora.api.rate_limits.per_organization_per_minute' => 2]);
        ['organization' => $org] = $this->registerAccount();

        $this->withToken($this->issueApiKey($org))->getJson('/api/v1/ping')->assertOk();
        $this->withToken($this->issueApiKey($org))->getJson('/api/v1/ping')->assertOk();
        $this->withToken($this->issueApiKey($org))->getJson('/api/v1/ping')->assertStatus(429);
    }
}
