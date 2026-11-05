<?php

declare(strict_types=1);

namespace FatooraBridge\Sdk\Tests\Unit;

use FatooraBridge\Sdk\Client;
use FatooraBridge\Sdk\Data\InvoiceData;
use FatooraBridge\Sdk\Data\NoteData;
use FatooraBridge\Sdk\Data\PaymentMeans;
use FatooraBridge\Sdk\Data\VatCategory;
use FatooraBridge\Sdk\Exceptions\AuthenticationException;
use FatooraBridge\Sdk\Exceptions\ConflictException;
use FatooraBridge\Sdk\Exceptions\NetworkException;
use FatooraBridge\Sdk\Exceptions\NotFoundException;
use FatooraBridge\Sdk\Exceptions\RateLimitedException;
use FatooraBridge\Sdk\Exceptions\ServerException;
use FatooraBridge\Sdk\Exceptions\ValidationException;
use FatooraBridge\Sdk\Transport\FakeTransport;
use FatooraBridge\Sdk\Transport\Psr18Transport;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response as PsrResponse;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    private FakeTransport $transport;

    /** @var list<int> */
    private array $sleeps = [];

    protected function setUp(): void
    {
        $this->transport = new FakeTransport;
        $this->sleeps = [];
    }

    #[Test]
    public function creating_an_invoice_sends_the_body_key_and_idempotency_key(): void
    {
        $this->transport->push(202, ['success' => true, 'data' => ['id' => '01a1a034-123c-7289-a0e0-486657bd517e', 'type' => 'invoice', 'kind' => 'simplified', 'number' => 'INV-1001', 'status' => 'QUEUED', 'environment' => 'test', 'statuses' => ['local_validation' => 'pending'], 'totals' => ['tax_inclusive' => '115.00']]]);

        $document = $this->client()->invoices()->create(
            InvoiceData::simplified('INV-1001')
                ->issuedAt(new \DateTimeImmutable('2026-11-01T21:30:00Z'))
                ->customer('عميل نقدي')
                ->line('قهوة عربية', quantity: '2', unitPrice: '50.00', vat: VatCategory::standard())
                ->paidBy(PaymentMeans::CARD),
            idempotencyKey: 'order-1001',
        );

        $this->assertSame('01a1a034-123c-7289-a0e0-486657bd517e', $document->id);
        $this->assertSame('QUEUED', $document->status);
        $this->assertSame('115.00', $document->totalInclVat());
        $this->assertFalse($document->isAccepted());

        $request = $this->transport->requests[0];
        $this->assertSame('POST', $request['method']);
        $this->assertSame('https://api.example.test/api/v1/invoices', $request['url']);
        $this->assertSame('Bearer fb_test_key', $request['headers']['Authorization']);
        $this->assertSame('order-1001', $request['headers']['Idempotency-Key']);
        $this->assertSame('ar', $request['headers']['Accept-Language']);
        $this->assertSame([
            'number' => 'INV-1001',
            'kind' => 'simplified',
            'currency' => 'SAR',
            'lines' => [['name' => 'قهوة عربية', 'quantity' => '2', 'unit_price' => '50.00', 'vat_category' => 'S', 'vat_rate' => '15']],
            'issue_date' => '2026-11-02',
            'issue_time' => '00:30:00',
            'customer' => ['name' => 'عميل نقدي'],
            'payment' => ['means_code' => '48'],
        ], $request['body']);
    }

    #[Test]
    public function every_write_gets_an_idempotency_key_and_reads_never_do(): void
    {
        $client = $this->client();
        $client->invoices()->create(InvoiceData::simplified('A')->line('x', '1', '1', VatCategory::standard()));
        $client->invoices()->get('01a1a034-123c-7289-a0e0-486657bd517e');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $this->transport->requests[0]['headers']['Idempotency-Key']);
        $this->assertArrayNotHasKey('Idempotency-Key', $this->transport->requests[1]['headers']);
    }

    #[Test]
    public function notes_reference_the_original_invoice_and_use_their_own_path(): void
    {
        $this->client()->creditNotes()->create(
            NoteData::for('01a1a034-123c-7289-a0e0-486657bd517e', 'CN-1', reason: 'Returned goods')
                ->line('قهوة عربية', '1', '50.00', VatCategory::standard())
                ->paidBy(PaymentMeans::CASH),
        );
        $this->client()->debitNotes()->create(
            NoteData::forExternalInvoice('OLD-77', '2026-09-01', 'standard', 'DN-1', 'Price adjustment')
                ->line('Service', '1', '100.00', VatCategory::standard()),
        );

        [$credit, $debit] = $this->transport->requests;
        $this->assertSame('https://api.example.test/api/v1/credit-notes', $credit['url']);
        $this->assertSame('01a1a034-123c-7289-a0e0-486657bd517e', $credit['body']['original_invoice_id']);
        $this->assertSame('Returned goods', $credit['body']['reason']);
        $this->assertArrayNotHasKey('kind', $credit['body'], 'the API takes the kind of the original invoice');
        $this->assertSame('https://api.example.test/api/v1/debit-notes', $debit['url']);
        $this->assertSame(['number' => 'OLD-77', 'issue_date' => '2026-09-01'], $debit['body']['original_invoice']);
        $this->assertSame('standard', $debit['body']['kind']);
    }

    #[Test]
    public function error_responses_become_typed_exceptions(): void
    {
        $cases = [
            [401, 'UNAUTHENTICATED', AuthenticationException::class],
            [404, 'NOT_FOUND', NotFoundException::class],
            [409, 'DUPLICATE_DOCUMENT_NUMBER', ConflictException::class],
            [422, 'INVALID_INVOICE', ValidationException::class],
        ];
        foreach ($cases as [$status, $code, $class]) {
            $this->transport->push($status, ['success' => false, 'error' => ['code' => $code, 'message' => 'm', 'details' => [['code' => 'BUYER_REQUIRED', 'field' => 'customer', 'message' => 'Standard (B2B) documents need buyer details.']]], 'request_id' => 'req_9']);
            try {
                $this->client()->invoices()->get('01a1a034-123c-7289-a0e0-486657bd517e');
                $this->fail("expected {$class}");
            } catch (\Throwable $e) {
                $this->assertInstanceOf($class, $e);
                $this->assertSame($code, $e->errorCode);
                $this->assertSame('req_9', $e->requestId);
            }
        }

        $this->transport->push(422, ['success' => false, 'error' => ['code' => 'INVALID_INVOICE', 'message' => 'Invoice validation failed.', 'details' => [['code' => 'CREDIT_EXCEEDS_INVOICE', 'field' => 'lines', 'message' => 'Too much.']]]]);
        try {
            $this->client()->creditNotes()->create(NoteData::for('01a1a034-123c-7289-a0e0-486657bd517e', 'CN-2', 'x')->line('a', '1', '1', VatCategory::standard()));
        } catch (ValidationException $e) {
            $this->assertSame(['CREDIT_EXCEEDS_INVOICE'], $e->codes());
            $this->assertSame(['lines' => ['Too much.']], $e->errors());
        }
    }

    #[Test]
    public function reads_and_keyed_writes_are_retried_on_network_errors_rate_limits_and_server_errors(): void
    {
        $this->transport
            ->pushNetworkError()
            ->push(503, ['success' => false, 'error' => ['code' => 'HTTP_503', 'message' => 'down']])
            ->push(200, ['success' => true, 'data' => ['id' => '01a1a034-123c-7289-a0e0-486657bd517e', 'status' => 'CLEARED']]);

        $document = $this->client()->invoices()->get('01a1a034-123c-7289-a0e0-486657bd517e');

        $this->assertTrue($document->isAccepted());
        $this->assertCount(3, $this->transport->requests);
        $this->assertCount(2, $this->sleeps);

        $this->transport
            ->push(429, ['success' => false, 'error' => ['code' => 'RATE_LIMITED', 'message' => 'slow down']], ['Retry-After' => '7'])
            ->push(202, ['success' => true, 'data' => ['id' => '01a1a034-123c-7289-a0e0-486657bd5000', 'status' => 'QUEUED']]);
        $this->client()->invoices()->create(InvoiceData::simplified('B')->line('x', '1', '1', VatCategory::standard()), 'order-b');

        $this->assertSame(7000, end($this->sleeps), 'Retry-After is respected');
        $this->assertSame('order-b', $this->transport->requests[3]['headers']['Idempotency-Key']);
        $this->assertSame('order-b', $this->transport->requests[4]['headers']['Idempotency-Key'], 'the resend carries the same key');
    }

    #[Test]
    public function client_errors_are_not_retried_and_retries_stop_at_the_limit(): void
    {
        $this->transport->push(422, ['success' => false, 'error' => ['code' => 'VALIDATION_FAILED', 'message' => 'bad']]);
        try {
            $this->client()->invoices()->create(InvoiceData::simplified('C')->line('x', '1', '1', VatCategory::standard()));
        } catch (ValidationException) {
        }
        $this->assertCount(1, $this->transport->requests);

        $this->transport->pushNetworkError()->pushNetworkError()->pushNetworkError();
        $this->expectException(NetworkException::class);
        try {
            $this->client()->ping();
        } finally {
            $this->assertCount(4, $this->transport->requests, '1 attempt + 2 retries');
        }
    }

    #[Test]
    public function server_errors_surface_after_the_retries(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->transport->push(500, ['success' => false, 'error' => ['code' => 'INTERNAL_ERROR', 'message' => 'Quote the request_id'], 'request_id' => 'req_x']);
        }

        $this->expectException(ServerException::class);
        $this->client()->invoices()->get('01a1a034-123c-7289-a0e0-486657bd517e');
    }

    #[Test]
    public function lists_files_and_lookups_use_the_documented_paths(): void
    {
        $this->transport->push(200, ['success' => true, 'data' => [['id' => '01a1a034-123c-7289-a0e0-486657bd517e', 'status' => 'REPORTED']], 'meta' => ['next_cursor' => 'abc', 'prev_cursor' => null]]);
        $page = $this->client()->invoices()->list(['status' => 'REPORTED'], limit: 10);
        $this->assertSame('/api/v1/invoices?filter%5Bstatus%5D=REPORTED&limit=10', $this->transport->requests[0]['path']);
        $this->assertTrue($page->hasMore());
        $this->assertSame('REPORTED', $page->items[0]->status);

        $this->transport->push(200, ['success' => true, 'data' => []]);
        $this->assertNull($this->client()->creditNotes()->findByExternalRef('woo:1:refund:9'));
        $this->assertSame('/api/v1/credit-notes?filter%5Bexternal_ref%5D=woo%3A1%3Arefund%3A9&limit=1', $this->transport->requests[1]['path']);

        $this->client()->invoices()->pdf('01a1a034-123c-7289-a0e0-486657bd517e');
        $this->client()->invoices()->xml('01a1a034-123c-7289-a0e0-486657bd517e', signed: true);
        $this->assertSame('/api/v1/invoices/01a1a034-123c-7289-a0e0-486657bd517e/pdf', $this->transport->requests[2]['path']);
        $this->assertSame('application/pdf', $this->transport->requests[2]['headers']['Accept']);
        $this->assertSame('/api/v1/invoices/01a1a034-123c-7289-a0e0-486657bd517e/xml?variant=signed', $this->transport->requests[3]['path']);
    }

    #[Test]
    public function ids_are_checked_before_they_reach_a_url(): void
    {
        $this->expectExceptionMessage("'../ping' is not a document id.");
        $this->client()->invoices()->get('../ping');
    }

    #[Test]
    public function the_key_and_base_url_are_checked(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Client('fb_test_key', 'http://api.example.test');
    }

    #[Test]
    public function the_request_log_never_contains_the_key_or_bodies(): void
    {
        $entries = [];
        $this->client()->onRequest(function (array $entry) use (&$entries) {
            $entries[] = $entry;
        })->ping();

        $this->assertSame(['method', 'path', 'status', 'request_id', 'attempt', 'ms'], array_keys($entries[0]));
        $this->assertStringNotContainsString('fb_test_key', (string) json_encode($entries));
    }

    #[Test]
    public function any_psr18_client_can_carry_the_requests(): void
    {
        $mock = new MockHandler([new PsrResponse(200, ['Content-Type' => 'application/json'], '{"success":true,"data":{"environment":"live"}}')]);
        $client = new Client('fb_live_key', 'https://api.example.test', new Psr18Transport(new Guzzle(['handler' => HandlerStack::create($mock)]), new HttpFactory, new HttpFactory));

        $this->assertSame('live', $client->ping()['environment']);
        $this->assertSame('Bearer fb_live_key', $mock->getLastRequest()->getHeaderLine('Authorization'));
    }

    #[Test]
    public function builders_refuse_float_like_amounts_and_bad_exemption_codes(): void
    {
        try {
            InvoiceData::simplified('X')->line('a', '1', '1,5', VatCategory::standard());
            $this->fail('expected an exception');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('unitPrice must be a non-negative decimal string', $e->getMessage());
        }

        $this->assertSame(['vat_category' => 'Z', 'vat_rate' => '0', 'exemption_reason_code' => 'VATEX-SA-35', 'exemption_reason_text' => 'Medicines'], VatCategory::zeroRated('VATEX-SA-35', 'Medicines')->toArray());
        $this->expectException(InvalidArgumentException::class);
        VatCategory::exempt('not a code');
    }

    private function client(): Client
    {
        return (new Client('fb_test_key', 'https://api.example.test', $this->transport, language: 'ar'))
            ->setSleeper(function (int $ms) {
                $this->sleeps[] = $ms;
            });
    }
}
