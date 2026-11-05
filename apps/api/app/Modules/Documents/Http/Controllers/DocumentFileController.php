<?php

namespace App\Modules\Documents\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\ComplianceEngine\Contracts\Canonical\DocumentType;
use App\Modules\ComplianceEngine\Contracts\Qr\QrCodeService;
use App\Modules\ComplianceEngine\Contracts\Xml\XmlEngine;
use App\Modules\ComplianceEngine\Qr\Tlv;
use App\Modules\Documents\Domain\Models\Document;
use App\Modules\Documents\Domain\Services\CanonicalDocumentFactory;
use App\Modules\Documents\Http\Controllers\Concerns\ScopedToDocumentType;
use App\Modules\Documents\Infrastructure\ArtifactStore;
use App\Modules\Documents\Pdf\InvoicePdf;
use App\Modules\Documents\Pdf\PdfRenderingFailed;
use App\Support\Http\ApiException;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Signed XML, PDF and QR code of an invoice. Available once the document is signed.
 */
class DocumentFileController extends Controller
{
    use ScopedToDocumentType;

    /** The public API serves invoices here; the dashboard subclass serves every document type. */
    protected ?DocumentType $documentType = DocumentType::Invoice;

    public function qr(string $id): JsonResponse
    {
        $document = $this->signed($id);
        $tags = Tlv::decode(base64_decode($document->qr_tlv_base64));
        $text = fn (int $tag) => isset($tags[$tag]) ? $tags[$tag] : null;
        $binary = fn (int $tag) => isset($tags[$tag]) ? base64_encode($tags[$tag]) : null;

        return ApiResponse::ok([
            'qr' => $document->qr_tlv_base64,
            'profile' => QrCodeService::PROFILE,
            'tags' => [
                'seller_name' => $text(1),
                'seller_vat_number' => $text(2),
                'timestamp' => $text(3),
                'total_with_vat' => $text(4),
                'vat_total' => $text(5),
                'invoice_hash' => $text(6),
                'signature' => $text(7),
                'public_key' => $binary(8),
                'certificate_signature' => $binary(9),
            ],
        ]);
    }

    public function qrSvg(string $id, QrCodeService $qr): Response
    {
        return new Response($qr->svg($this->signed($id)->qr_tlv_base64), 200, [
            'Content-Type' => 'image/svg+xml',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /**
     * The XML to share with the buyer: the ZATCA-cleared XML once clearance succeeded, else our
     * signed XML. ?variant=signed always returns the signed XML as we sent it.
     */
    public function xml(Request $request, string $id, ArtifactStore $artifacts, CanonicalDocumentFactory $canonical): Response
    {
        $document = $this->signed($id);
        $variant = $request->query('variant') !== 'signed' && $artifacts->has($document, 'cleared_xml') ? 'cleared' : 'signed';
        $xml = $artifacts->get($document, "{$variant}_xml") ?? throw ApiException::notFound();

        return new Response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.XmlEngine::fileName($canonical->fromModel($document)).'"',
            'X-Content-Type-Options' => 'nosniff',
            'X-Fatoora-Xml-Variant' => $variant,
        ]);
    }

    /** Bilingual PDF built from the signed document; the QR code follows the cleared XML once cleared. */
    public function pdf(string $id, InvoicePdf $pdf): Response
    {
        $document = $this->signed($id);
        try {
            $bytes = $pdf->pdf($document);
        } catch (PdfRenderingFailed $e) {
            report($e);

            throw new ApiException('PDF_UNAVAILABLE', 'The PDF could not be generated right now. Retry later.', 503);
        }

        return new Response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$pdf->fileName($document).'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function signed(string $id): Document
    {
        $document = Document::query()
            ->when($this->scopedType(), fn ($q, DocumentType $type) => $q->where('document_type', $type))
            ->findOrFail($id);
        if ($document->qr_tlv_base64 === null) {
            throw new ApiException('DOCUMENT_NOT_SIGNED', 'The document has not been signed yet.', 409);
        }

        return $document;
    }
}
