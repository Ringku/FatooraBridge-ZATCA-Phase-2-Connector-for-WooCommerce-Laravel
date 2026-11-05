<?php

namespace App\Modules\Documents\Pdf;

use App\Modules\ComplianceEngine\Contracts\Canonical\Address;
use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalDocument;
use App\Modules\ComplianceEngine\Contracts\Canonical\DocumentType;
use App\Modules\ComplianceEngine\Contracts\Canonical\InvoiceKind;
use App\Modules\ComplianceEngine\Contracts\Canonical\Party;
use App\Modules\ComplianceEngine\Contracts\Qr\QrCodeService;
use App\Modules\ComplianceEngine\Contracts\Xml\XmlEngine;
use App\Modules\Documents\Domain\Enums\DocumentStatus;
use App\Modules\Documents\Domain\Models\Document;
use App\Modules\Documents\Domain\Services\CanonicalDocumentFactory;
use App\Modules\Documents\Infrastructure\ArtifactStore;
use Brick\Math\BigDecimal;
use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use IntlDateFormatter;

/**
 * Bilingual (Arabic first, English alongside) PDF of a signed invoice, credit note or debit note.
 *
 * Built from the stored canonical document, never from client input, so the PDF shows exactly
 * what was signed. Once ZATCA cleared a document its QR code comes from the cleared XML.
 * The PDF is stored as an artifact once the document reached a final ZATCA status; before
 * that it is rendered on every request because the QR code and notices can still change.
 */
final class InvoicePdf
{
    private const FINAL = [
        DocumentStatus::Reported,
        DocumentStatus::ReportedWithWarnings,
        DocumentStatus::Cleared,
        DocumentStatus::ClearedWithWarnings,
    ];

    public function __construct(
        private readonly PdfRenderer $renderer,
        private readonly ArtifactStore $artifacts,
        private readonly CanonicalDocumentFactory $canonical,
        private readonly QrCodeService $qr,
    ) {}

    public function fileName(Document $document): string
    {
        return preg_replace('/\.xml$/', '.pdf', XmlEngine::fileName($this->canonical->fromModel($document)));
    }

    public function pdf(Document $document): string
    {
        $cacheable = in_array($document->status, self::FINAL, true);
        if ($cacheable && ($stored = $this->artifacts->get($document, 'pdf')) !== null) {
            return $stored;
        }

        $pdf = $this->renderer->render($this->html($document));
        if ($cacheable && ! $this->artifacts->has($document, 'pdf')) {
            $this->artifacts->put($document, 'pdf', $pdf, 'application/pdf', 'pdf');
        }

        return $pdf;
    }

    public function html(Document $document): string
    {
        return view('pdf.invoice', $this->viewData($document))->render();
    }

    /** @return array<string, mixed> */
    public function viewData(Document $document): array
    {
        $c = $this->canonical->fromModel($document);
        $money = fn (BigDecimal $value) => $this->money($value, $c->currency);

        return [
            'fonts' => $this->fonts(),
            'title' => $this->title($c),
            'number' => $c->number,
            'uuid' => $c->uuid,
            'issue' => [
                'date' => $c->issueDate,
                'hijri' => $this->hijri($c->issueDate),
                'time' => substr($c->issueTime, 0, 8),
            ],
            'supplyDate' => $c->supplyDate,
            'currency' => $c->currency,
            'seller' => $this->party($c->seller),
            'buyer' => $c->buyer ? $this->party($c->buyer) : null,
            'references' => array_map(fn ($r) => [
                'number' => $r->number,
                'date' => $r->issueDate,
                'reason' => $r->reason,
            ], $c->billingReferences),
            'lines' => array_map(fn ($l) => [
                'no' => $l->lineNo,
                'name' => $l->name,
                'nameAr' => $l->nameAr,
                'quantity' => $this->quantity($l->quantity),
                'unitPrice' => $money($l->unitPrice),
                'discount' => $l->discount->isZero() ? null : $money($l->discount),
                'net' => $money($l->netAmount),
                'vatRate' => $this->percent($l->vatRate),
                'vat' => $money($l->vatAmount),
                'total' => $money($l->totalInclVat),
            ], $c->lines),
            'taxSubtotals' => array_map(fn ($t) => [
                'category' => $this->category($t->category),
                'rate' => $this->percent($t->rate),
                'taxable' => $money($t->taxableAmount),
                'tax' => $money($t->taxAmount),
                'reason' => $t->exemptionReasonText,
            ], $c->taxSubtotals),
            'totals' => array_filter([
                ['ar' => 'الإجمالي غير شامل ضريبة القيمة المضافة', 'en' => 'Total excluding VAT', 'value' => $money($c->totals->lineExtension)],
                $c->totals->allowances->isZero() ? null : ['ar' => 'الخصومات', 'en' => 'Discounts', 'value' => $money($c->totals->allowances)],
                $c->totals->charges->isZero() ? null : ['ar' => 'الرسوم', 'en' => 'Charges', 'value' => $money($c->totals->charges)],
                $c->totals->lineExtension->isEqualTo($c->totals->taxExclusive) ? null : ['ar' => 'المبلغ الخاضع للضريبة', 'en' => 'Taxable amount', 'value' => $money($c->totals->taxExclusive)],
                ['ar' => 'مجموع ضريبة القيمة المضافة', 'en' => 'Total VAT', 'value' => $money($c->totals->tax)],
                ['ar' => 'الإجمالي شامل ضريبة القيمة المضافة', 'en' => 'Total including VAT', 'value' => $money($c->totals->taxInclusive), 'strong' => $c->totals->prepaid->isZero()],
                $c->totals->prepaid->isZero() ? null : ['ar' => 'المبلغ المدفوع مسبقًا', 'en' => 'Prepaid amount', 'value' => $money($c->totals->prepaid)],
                $c->totals->prepaid->isZero() ? null : ['ar' => 'المبلغ المستحق', 'en' => 'Amount due', 'value' => $money($c->totals->payable), 'strong' => true],
            ]),
            'qrSvg' => $this->qrSvg($document),
            'notices' => $this->notices($document, $c),
        ];
    }

    /** @return array{ar: string, en: string} */
    private function title(CanonicalDocument $c): array
    {
        return match (true) {
            $c->type === DocumentType::CreditNote => ['ar' => 'إشعار دائن', 'en' => 'Credit Note'],
            $c->type === DocumentType::DebitNote => ['ar' => 'إشعار مدين', 'en' => 'Debit Note'],
            $c->kind === InvoiceKind::Simplified => ['ar' => 'فاتورة ضريبية مبسطة', 'en' => 'Simplified Tax Invoice'],
            default => ['ar' => 'فاتورة ضريبية', 'en' => 'Tax Invoice'],
        };
    }

    /** @return list<array{ar: string, en: string}> */
    private function notices(Document $document, CanonicalDocument $c): array
    {
        $notices = [];
        if ($c->environment !== 'live') {
            $notices[] = ['ar' => 'نسخة من بيئة الاختبار، وليست فاتورة ضريبية صالحة', 'en' => 'Test environment copy. Not a valid tax invoice.'];
        }
        $cleared = in_array($document->status, [DocumentStatus::Cleared, DocumentStatus::ClearedWithWarnings], true);
        if ($c->kind === InvoiceKind::Standard && ! $cleared) {
            $notices[] = ['ar' => 'لم يتم اعتماد هذا المستند من الهيئة بعد', 'en' => 'This document has not been cleared by ZATCA yet.'];
        }

        return $notices;
    }

    /** @return array<string, mixed> */
    private function party(Party $party): array
    {
        return [
            'name' => $party->name,
            'nameAr' => $party->nameAr,
            'vat' => $party->vatNumber,
            'cr' => $party->commercialRegistration,
            'otherId' => $party->otherId,
            'otherIdScheme' => $party->otherIdScheme,
            'address' => $party->address ? $this->address($party->address) : [],
        ];
    }

    /** @return list<string> National address lines: building, street, district / city, postal code, region. */
    private function address(Address $a): array
    {
        $join = fn (array $parts, string $glue) => implode($glue, array_filter($parts, fn ($p) => $p !== null && $p !== ''));

        return array_values(array_filter([
            $join([$a->buildingNumber, $a->street], ' '),
            $join([$a->district, $a->additionalNumber ? "({$a->additionalNumber})" : null], ' '),
            $join([$a->city, $a->postalCode], ' '),
            $join([$a->countrySubentity, $a->countryCode], ', '),
        ]));
    }

    /** @return array{ar: string, en: string} */
    private function category(string $code): array
    {
        return match ($code) {
            'S' => ['ar' => 'النسبة الأساسية', 'en' => 'Standard rate'],
            'Z' => ['ar' => 'النسبة الصفرية', 'en' => 'Zero rated'],
            'E' => ['ar' => 'معفى من الضريبة', 'en' => 'Exempt'],
            'O' => ['ar' => 'خارج نطاق الضريبة', 'en' => 'Out of scope'],
            default => ['ar' => $code, 'en' => $code],
        };
    }

    /** @return array{amount: string, currency: string} */
    private function money(BigDecimal $value, string $currency): array
    {
        return ['amount' => number_format((float) (string) $value->toScale(2), 2, '.', ','), 'currency' => $currency];
    }

    private function quantity(BigDecimal $value): string
    {
        $text = $this->plain($value);

        return str_contains($text, '.') ? $text : number_format((float) $text, 0, '.', ',');
    }

    private function percent(BigDecimal $rate): string
    {
        return $this->plain($rate).'%';
    }

    /** Decimal without trailing zeros: 15.00 -> 15, 2.500 -> 2.5. */
    private function plain(BigDecimal $value): string
    {
        $text = (string) $value;

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    private function hijri(string $date): ?string
    {
        $formatter = new IntlDateFormatter('ar-SA@calendar=islamic-umalqura;numbers=latn', IntlDateFormatter::LONG, IntlDateFormatter::NONE, 'Asia/Riyadh', IntlDateFormatter::TRADITIONAL);
        $text = $formatter->format(new DateTimeImmutable($date.' 12:00', new DateTimeZone('Asia/Riyadh')));

        return $text === false ? null : $text;
    }

    private function qrSvg(Document $document): string
    {
        return $this->qr->svg($this->qrText($document), 220);
    }

    /** The QR code in the cleared XML once ZATCA cleared the document, else the one we signed. */
    private function qrText(Document $document): string
    {
        $cleared = $this->artifacts->get($document, 'cleared_xml');
        if ($cleared !== null) {
            $dom = new DOMDocument;
            if (@$dom->loadXML($cleared, LIBXML_NONET)) {
                $xpath = new DOMXPath($dom);
                $xpath->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
                $xpath->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
                $value = trim((string) $xpath->evaluate("string(//cac:AdditionalDocumentReference[normalize-space(cbc:ID)='QR']/cac:Attachment/cbc:EmbeddedDocumentBinaryObject)"));
                if ($value !== '') {
                    return $value;
                }
            }
        }

        return (string) $document->qr_tlv_base64;
    }

    /** @return array<string, string> Font files as data URIs, so the renderer needs no network or installed fonts. */
    private function fonts(): array
    {
        static $fonts = null;

        return $fonts ??= collect([
            'arabic400' => 'ibm-plex-sans-arabic-arabic-400-normal.woff2',
            'arabic600' => 'ibm-plex-sans-arabic-arabic-600-normal.woff2',
            'latin400' => 'ibm-plex-sans-arabic-latin-400-normal.woff2',
            'latin600' => 'ibm-plex-sans-arabic-latin-600-normal.woff2',
            'riyal' => 'saudi_riyal.woff2',
        ])->map(fn (string $file) => 'data:font/woff2;base64,'.base64_encode((string) file_get_contents(resource_path("fonts/{$file}"))))->all();
    }
}
