<?php

namespace Tests\Feature\Platform;

use App\Modules\Platform\Contracts\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithAccounts;
use Tests\TestCase;

class RequestTracingAndAuditTest extends TestCase
{
    use InteractsWithAccounts, RefreshDatabase;

    #[Test]
    public function every_response_carries_a_request_id_that_matches_the_error_body(): void
    {
        $response = $this->getJson('/api/v1/ping')->assertStatus(401);

        $requestId = $response->headers->get('X-Request-Id');
        $this->assertMatchesRegularExpression('/^req_[0-9a-z]{26}$/', $requestId);
        $response->assertJsonPath('request_id', $requestId);
    }

    #[Test]
    public function a_well_formed_incoming_request_id_is_kept_and_a_malformed_one_replaced(): void
    {
        $this->withHeader('X-Request-Id', 'woo-site-42.order-1001')->getJson('/api/v1/ping')
            ->assertHeader('X-Request-Id', 'woo-site-42.order-1001');

        $replaced = $this->withHeader('X-Request-Id', 'bad id <script>')->getJson('/api/v1/ping');
        $this->assertStringStartsWith('req_', $replaced->headers->get('X-Request-Id'));
    }

    #[Test]
    public function unknown_api_routes_use_the_error_envelope(): void
    {
        $this->getJson('/api/v1/does-not-exist')
            ->assertStatus(404)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'NOT_FOUND');
    }

    #[Test]
    public function audit_entries_redact_secrets_at_any_depth(): void
    {
        app(AuditLogger::class)->record('test.redaction', after: [
            'name' => 'visible',
            'password' => 'hunter2',
            'nested' => ['client_secret' => 'abc', 'otp' => '123456', 'kept' => 'yes'],
        ]);

        $after = json_decode(DB::table('audit_logs')->where('action', 'test.redaction')->value('after'), true);

        // jsonb does not preserve key order, so compare as maps.
        $this->assertEquals([
            'name' => 'visible',
            'password' => '[REDACTED]',
            'nested' => ['client_secret' => '[REDACTED]', 'otp' => '[REDACTED]', 'kept' => 'yes'],
        ], $after);
    }

    #[Test]
    public function audit_entries_record_request_context(): void
    {
        $this->seedAccessControl();
        ['user' => $user] = $this->registerAccount();

        $response = $this->spa()->postJson('/app/auth/login', ['email' => $user->email, 'password' => self::PASSWORD]);

        $entry = DB::table('audit_logs')->where('action', 'auth.login')->sole();
        $this->assertSame($response->headers->get('X-Request-Id'), $entry->request_id);
        $this->assertSame('user', $entry->actor_type);
        $this->assertSame('127.0.0.1', $entry->ip);
    }
}
