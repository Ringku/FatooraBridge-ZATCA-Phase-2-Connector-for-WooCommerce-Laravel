<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * VAT category codes from UN/CEFACT code list 5305 as used by EN 16931 (S, Z, E, O),
 * with the EN 16931 rate and exemption-reason rules.
 *
 * REQUIRES OFFICIAL ZATCA VERIFICATION (register item Z-XML-03): the subset ZATCA accepts
 * and its exemption reason code list. ZATCA-specific exemption codes are not seeded.
 */
class TaxCategorySeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            ['code' => 'S', 'name' => 'Standard rate', 'name_ar' => null, 'rate_rule' => 'positive', 'requires_exemption_reason' => false],
            ['code' => 'Z', 'name' => 'Zero rated', 'name_ar' => null, 'rate_rule' => 'zero', 'requires_exemption_reason' => true],
            ['code' => 'E', 'name' => 'Exempt from tax', 'name_ar' => null, 'rate_rule' => 'zero', 'requires_exemption_reason' => true],
            ['code' => 'O', 'name' => 'Services outside scope of tax', 'name_ar' => null, 'rate_rule' => 'zero', 'requires_exemption_reason' => true],
        ];

        foreach ($categories as $category) {
            DB::table('tax_categories')->updateOrInsert(
                ['code' => $category['code']],
                [...$category, 'source' => 'UNCL5305/EN16931 (ZATCA subset unverified)', 'created_at' => now(), 'updated_at' => now()],
            );
        }
    }
}
