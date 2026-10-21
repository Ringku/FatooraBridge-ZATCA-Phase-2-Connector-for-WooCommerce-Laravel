<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Seeds the first compliance version as an unverified DRAFT. The database refuses to
 * activate it until verification_status is 'verified' (docs/architecture/10).
 */
class ComplianceVersionSeeder extends Seeder
{
    public function run(): void
    {
        DB::table('compliance_versions')->updateOrInsert(
            ['code' => 'ZATCA-XML1.2-SEC1.2-DRAFT'],
            [
                'id' => Str::uuid7()->toString(),
                'name' => 'XML Implementation Standard v1.2 / Security Features v1.2 (draft)',
                'status' => 'draft',
                'verification_status' => 'unverified',
                'profile' => json_encode([
                    'xml_standard' => '1.2',
                    'security_standard' => '1.2',
                    'xml_mapper' => null,
                    'validation_ruleset' => null,
                    'qr_map' => null,
                    'api_profile' => null,
                    'sdk_version' => null,
                    'register_items' => ['Z-DOC-01', 'Z-DOC-02'],
                ]),
                'notes' => 'REQUIRES OFFICIAL ZATCA VERIFICATION. Latest official versions located on 2026-10-21 are dated 2023-05-19.',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }
}
