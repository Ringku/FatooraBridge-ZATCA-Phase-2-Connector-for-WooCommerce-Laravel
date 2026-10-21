<?php

namespace App\Modules\Documents\Application\Actions;

use App\Modules\ComplianceEngine\Contracts\Qr\QrCodeService;
use App\Modules\ComplianceEngine\Contracts\Security\InvoiceSigner;
use App\Modules\ComplianceEngine\Contracts\Validation\LayerStatus;
use App\Modules\ComplianceEngine\Contracts\Xml\XmlEngine;
use App\Modules\Documents\Domain\Enums\DocumentStatus;
use App\Modules\Documents\Domain\Models\Document;
use App\Modules\Documents\Domain\Services\CanonicalDocumentFactory;
use App\Modules\Documents\Domain\Services\DocumentStateMachine;
use App\Modules\Documents\Domain\Services\DocumentTimeline;
use App\Modules\Documents\Infrastructure\ArtifactStore;
use App\Modules\ZatcaGateway\Contracts\EgsChain;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Puts a validated document into its EGS unit's chain: assigns the ICV and previous invoice
 * hash, generates the XML, signs it, adds the QR code, self-checks both, stores the signed
 * file and advances the chain, all in one transaction under the EGS row lock. Any failure leaves the chain
 * and the document exactly as they were.
 */
final class SignDocument
{
    public const SIGNED = 'signed';

    public const NOT_READY = 'not_ready';

    public const NO_EGS_UNIT = 'no_egs_unit';

    public function __construct(
        private readonly EgsChain $chain,
        private readonly CanonicalDocumentFactory $canonical,
        private readonly XmlEngine $xml,
        private readonly InvoiceSigner $signer,
        private readonly QrCodeService $qr,
        private readonly ArtifactStore $artifacts,
        private readonly DocumentStateMachine $stateMachine,
        private readonly DocumentTimeline $timeline,
    ) {}

    public function handle(Document $document): string
    {
        return DB::transaction(function () use ($document) {
            $document = Document::query()->lockForUpdate()->findOrFail($document->getKey());
            if ($document->status !== DocumentStatus::Queued || $document->local_validation_status !== LayerStatus::Passed->value) {
                return self::NOT_READY;
            }

            $egs = $this->chain->lock($document->environment);
            if ($egs === null) {
                $this->timeline->record($document, 'awaiting_egs_unit', data: ['environment' => $document->environment]);

                return self::NO_EGS_UNIT;
            }

            $canonical = $this->canonical->fromModel($document);
            $generated = $this->xml->generate($canonical, $egs->chain);
            $signed = $this->signer->sign($generated->xml, $egs->credential, now());

            // The QR needs the signature; it is excluded from the hash, so adding it keeps the
            // signature valid. Both are re-checked on the final XML before anything is stored.
            $qr = $this->qr->build($canonical, $signed);
            $finalXml = $this->qr->embed($signed->xml, $qr);
            foreach ([$this->signer->verify($finalXml), $this->qr->validate($finalXml)] as $check) {
                if ($check->status !== LayerStatus::Passed) {
                    throw new RuntimeException("Self-check ({$check->layer->value}) of the signed document failed: ".implode(', ', array_map(fn ($i) => $i->code, $check->issues)));
                }
            }

            $this->artifacts->put($document, 'signed_xml', $finalXml, 'application/xml', 'xml');

            // ICV and QR in one update: once the ICV is set the document is frozen.
            $document->forceFill([
                'egs_unit_id' => $egs->egsUnitId,
                'icv' => $egs->chain->invoiceCounter,
                'xml_version' => $generated->mapperKey,
                'qr_tlv_base64' => $qr,
            ])->save();

            DB::table('document_hashes')->insert([
                'document_id' => $document->id,
                'organization_id' => $document->organization_id,
                'egs_unit_id' => $egs->egsUnitId,
                'icv' => $egs->chain->invoiceCounter,
                'invoice_hash' => $signed->invoiceHash,
                'previous_invoice_hash' => $egs->chain->previousInvoiceHash,
                'created_at' => now(),
            ]);
            $this->chain->advance($egs, $signed->invoiceHash);

            $this->stateMachine->transition($document, DocumentStatus::Signed, [
                'icv' => $egs->chain->invoiceCounter,
                'invoice_hash' => $signed->invoiceHash,
                'certificate_serial' => $signed->certificate->serialNumber,
            ]);

            return self::SIGNED;
        });
    }
}
