<?php

namespace App\Modules\Tenancy\Contracts;

use App\Modules\Tenancy\Exceptions\TenantContextMissing;
use Closure;
use Illuminate\Database\DatabaseManager;

/**
 * The organization the current request or job acts for.
 *
 * Setting it scopes Eloquent queries (BelongsToOrganization), the database session
 * (app.org_id, read by row-level security policies) and spatie permission checks.
 * Registered as a scoped singleton so it never leaks between requests or jobs.
 */
final class TenantContext
{
    private ?string $organizationId = null;

    public function __construct(private readonly DatabaseManager $db) {}

    public function id(): ?string
    {
        return $this->organizationId;
    }

    public function has(): bool
    {
        return $this->organizationId !== null;
    }

    /** @throws TenantContextMissing */
    public function require(): string
    {
        return $this->organizationId ?? throw new TenantContextMissing;
    }

    public function set(string $organizationId): void
    {
        $this->organizationId = $organizationId;
        $this->applyToDatabaseSession();
        setPermissionsTeamId($organizationId);
    }

    public function clear(): void
    {
        $this->organizationId = null;
        $this->applyToDatabaseSession();
        setPermissionsTeamId(null);
    }

    /**
     * Runs a callback for another organization, restoring the previous context afterwards.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(string $organizationId, Closure $callback): mixed
    {
        $previous = $this->organizationId;
        $this->set($organizationId);

        try {
            return $callback();
        } finally {
            $previous === null ? $this->clear() : $this->set($previous);
        }
    }

    private function applyToDatabaseSession(): void
    {
        $connection = $this->db->connection();

        // Tests connect as the table owner and take on the runtime role only while a
        // tenant is set; production always connects as the runtime role.
        if (config('database.assume_runtime_role')) {
            $connection->statement($this->organizationId === null
                ? 'RESET ROLE'
                : 'SET ROLE '.$connection->getQueryGrammar()->wrap((string) config('database.app_role')));
        }

        $connection->select("SELECT set_config('app.org_id', ?, false)", [$this->organizationId ?? '']);
    }
}
