<?php

declare(strict_types=1);

namespace FatooraBridge\Laravel\Tests;

use FatooraBridge\Laravel\Facades\Fatoora;
use FatooraBridge\Laravel\FatooraBridgeServiceProvider;
use FatooraBridge\Sdk\Client;
use FatooraBridge\Sdk\Data\InvoiceData;
use FatooraBridge\Sdk\Data\NoteData;
use FatooraBridge\Sdk\Data\PaymentMeans;
use FatooraBridge\Sdk\Data\VatCategory;
use FatooraBridge\Sdk\Exceptions\ValidationException;
use InvalidArgumentException;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;

final class FatooraBridgeTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [FatooraBridgeServiceProvider::class];
    }

    protected function getPackageAliases($app): array
    {
        return ['Fatoora' => Fatoora::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('fatoorabridge.base_url', 'https://api.example.test');
        $app['config']->set('fatoorabridge.api_key', 'fb_test_from_env');
    }

    #[Test]
    public function the_client_is_a_configured_singleton(): void
    {
        $client = $this->app->make(Client::class);

        $this->assertInstanceOf(Client::class, $client);
        $this->assertSame($client, $this->app->make('fatoorabridge'));
        $this->assertSame(2, config('fatoorabridge.retries'));
    }

    #[Test]
    public function a_missing_key_fails_with_a_clear_message(): void
    {
        config(['fatoorabridge.api_key' => null]);
        $this->app->forgetInstance(Client::class);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Set FATOORABRIDGE_URL and FATOORABRIDGE_API_KEY');
        $this->app->make(Client::class);
    }

    #[Test]
    public function the_fake_records_what_the_application_sends(): void
    {
        $fake = Fatoora::fake();

        $invoice = $this->issueForOrder(1001);
        Fatoora::creditNotes()->create(
            NoteData::for($invoice->id, 'CN-1001', reason: 'Returned goods')->line('Arabic coffee', '1', '50.00', VatCategory::standard())->paidBy(PaymentMeans::CASH),
        );

        $this->assertSame('QUEUED', $invoice->status);
        $fake->assertInvoiceCreated(fn (array $body) => $body['number'] === 'INV-1001' && $body['external_ref'] === 'order-1001')
            ->assertCreditNoteCreated(fn (array $body) => $body['original_invoice_id'] === $invoice->id)
            ->assertCreatedCount(2);
        $this->assertSame('order-1001', $fake->requests()[0]['headers']['Idempotency-Key']);
    }

    #[Test]
    public function fake_assertions_fail_when_nothing_matches(): void
    {
        $fake = Fatoora::fake();
        $fake->assertNothingCreated();

        $this->issueForOrder(7);

        $this->expectException(AssertionFailedError::class);
        $fake->assertInvoiceCreated(fn (array $body) => $body['number'] === 'INV-8');
    }

    #[Test]
    public function the_fake_can_answer_with_api_errors(): void
    {
        Fatoora::fake()->respond('POST /api/v1/invoices', 422, [
            'success' => false,
            'error' => ['code' => 'INVALID_INVOICE', 'message' => 'Invoice validation failed.', 'details' => [['code' => 'BUYER_REQUIRED', 'field' => 'customer', 'message' => 'Standard (B2B) documents need buyer details.']]],
        ]);

        try {
            $this->issueForOrder(9);
            $this->fail('expected a ValidationException');
        } catch (ValidationException $e) {
            $this->assertSame(['BUYER_REQUIRED'], $e->codes());
        }
    }

    #[Test]
    public function the_ping_command_reports_the_environment(): void
    {
        Fatoora::fake();

        $this->artisan('fatoorabridge:ping')
            ->expectsOutput('Connected to FatooraBridge.')
            ->expectsOutput('Environment: test (test documents, not valid for tax)')
            ->assertSuccessful();
    }

    #[Test]
    public function the_ping_command_explains_failures(): void
    {
        Fatoora::fake()->respond('GET /api/v1/ping', 401, ['success' => false, 'error' => ['code' => 'UNAUTHENTICATED', 'message' => 'Authentication is required.'], 'request_id' => 'req_1']);

        $this->artisan('fatoorabridge:ping')
            ->expectsOutput('Connection failed (UNAUTHENTICATED): Authentication is required. [request req_1]')
            ->assertFailed();
    }

    #[Test]
    public function the_command_and_config_are_published_for_the_console(): void
    {
        $this->assertArrayHasKey('fatoorabridge:ping', \Illuminate\Support\Facades\Artisan::all());
        $this->assertNotEmpty(FatooraBridgeServiceProvider::pathsToPublish(FatooraBridgeServiceProvider::class, 'fatoorabridge-config'));
    }

    /** Real API, when FATOORABRIDGE_URL and FATOORABRIDGE_API_KEY are set in the environment. */
    #[Test]
    public function the_real_client_reaches_the_api_through_laravels_guzzle(): void
    {
        $url = (string) getenv('FATOORABRIDGE_URL');
        $key = (string) getenv('FATOORABRIDGE_API_KEY');
        if ($url === '' || $key === '') {
            $this->markTestSkipped('Set FATOORABRIDGE_URL and FATOORABRIDGE_API_KEY to call a real API.');
        }
        config(['fatoorabridge.base_url' => $url, 'fatoorabridge.api_key' => $key]);
        $this->app->forgetInstance(Client::class);
        Fatoora::clearResolvedInstances();

        $this->artisan('fatoorabridge:ping')->expectsOutputToContain('Environment: test')->assertSuccessful();
        $this->assertTrue(Fatoora::validate(
            InvoiceData::simplified('LARAVEL-DRY-RUN')->issuedAt(new \DateTimeImmutable('-5 minutes'))
                ->line('Item', '1', '10.00', VatCategory::standard())->paidBy(PaymentMeans::CASH),
        )['valid']);
    }

    /** What an application would do when an order is paid. */
    private function issueForOrder(int $orderId): \FatooraBridge\Sdk\Data\Document
    {
        return Fatoora::invoices()->create(
            InvoiceData::simplified("INV-{$orderId}")
                ->customer('Walk-in customer')
                ->line('Arabic coffee', quantity: '2', unitPrice: '50.00', vat: VatCategory::standard())
                ->paidBy(PaymentMeans::CARD)
                ->externalRef("order-{$orderId}"),
            idempotencyKey: "order-{$orderId}",
        );
    }
}
