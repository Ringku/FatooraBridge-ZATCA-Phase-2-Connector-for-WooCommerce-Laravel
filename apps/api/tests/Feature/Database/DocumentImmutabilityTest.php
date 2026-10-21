<?php

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithTenantDatabase;
use Tests\TestCase;

class DocumentImmutabilityTest extends TestCase
{
    use InteractsWithTenantDatabase, RefreshDatabase;

    private string $org;

    private string $egs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = $this->createOrganization();
        $this->egs = $this->createEgsUnit($this->org);
    }

    #[Test]
    public function unsigned_document_can_still_be_corrected(): void
    {
        $doc = $this->createDocument($this->org, $this->egs);
        $this->createDocumentLine($this->org, $doc);

        DB::table('documents')->where('id', $doc)->update(['total_vat' => '14.99']);
        DB::table('document_lines')->where('document_id', $doc)->update(['vat_amount' => '14.99']);

        $this->assertSame('14.99', DB::table('documents')->where('id', $doc)->value('total_vat'));
    }

    #[Test]
    public function signed_document_rejects_financial_changes(): void
    {
        $doc = $this->createDocument($this->org, $this->egs, ['icv' => 1]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('only status fields may change');
        DB::table('documents')->where('id', $doc)->update(['total_vat' => '0.00']);
    }

    #[Test]
    public function signed_document_allows_status_changes(): void
    {
        $doc = $this->createDocument($this->org, $this->egs, ['icv' => 1, 'status' => 'SIGNED']);

        DB::table('documents')->where('id', $doc)->update(['status' => 'REPORTED', 'zatca_status' => 'reported']);

        $this->assertSame('REPORTED', DB::table('documents')->where('id', $doc)->value('status'));
    }

    #[Test]
    public function signed_document_cannot_be_deleted(): void
    {
        $doc = $this->createDocument($this->org, $this->egs, ['icv' => 1]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('cannot be deleted');
        DB::table('documents')->where('id', $doc)->delete();
    }

    #[Test]
    public function signed_document_lines_are_frozen(): void
    {
        $doc = $this->createDocument($this->org, $this->egs);
        $this->createDocumentLine($this->org, $doc);
        DB::table('documents')->where('id', $doc)->update(['icv' => 1]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('cannot change');
        $this->createDocumentLine($this->org, $doc, 2);
    }

    #[Test]
    public function signed_document_lines_cannot_be_edited_by_the_runtime_role(): void
    {
        $doc = $this->createDocument($this->org, $this->egs);
        $line = $this->createDocumentLine($this->org, $doc);
        DB::table('documents')->where('id', $doc)->update(['icv' => 1]);

        $this->actAsRuntimeRole($this->org);

        $this->expectException(QueryException::class);
        DB::table('document_lines')->where('id', $line)->update(['vat_amount' => '0.00']);
    }

    #[Test]
    public function egs_chain_counter_cannot_move_backwards(): void
    {
        DB::table('egs_units')->where('id', $this->egs)->update(['last_icv' => 5]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('cannot move backwards');
        DB::table('egs_units')->where('id', $this->egs)->update(['last_icv' => 4]);
    }

    #[Test]
    public function icv_is_unique_per_egs_unit(): void
    {
        $this->createDocument($this->org, $this->egs, ['icv' => 1]);

        $this->expectException(QueryException::class);
        $this->createDocument($this->org, $this->egs, ['icv' => 1]);
    }
}
