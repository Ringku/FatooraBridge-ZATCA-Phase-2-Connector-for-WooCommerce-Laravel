<?php

declare(strict_types=1);

namespace FatooraBridge\Laravel;

use FatooraBridge\Laravel\Console\PingCommand;
use FatooraBridge\Sdk\Client;
use FatooraBridge\Sdk\Transport\Psr18Transport;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

/**
 * Registers the FatooraBridge client (on Laravel's bundled Guzzle), the config file and the
 * fatoorabridge:ping command.
 */
final class FatooraBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/fatoorabridge.php', 'fatoorabridge');

        $this->app->singleton(Client::class, function (Application $app): Client {
            $config = $app['config']['fatoorabridge'];
            if (blank($config['api_key']) || blank($config['base_url'])) {
                throw new InvalidArgumentException('Set FATOORABRIDGE_URL and FATOORABRIDGE_API_KEY (config/fatoorabridge.php).');
            }
            $language = $config['language'] ?: (str_starts_with((string) $app->getLocale(), 'ar') ? 'ar' : 'en');
            $factory = new HttpFactory;
            $guzzle = new Guzzle([
                'timeout' => (float) $config['timeout'],
                'connect_timeout' => min((float) $config['timeout'], 10.0),
                // Never forward the API key to another host.
                'allow_redirects' => false,
                'http_errors' => false,
            ]);

            $client = new Client(
                apiKey: (string) $config['api_key'],
                baseUrl: (string) $config['base_url'],
                transport: new Psr18Transport($guzzle, $factory, $factory),
                timeout: (float) $config['timeout'],
                maxRetries: (int) $config['retries'],
                language: $language,
            );

            return $client->onRequest(function (array $entry): void {
                if ($entry['status'] === 0 || $entry['status'] >= 500) {
                    Log::warning('FatooraBridge API request failed', $entry);
                }
            });
        });
        $this->app->alias(Client::class, 'fatoorabridge');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/fatoorabridge.php' => config_path('fatoorabridge.php')], 'fatoorabridge-config');
            $this->commands([PingCommand::class]);
        }
    }
}
