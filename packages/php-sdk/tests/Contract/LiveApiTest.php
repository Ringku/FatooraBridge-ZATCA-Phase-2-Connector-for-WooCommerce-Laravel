<?php

declare(strict_types=1);

namespace FatooraBridge\Sdk\Tests\Contract;

use FatooraBridge\Sdk\Client;
use FatooraBridge\Sdk\Data\Document;
use FatooraBridge\Sdk\Data\InvoiceData;
use FatooraBridge\Sdk\Data\NoteData;
use FatooraBridge\Sdk\Data\PaymentMeans;
use FatooraBridge\Sdk\Data\VatCategory;
use FatooraBridge\Sdk\Exceptions\ConflictException;
use FatooraBridge\Sdk\Exceptions\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The SDK against a real FatooraBridge API (test key with invoices:*, credit_notes:*,
 * debit_notes:* and validate; queue worker running). Skipped without FATOORABRIDGE_API_URL /
 * FATOORABRIDGE_API_KEY.
 */
final class LiveApiTest extends TestCase
{
    private Client $client;

    private string $run;

    protected function setUp(): void
    {
        $url = (string) getenv('FATOORABRIDGE_API_URL');
        $key = (string) getenv('FATOORABRIDGE_API_KEY');
        if ($url === '' || $key === '') {
            $this->markTestSkipped('Set FATOORABRIDGE_API_URL and FATOORABRIDGE_API_KEY to run the contract tests.');
        }
        $this->client = new Client($key, $url, language: 'ar');
        $this->run = strtoupper(bin2hex(random_bytes(3)));
    }

    #[Test]
    public function the_key_works_in_the_test_environment(): void
    {
        $this->assertSame('test', $this->client->ping()['environment']);
    }

    #[Test]
    public function a_simplified_invoice_is_accepted_validated_and_found_again(): void
    {
        $invoice = InvoiceData::simplified("SDK-{$this->run}-1")
            ->issuedAt(new \DateTimeImmutable('-10 minutes'))
            ->customer('عميل نقدي')
            ->line('قهوة عربية 500 جم', quantity: '2', unitPrice: '50.00', vat: VatCategory::standard(), discount: '10.00')
            ->paidBy(PaymentMeans::CARD)
            ->externalRef("sdk-contract-{$this->run}");

        $dryRun = $this->client->validate($invoice);
        $this->assertTrue($dryRun['valid'], json_encode($dryRun['errors'], JSON_UNESCAPED_UNICODE));

        $created = $this->client->invoices()->create($invoice, "sdk-{$this->run}-1");
        $this->assertSame('QUEUED', $created->status);
        $this->assertSame('103.50', $created->totalInclVat(), '(2 × 50 − 10) × 1.15');

        $again = $this->client->invoices()->create($invoice, "sdk-{$this->run}-1");
        $this->assertSame($created->id, $again->id, 'same idempotency key: the API answers from its cache');

        $settled = $this->settled($created->id);
        $this->assertSame('passed', $settled->statuses['local_validation']);
        $this->assertSame($created->id, $this->client->invoices()->findByExternalRef("sdk-contract-{$this->run}")?->id);
    }

    #[Test]
    public function a_standard_invoice_needs_the_supply_date_and_says_so_in_arabic(): void
    {
        $invoice = InvoiceData::standard("SDK-{$this->run}-2")
            ->issuedAt(new \DateTimeImmutable('-10 minutes'))
            ->customer('شركة الأفق للتجارة', vatNumber: '300000000000003', address: [
                'street' => 'طريق الملك فهد', 'building_number' => '1234', 'district' => 'العليا',
                'city' => 'الرياض', 'postal_code' => '12211', 'country_subentity' => 'Riyadh', 'country_code' => 'SA',
            ])
            ->line('استشارات', '1', '1000.00', VatCategory::standard())
            ->paidBy(PaymentMeans::CREDIT_TRANSFER);

        $report = $this->client->validate($invoice);
        $this->assertFalse($report['valid']);
        $this->assertContains('الفاتورة الضريبية تتطلب تاريخ التوريد.', array_column($report['errors'], 'message'));

        $this->assertTrue($this->client->validate($invoice->suppliedOn(new \DateTimeImmutable('today')))['valid']);
    }

    #[Test]
    public function credit_notes_are_refused_for_unsigned_invoices_and_accepted_for_external_ones(): void
    {
        $invoice = $this->client->invoices()->create(
            InvoiceData::simplified("SDK-{$this->run}-3")->issuedAt(new \DateTimeImmutable('-10 minutes'))
                ->line('Item', '1', '100.00', VatCategory::standard())->paidBy(PaymentMeans::CASH),
        );
        $settled = $this->settled($invoice->id);

        $note = NoteData::for($invoice->id, "SDK-CN-{$this->run}", reason: 'بضاعة مرتجعة')
            ->line('Item', '1', '10.00', VatCategory::standard())->paidBy(PaymentMeans::CASH);
        if (in_array($settled->status, ['QUEUED', 'VALIDATION_FAILED'], true)) {
            try {
                $this->client->creditNotes()->create($note);
                $this->fail('a note for an unsigned invoice must be refused');
            } catch (ValidationException $e) {
                $this->assertSame(['ORIGINAL_INVOICE_NOT_ISSUED'], $e->codes());
            }
        } else {
            $this->assertSame('credit_note', $this->client->creditNotes()->create($note)->type);
        }

        $external = $this->client->creditNotes()->create(
            NoteData::forExternalInvoice('LEGACY-1001', '2026-09-01', 'simplified', "SDK-CNX-{$this->run}", 'Returned goods')
                ->issuedAt(new \DateTimeImmutable('-5 minutes'))
                ->line('Item', '1', '10.00', VatCategory::standard())->paidBy(PaymentMeans::CASH),
        );
        $this->assertSame('credit_note', $external->type);
        $this->assertSame('LEGACY-1001', $this->client->creditNotes()->get($external->id)->billingReferences[0]['number']);
    }

    #[Test]
    public function duplicate_numbers_are_conflicts(): void
    {
        $invoice = InvoiceData::simplified("SDK-{$this->run}-4")->issuedAt(new \DateTimeImmutable('-10 minutes'))
            ->line('Item', '1', '1.00', VatCategory::standard())->paidBy(PaymentMeans::CASH);
        $this->client->invoices()->create($invoice);

        $this->expectException(ConflictException::class);
        $this->client->invoices()->create($invoice); // new idempotency key, same number
    }

    private function settled(string $id): Document
    {
        $deadline = time() + 30;
        do {
            $document = $this->client->invoices()->get($id);
            if (($document->statuses['local_validation'] ?? 'pending') !== 'pending') {
                return $document;
            }
            usleep(500_000);
        } while (time() < $deadline);

        $this->fail('Validation did not run within 30 s: is the queue worker running?');
    }
}
