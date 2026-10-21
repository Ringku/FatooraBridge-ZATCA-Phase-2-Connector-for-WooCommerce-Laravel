<?php

namespace Tests\Feature\Tenancy;

use App\Modules\Integrations\Domain\Models\ApiKey;
use App\Modules\Integrations\Http\Middleware\AuthenticateApiKey;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Exceptions\TenantContextMissing;
use App\Modules\Tenancy\Http\Middleware\ResolveSessionTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithAccounts;
use Tests\TestCase;

class TenantIsolationTest extends TestCase
{
    use InteractsWithAccounts, RefreshDatabase;

    /** Dashboard routes that legitimately run before an organization is chosen. */
    private const ROUTES_WITHOUT_TENANT = [
        'app/auth/register', 'app/auth/login', 'app/auth/mfa/challenge', 'app/auth/me', 'app/auth/logout',
        'app/auth/mfa/totp', 'app/auth/mfa/totp/confirm', 'app/organizations',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccessControl();
    }

    #[Test]
    public function every_tenant_route_resolves_a_tenant(): void
    {
        $unguarded = collect(RouteFacade::getRoutes()->getRoutes())
            ->filter(fn (Route $route) => str_starts_with($route->uri(), 'app/') || str_starts_with($route->uri(), 'api/'))
            ->reject(fn (Route $route) => in_array($route->uri(), self::ROUTES_WITHOUT_TENANT, true))
            ->reject(function (Route $route) {
                $middleware = RouteFacade::gatherRouteMiddleware($route);

                return str_starts_with($route->uri(), 'api/')
                    ? in_array(AuthenticateApiKey::class, $middleware, true)
                    : in_array(ResolveSessionTenant::class, $middleware, true);
            })
            ->map(fn (Route $route) => $route->uri())
            ->values()
            ->all();

        $this->assertSame([], $unguarded, 'New routes must resolve a tenant or be listed in ROUTES_WITHOUT_TENANT.');
    }

    #[Test]
    public function a_user_cannot_act_for_an_organization_they_do_not_belong_to(): void
    {
        ['user' => $userA] = $this->registerAccount();
        ['organization' => $orgB] = $this->registerAccount();

        $this->actingAs($userA)->spa($orgB)->getJson('/app/api-keys')
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'NOT_FOUND');
    }

    #[Test]
    public function inactive_memberships_and_organizations_are_refused(): void
    {
        ['user' => $user, 'organization' => $org] = $this->registerAccount();

        $org->users()->updateExistingPivot($user->id, ['status' => 'suspended']);
        $this->actingAs($user)->spa($org)->getJson('/app/api-keys')->assertStatus(404);

        $org->users()->updateExistingPivot($user->id, ['status' => 'active']);
        $org->forceFill(['status' => 'suspended'])->save();
        $this->spa($org)->getJson('/app/api-keys')->assertStatus(404);
    }

    #[Test]
    public function the_organization_header_is_required_and_validated(): void
    {
        ['user' => $user] = $this->registerAccount();

        $this->actingAs($user)->spa()->getJson('/app/api-keys')
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'ORGANIZATION_REQUIRED');
        $this->withHeader('X-Organization-Id', 'not-a-uuid')->getJson('/app/api-keys')->assertStatus(400);
    }

    #[Test]
    public function roles_are_evaluated_per_organization(): void
    {
        ['user' => $user, 'organization' => $ownOrg] = $this->registerAccount();
        ['organization' => $otherOrg] = $this->registerAccount();
        $this->addMember($otherOrg, $user, 'viewer');

        $this->actingAs($user)->spa($ownOrg)->postJson('/app/api-keys', ['name' => 'k', 'environment' => 'test', 'scopes' => ['validate']])
            ->assertCreated();
        $this->spa($otherOrg)->postJson('/app/api-keys', ['name' => 'k', 'environment' => 'test', 'scopes' => ['validate']])
            ->assertStatus(403);
    }

    #[Test]
    public function tenant_models_return_nothing_without_context_and_refuse_to_be_created(): void
    {
        ['organization' => $org] = $this->registerAccount();
        $this->issueApiKey($org);

        $this->assertSame(0, ApiKey::count());
        $this->assertSame(1, app(TenantContext::class)->run($org->id, fn () => ApiKey::count()));

        $this->expectException(TenantContextMissing::class);
        ApiKey::create(['name' => 'x', 'prefix' => 'fb_test_', 'key_hash' => str_repeat('a', 64), 'last_four' => 'aaaa', 'scopes' => [], 'environment' => 'test']);
    }
}
