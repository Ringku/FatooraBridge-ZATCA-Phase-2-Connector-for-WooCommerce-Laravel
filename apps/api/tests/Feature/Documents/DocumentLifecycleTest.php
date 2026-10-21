<?php

namespace Tests\Feature\Documents;

use App\Modules\Documents\Domain\Calculation\AllowanceChargeInput;
use App\Modules\Documents\Domain\Calculation\CalculationPolicy;
use App\Modules\Documents\Domain\Calculation\LineInput;
use App\Modules\Documents\Domain\Enums\DocumentStatus;
use App\Modules\Documents\Domain\Models\Document;
use App\Modules\Documents\Domain\Services\CanonicalDocumentFactory;
use App\Modules\Documents\Domain\Services\DocumentStateMachine;
use App\Modules\Documents\Domain\Services\TotalsCalculator;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Domain\Models\Organization;
use App\Support\Http\ApiException;
use Database\Seeders\TaxCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithAccounts;
use Tests\Concerns\InteractsWithTenantDatabase;
use Tests\TestCase;

class DocumentLifecycleTest extends TestCase
{
    use InteractsWithAccounts, InteractsWithTenantDatabase, RefreshDatabase;

    private Organization $org;

    private string $documentId;

    protected function setUp(): void
    {
        parent::setUp();
        // These tests cover creation and lifecycle mechanics; validation-on-create has its own tests.
        config(['fatoora.validation.on_create' => false]);
        $this->seedAccessControl();
        $this->seed(TaxCategorySeeder::class);
        ['organization' => $this->org] = $this->registerAccount();

        $this->documentId = $this->withToken($this->issueApiKey($this->org, ['invoices:write']))
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/invoices', [
                'number' => 'INV-100', 'kind' => 'simplified', 'issue_date' => '2026-10-21', 'issue_time' => '09:30:00', 'currency' => 'SAR',
                'lines' => [
                    ['name' => 'A', 'quantity' => '3', 'unit_price' => '19.99', 'discount' => '1.00', 'vat_category' => 'S', 'vat_rate' => '15'],
                    ['name' => 'B', 'quantity' => '1', 'unit_price' => '7.50', 'vat_category' => 'E', 'vat_rate' => '0', 'exemption_reason_code' => 'VATEX-SA-29'],
                ],
                'allowance_charges' => [['type' => 'charge', 'amount' => '5.00', 'vat_category' => 'S', 'vat_rate' => '15', 'reason' => 'Delivery']],
            ])->assertStatus(202)->json('data.id');
    }

    #[Test]
    public function transitions_follow_the_lifecycle_and_are_recorded(): void
    {
        $this->inTenant(function () {
            $machine = app(DocumentStateMachine::class);
            $document = Document::findOrFail($this->documentId);

            $machine->transition($document, DocumentStatus::ValidationFailed, ['layer' => 'business']);
            $machine->transition($document, DocumentStatus::Queued);
            $machine->transition($document, DocumentStatus::Signed);

            $this->assertSame(DocumentStatus::Signed, $document->status);
            $this->assertSame(
                [['created', null, 'QUEUED'], ['status_changed', 'QUEUED', 'VALIDATION_FAILED'], ['status_changed', 'VALIDATION_FAILED', 'QUEUED'], ['status_changed', 'QUEUED', 'SIGNED']],
                $document->events()->get()->map(fn ($e) => [$e->type, $e->from_status, $e->to_status])->all(),
            );
        });
    }

    #[Test]
    public function an_invalid_transition_is_refused_and_leaves_the_document_untouched(): void
    {
        $this->inTenant(function () {
            $document = Document::findOrFail($this->documentId);

            try {
                app(DocumentStateMachine::class)->transition($document, DocumentStatus::Reported);
                $this->fail('Expected INVALID_STATE_TRANSITION');
            } catch (ApiException $e) {
                $this->assertSame('INVALID_STATE_TRANSITION', $e->errorCode);
                $this->assertSame(409, $e->status);
            }

            $this->assertSame(DocumentStatus::Queued, $document->refresh()->status);
            $this->assertSame(1, $document->events()->count());
        });
    }

    #[Test]
    public function status_still_changes_after_the_document_is_frozen_in_the_chain(): void
    {
        $egs = $this->createEgsUnit($this->org->id);
        DB::table('documents')->where('id', $this->documentId)->update(['egs_unit_id' => $egs, 'icv' => 1, 'status' => 'SIGNED']);

        $this->inTenant(function () {
            $document = app(DocumentStateMachine::class)->transition(Document::findOrFail($this->documentId), DocumentStatus::Submitted);

            $this->assertSame(DocumentStatus::Submitted, $document->status);
        });
    }

    #[Test]
    public function the_canonical_document_matches_the_stored_record_and_recalculates_identically(): void
    {
        $this->inTenant(function () {
            $canonical = app(CanonicalDocumentFactory::class)->fromModel(Document::findOrFail($this->documentId));

            $this->assertSame('INV-100', $canonical->number);
            $this->assertSame('09:30:00', $canonical->issueTime);
            $this->assertCount(2, $canonical->lines);
            $this->assertSame('5.00', (string) $canonical->allowanceCharges[0]->amount);
            $this->assertSame('0.75', (string) $canonical->allowanceCharges[0]->vatAmount);

            // Re-running the calculator on the canonical lines reproduces the stored totals,
            // so XML/QR built from either can never disagree.
            $recalculated = app(TotalsCalculator::class)->calculate(
                array_map(fn ($line) => new LineInput($line->name, $line->quantity, $line->unitPrice, $line->vatCategory, $line->vatRate, $line->discount, exemptionReasonCode: $line->exemptionReasonCode), $canonical->lines),
                array_map(fn ($ac) => new AllowanceChargeInput($ac->isCharge, $ac->amount, $ac->vatCategory, $ac->vatRate, $ac->reason), $canonical->allowanceCharges),
                CalculationPolicy::fromConfig(),
            );
            $this->assertSame($canonical->totals->toArray(), $recalculated->totals->toArray());
            // 3 x 19.99 - 1.00 = 58.97 (+8.85 VAT), 7.50 exempt, 5.00 charge (+0.75 VAT)
            $this->assertSame('71.47', (string) $canonical->totals->taxExclusive);
            $this->assertSame('9.60', (string) $canonical->totals->tax);
            $this->assertSame('81.07', (string) $canonical->totals->taxInclusive);
        });
    }

    private function inTenant(\Closure $callback): void
    {
        app(TenantContext::class)->run($this->org->id, $callback);
    }
}
