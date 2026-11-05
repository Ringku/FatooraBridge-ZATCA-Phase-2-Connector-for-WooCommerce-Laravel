<?php

namespace App\Modules\Documents\Pdf;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Gotenberg sidecar (Chromium HTML route). Runs on the private network only; the page carries
 * everything it needs, so the renderer never fetches anything from outside.
 */
final class GotenbergPdfRenderer implements PdfRenderer
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly int $timeoutSeconds,
    ) {}

    public function render(string $html): string
    {
        try {
            $response = Http::timeout($this->timeoutSeconds)
                ->attach('files', $html, 'index.html', ['Content-Type' => 'text/html'])
                ->post(rtrim($this->baseUrl, '/').'/forms/chromium/convert/html', [
                    'preferCssPageSize' => 'true',
                    'printBackground' => 'true',
                ]);
        } catch (ConnectionException $e) {
            throw new PdfRenderingFailed('The PDF renderer is not reachable.', 0, $e);
        }

        if (! $response->successful() || ! str_starts_with($response->body(), '%PDF')) {
            throw new PdfRenderingFailed("The PDF renderer answered HTTP {$response->status()}.");
        }

        return $response->body();
    }
}
