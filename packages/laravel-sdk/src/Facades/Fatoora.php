<?php

declare(strict_types=1);

namespace FatooraBridge\Laravel\Facades;

use FatooraBridge\Laravel\Testing\FatooraFake;
use FatooraBridge\Sdk\Client;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \FatooraBridge\Sdk\Resources\Documents invoices()
 * @method static \FatooraBridge\Sdk\Resources\Documents creditNotes()
 * @method static \FatooraBridge\Sdk\Resources\Documents debitNotes()
 * @method static array ping()
 * @method static array validate(\FatooraBridge\Sdk\Data\InvoiceData|array $invoice, bool $withOfficialSdk = false)
 *
 * @see Client
 */
final class Fatoora extends Facade
{
    /**
     * Swaps the client for an in-memory fake that records requests; nothing reaches the API.
     *
     *     $fake = Fatoora::fake();
     *     // ... run the code under test ...
     *     $fake->assertInvoiceCreated(fn (array $body) => $body['number'] === 'INV-1001');
     */
    public static function fake(): FatooraFake
    {
        $fake = new FatooraFake;
        static::swap($fake->client());

        return $fake;
    }

    protected static function getFacadeAccessor(): string
    {
        return Client::class;
    }
}
