<?php

declare(strict_types=1);

namespace FatooraBridge\Laravel\Console;

use FatooraBridge\Sdk\Client;
use FatooraBridge\Sdk\Exceptions\FatooraBridgeException;
use Illuminate\Console\Command;

/**
 * Connection test: checks the configured URL and key and shows what the key may do.
 */
final class PingCommand extends Command
{
    protected $signature = 'fatoorabridge:ping';

    protected $description = 'Test the connection to the FatooraBridge API';

    public function handle(Client $client): int
    {
        try {
            $ping = $client->ping();
        } catch (FatooraBridgeException $e) {
            $this->error("Connection failed ({$e->errorCode}): {$e->getMessage()}".($e->requestId ? " [request {$e->requestId}]" : ''));

            return self::FAILURE;
        }

        $this->info('Connected to FatooraBridge.');
        $this->line('Environment: '.($ping['environment'] ?? '?').(($ping['environment'] ?? '') === 'live' ? ' (real tax documents)' : ' (test documents, not valid for tax)'));
        $this->line('Scopes: '.implode(', ', $ping['scopes'] ?? []));

        return self::SUCCESS;
    }
}
