<?php

namespace App\Modules\Documents\Pdf;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * Local Chrome/Chromium in headless mode, for development machines without the Gotenberg
 * container. Each render uses a throwaway profile directory and leaves nothing behind.
 */
final class ChromePdfRenderer implements PdfRenderer
{
    public function __construct(
        private readonly ?string $binary,
        private readonly int $timeoutSeconds,
    ) {}

    public function render(string $html): string
    {
        if ($this->binary === null || $this->binary === '' || ! is_file($this->binary)) {
            throw new PdfRenderingFailed('No Chrome binary is configured (FATOORA_CHROME_BINARY).');
        }

        $dir = storage_path('framework/pdf/'.Str::uuid7());
        File::ensureDirectoryExists($dir.'/profile');
        try {
            File::put($dir.'/index.html', $html);
            $result = Process::timeout($this->timeoutSeconds)->run([
                $this->binary,
                '--headless=new',
                '--disable-gpu',
                '--no-first-run',
                '--no-default-browser-check',
                '--disable-extensions',
                '--user-data-dir='.$dir.'/profile',
                '--no-pdf-header-footer',
                '--print-to-pdf='.$dir.'/out.pdf',
                'file:///'.ltrim(str_replace('\\', '/', $dir.'/index.html'), '/'),
            ]);

            $pdf = is_file($dir.'/out.pdf') ? (string) file_get_contents($dir.'/out.pdf') : '';
            if (! str_starts_with($pdf, '%PDF')) {
                throw new PdfRenderingFailed('Chrome did not produce a PDF (exit code '.$result->exitCode().').');
            }

            return $pdf;
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
