<?php

namespace App\Modules\ZatcaGateway\Contracts\Gateway;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Where and how to call ZATCA for one environment: base URL, endpoint paths and default
 * headers, all from the zatca_api_profiles table so they change without a deployment.
 */
final readonly class ApiProfile
{
    /**
     * @param  array<string, array{method: string, path: string}>  $endpoints
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public string $code,
        public string $environment,
        public string $baseUrl,
        public array $endpoints,
        public array $headers,
    ) {}

    public static function forEgsUnit(string $egsUnitId): self
    {
        $row = DB::table('egs_units as e')
            ->join('zatca_api_profiles as p', 'p.id', '=', 'e.zatca_api_profile_id')
            ->where('e.id', $egsUnitId)
            ->first(['p.*']);

        return self::fromRow($row ?? throw new RuntimeException('EGS unit has no API profile.'));
    }

    public static function byCode(string $code): self
    {
        return self::fromRow(DB::table('zatca_api_profiles')->where('code', $code)->first() ?? throw new RuntimeException("Unknown ZATCA API profile '{$code}'."));
    }

    public static function fromRow(object $row): self
    {
        if ($row->status !== 'active' || blank($row->base_url)) {
            throw new RuntimeException("ZATCA API profile '{$row->code}' is not active or has no verified base URL.");
        }

        return new self(
            code: $row->code,
            environment: $row->environment,
            baseUrl: rtrim($row->base_url, '/'),
            endpoints: json_decode((string) $row->endpoints, true) ?: [],
            headers: json_decode((string) $row->headers, true) ?: [],
        );
    }

    /** @return array{method: string, path: string} */
    public function endpoint(string $name): array
    {
        return $this->endpoints[$name] ?? throw new RuntimeException("ZATCA API profile '{$this->code}' has no '{$name}' endpoint.");
    }
}
