<?php

namespace Tests\Feature\Integrations;

use App\Modules\Integrations\Domain\Services\ApiKeyIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithAccounts;
use Tests\TestCase;

class ApiKeyTest extends TestCase
{
    use InteractsWithAccounts, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccessControl();
    }

    #[Test]
    public function owner_issues_a_key_that_is_shown_once_and_stored_hashed(): void
    {
        ['user' => $owner, 'organization' => $org] = $this->registerAccount();

        $response = $this->actingAs($owner)->spa($org)->postJson('/app/api-keys', [
            'name' => 'Woo store',
            'environment' => 'test',
            'scopes' => ['invoices:read', 'invoices:write'],
        ])->assertCreated();

        $plaintext = $response->json('data.key');
        $this->assertMatchesRegularExpression('/^fb_test_[A-Za-z0-9]{40}$/', $plaintext);

        $stored = DB::table('api_keys')->where('id', $response->json('data.id'))->sole();
        $this->assertSame(ApiKeyIssuer::hash($plaintext), $stored->key_hash);
        $this->assertSame(substr($plaintext, -4), $stored->last_four);

        $listing = $this->spa($org)->getJson('/app/api-keys')->assertOk();
        $this->assertStringNotContainsString($plaintext, $listing->getContent());
        $this->assertStringNotContainsString($stored->key_hash, $listing->getContent());
        $listing->assertJsonPath('data.0.masked_key', 'fb_test_…'.$stored->last_four);

        $this->assertDatabaseHas('audit_logs', ['action' => 'api_key.issued', 'organization_id' => $org->id, 'resource_id' => $stored->id]);
    }

    #[Test]
    public function issuing_rejects_unknown_scopes_and_invalid_ip_ranges(): void
    {
        ['user' => $owner, 'organization' => $org] = $this->registerAccount();

        $this->actingAs($owner)->spa($org)->postJson('/app/api-keys', [
            'name' => 'Bad', 'environment' => 'live', 'scopes' => ['everything'], 'ip_allowlist' => ['not-an-ip'],
        ])
            ->assertStatus(422)
            ->assertJsonFragment(['field' => 'scopes.0'])
            ->assertJsonFragment(['field' => 'ip_allowlist.0']);
    }

    #[Test]
    public function roles_without_permission_cannot_manage_keys(): void
    {
        ['organization' => $org] = $this->registerAccount();
        ['user' => $viewer] = $this->registerAccount();
        $this->addMember($org, $viewer, 'viewer');

        $this->actingAs($viewer)->spa($org)->getJson('/app/api-keys')
            ->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');
        $this->spa($org)->postJson('/app/api-keys', ['name' => 'x', 'environment' => 'test', 'scopes' => ['validate']])
            ->assertStatus(403);
    }

    #[Test]
    public function ping_authenticates_with_the_key_and_reports_its_scope(): void
    {
        ['organization' => $org] = $this->registerAccount();
        $key = $this->issueApiKey($org, ['invoices:read', 'validate']);

        $this->withToken($key)->getJson('/api/v1/ping')
            ->assertOk()
            ->assertJsonPath('data.organization_id', $org->id)
            ->assertJsonPath('data.environment', 'test')
            ->assertJsonPath('data.scopes', ['invoices:read', 'validate']);

        $this->assertNotNull(DB::table('api_keys')->where('organization_id', $org->id)->value('last_used_at'));
    }

    #[Test]
    public function missing_malformed_and_unknown_keys_are_rejected(): void
    {
        $this->getJson('/api/v1/ping')->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');
        $this->withToken('not-a-key')->getJson('/api/v1/ping')->assertStatus(401);
        $this->withToken('fb_live_'.str_repeat('a', 40))->getJson('/api/v1/ping')
            ->assertStatus(401)
            ->assertHeader('WWW-Authenticate', 'Bearer');
    }

    #[Test]
    public function revoked_keys_stop_working_immediately(): void
    {
        ['user' => $owner, 'organization' => $org] = $this->registerAccount();
        $key = $this->issueApiKey($org);
        $id = DB::table('api_keys')->where('key_hash', ApiKeyIssuer::hash($key))->value('id');

        $this->actingAs($owner)->spa($org)->deleteJson("/app/api-keys/{$id}")
            ->assertOk()
            ->assertJsonPath('data.active', false);

        $this->withToken($key)->getJson('/api/v1/ping')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'API_KEY_REVOKED');
    }

    #[Test]
    public function ip_allowlist_is_enforced(): void
    {
        ['organization' => $org] = $this->registerAccount();
        $key = $this->issueApiKey($org, ipAllowlist: ['203.0.113.0/24']);

        $this->withToken($key)->getJson('/api/v1/ping')
            ->assertStatus(403)->assertJsonPath('error.code', 'IP_NOT_ALLOWED');

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->withToken($key)->getJson('/api/v1/ping')->assertOk();
    }

    #[Test]
    public function another_organization_cannot_see_or_revoke_a_key(): void
    {
        ['organization' => $orgA] = $this->registerAccount();
        ['user' => $ownerB, 'organization' => $orgB] = $this->registerAccount();
        $this->issueApiKey($orgA);
        $idA = DB::table('api_keys')->where('organization_id', $orgA->id)->value('id');

        $this->actingAs($ownerB)->spa($orgB)->getJson('/app/api-keys')->assertOk()->assertJsonCount(0, 'data');
        $this->spa($orgB)->deleteJson("/app/api-keys/{$idA}")->assertStatus(404);
        $this->assertNull(DB::table('api_keys')->where('id', $idA)->value('revoked_at'));
    }
}
