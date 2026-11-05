<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Merchant-facing explanations of ZATCA codes seen in the official Sandbox API 2.1.0 files
 * (docs/zatca-sources/zatca-api-sandbox-2.1.0.md) and in our live sandbox runs. The codes are
 * ZATCA's; the cause/fix texts are ours, so every entry is `verified=false` and is shown as
 * "FatooraBridge interpretation" until checked against official guidance. The Arabic texts are
 * our own explanations too (not ZATCA wording) and use the terms of ZATCA's Arabic pages.
 */
class ZatcaErrorCatalogSeeder extends Seeder
{
    public function run(): void
    {
        $entries = [
            ['invalid-invoice-hash', 'Invoice hash does not match the invoice', 'The hash sent with the invoice differs from the hash ZATCA computed from the XML, usually because the XML was changed after signing.', 'Do not edit signed XML. Contact support with the document ID; FatooraBridge resends only the stored signed file.', 'API 2.1.0 reporting examples'],
            ['invoiceHash_QRCODE_INVALID', 'QR code hash does not match the invoice', 'The invoice hash inside the QR code (tag 6) differs from the invoice hash.', 'The QR code must be generated from the signed invoice. Contact support with the document ID.', 'API 2.1.0 reporting examples; Security Features standard §4.1'],
            ['invoiceTimeStamp_QRCODE_INVALID', 'QR code timestamp does not match the invoice', 'The timestamp in the QR code (tag 3) differs from the invoice issue date and time.', 'Contact support with the document ID; the QR timestamp must equal IssueDate and IssueTime.', 'Live sandbox run 2026-10-21 (register Z-QR-03)'],
            ['BR-KSA-98', 'Simplified invoice reported late', 'ZATCA expects simplified invoices to be reported within 24 hours of issue.', 'Make sure documents are submitted promptly; check queue health if this repeats.', 'API 2.1.0 examples; Detailed Technical Guideline §4.3.1'],
            ['BR-CO-17', 'VAT amount calculation warning', 'ZATCA recalculated a VAT category amount and found a difference with the invoice.', 'Check the line amounts and VAT rates of the original order.', 'API 2.1.0 examples'],
            ['BR-KSA-51', 'Line amount with VAT warning', 'ZATCA recalculated a line amount including VAT and found a difference.', 'Check quantities, prices and discounts of the affected line.', 'API 2.1.0 examples'],
            ['Missing-ComplianceSteps', 'Compliance checks not completed', 'A production CSID was requested before all required compliance checks passed.', 'Finish the compliance checks in the onboarding wizard, then request the production CSID again.', 'API 2.1.0 onboarding'],
            ['Invalid-OTP', 'OTP not accepted', 'The one-time password from the Fatoora portal is wrong or has expired.', 'Generate a new OTP in the Fatoora portal and enter it within its validity period.', 'API 2.1.0 onboarding'],
            ['Invalid-CSR', 'Certificate signing request not accepted', 'ZATCA could not accept the CSR generated for this EGS unit.', 'Check the business and EGS details in the onboarding wizard and generate a new CSR.', 'API 2.1.0 onboarding'],
        ];

        // Arabic texts: [title, cause, fix].
        $arabic = [
            'invalid-invoice-hash' => ['تجزئة الفاتورة لا تطابق الفاتورة', 'التجزئة المرسلة مع الفاتورة تختلف عن التجزئة التي احتسبتها الهيئة من ملف XML، وغالبًا يحدث ذلك عند تعديل الملف بعد توقيعه.', 'لا تعدّل ملف XML بعد توقيعه. تواصل مع الدعم مع ذكر معرّف المستند؛ فالمنصة تعيد إرسال الملف الموقّع المحفوظ فقط.'],
            'invoiceHash_QRCODE_INVALID' => ['تجزئة رمز QR لا تطابق الفاتورة', 'تجزئة الفاتورة داخل رمز QR (الحقل 6) تختلف عن تجزئة الفاتورة.', 'يجب إنشاء رمز QR من الفاتورة الموقّعة. تواصل مع الدعم مع ذكر معرّف المستند.'],
            'invoiceTimeStamp_QRCODE_INVALID' => ['الطابع الزمني في رمز QR لا يطابق الفاتورة', 'الطابع الزمني في رمز QR (الحقل 3) يختلف عن تاريخ إصدار الفاتورة ووقته.', 'تواصل مع الدعم مع ذكر معرّف المستند؛ يجب أن يساوي الطابع الزمني تاريخ الإصدار ووقته.'],
            'BR-KSA-98' => ['الإبلاغ عن الفاتورة المبسطة متأخر', 'تتوقع الهيئة الإبلاغ عن الفواتير المبسطة خلال 24 ساعة من إصدارها.', 'تأكد من إرسال المستندات فور إصدارها، وراجع حالة قائمة الإرسال إن تكرر ذلك.'],
            'BR-CO-17' => ['ملاحظة على احتساب مبلغ الضريبة', 'أعادت الهيئة احتساب مبلغ ضريبة إحدى الفئات ووجدت فرقًا عن الفاتورة.', 'راجع مبالغ البنود ونسب الضريبة في الطلب الأصلي.'],
            'BR-KSA-51' => ['ملاحظة على مبلغ البند شامل الضريبة', 'أعادت الهيئة احتساب مبلغ أحد البنود شاملًا الضريبة ووجدت فرقًا.', 'راجع الكميات والأسعار والخصومات في البند المعني.'],
            'Missing-ComplianceSteps' => ['فحوصات الامتثال غير مكتملة', 'طُلب معرّف ختم التشفير للإنتاج قبل اجتياز جميع فحوصات الامتثال المطلوبة.', 'أكمل فحوصات الامتثال في معالج التسجيل، ثم اطلب معرّف ختم التشفير للإنتاج مجددًا.'],
            'Invalid-OTP' => ['رمز التحقق غير مقبول', 'رمز التحقق لمرة واحدة من بوابة «فاتورة» غير صحيح أو انتهت صلاحيته.', 'أنشئ رمز تحقق جديدًا من بوابة «فاتورة» وأدخله خلال مدة صلاحيته.'],
            'Invalid-CSR' => ['طلب توقيع الشهادة غير مقبول', 'لم تتمكن الهيئة من قبول طلب توقيع الشهادة (CSR) المُنشأ لوحدة الفوترة هذه.', 'راجع بيانات المنشأة ووحدة الفوترة في معالج التسجيل وأنشئ طلبًا جديدًا.'],
        ];

        foreach ($entries as [$code, $title, $cause, $fix, $reference]) {
            $existing = DB::table('zatca_error_catalog')->where('source', 'zatca_api')->where('code', $code)->value('id');
            DB::table('zatca_error_catalog')->updateOrInsert(['source' => 'zatca_api', 'code' => $code], [
                'id' => $existing ?? (string) Str::uuid7(),
                'verified' => false,
                'title_en' => $title,
                'cause_en' => $cause,
                'fix_en' => $fix,
                'title_ar' => $arabic[$code][0] ?? null,
                'cause_ar' => $arabic[$code][1] ?? null,
                'fix_ar' => $arabic[$code][2] ?? null,
                'doc_reference' => $reference,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
