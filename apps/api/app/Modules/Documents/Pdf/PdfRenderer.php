<?php

namespace App\Modules\Documents\Pdf;

/**
 * Turns a self-contained HTML page (fonts and images inline) into PDF bytes with headless
 * Chromium. Page size and margins come from the page's own @page rule.
 */
interface PdfRenderer
{
    /** @throws PdfRenderingFailed */
    public function render(string $html): string;
}
