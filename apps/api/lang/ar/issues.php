<?php

/*
| Arabic texts of our own validation issues (business rules, QR and stamp checks), keyed by
| issue code. Messages from the official ZATCA SDK, the UBL schema and ZATCA's API are never
| translated: they are shown exactly as the tool or ZATCA returned them.
|
| Placeholders: :part (address part, see "address_parts"), :tag / :label (QR tag), :list
| (accepted codes, copied from the English solution).
*/

return [

    'address_parts' => [
        'street' => 'اسم الشارع',
        'building_number' => 'رقم المبنى',
        'district' => 'الحي',
        'city' => 'المدينة',
        'postal_code' => 'الرمز البريدي',
        'country_code' => 'رمز الدولة',
        'country_subentity' => 'المنطقة',
    ],

    'qr_tags' => [
        1 => 'اسم البائع',
        2 => 'الرقم الضريبي للبائع',
        3 => 'الطابع الزمني',
        4 => 'الإجمالي شامل الضريبة',
        5 => 'إجمالي الضريبة',
        6 => 'تجزئة الفاتورة',
        7 => 'التوقيع',
        8 => 'المفتاح العام',
        9 => 'توقيع الشهادة',
    ],

    'codes' => [
        // Seller
        'SELLER_VAT_NUMBER_REQUIRED' => ['الرقم الضريبي للبائع غير موجود.', 'أكمل بيانات المنشأة في صفحة بيانات المنشأة.'],
        'SELLER_VAT_NUMBER_INVALID' => ['الرقم الضريبي للبائع يجب أن يتكون من 15 رقمًا ويبدأ وينتهي بالرقم 3.', 'أكمل بيانات المنشأة في صفحة بيانات المنشأة.'],
        'SELLER_IDENTIFICATION_REQUIRED' => ['رقم السجل التجاري للبائع غير موجود.', 'أكمل بيانات المنشأة في صفحة بيانات المنشأة.'],
        'SELLER_IDENTIFICATION_INVALID' => ['رقم السجل التجاري للبائع يقبل الحروف والأرقام فقط.', 'أكمل بيانات المنشأة في صفحة بيانات المنشأة.'],
        'SELLER_ADDRESS_INCOMPLETE' => ['عنوان البائع ينقصه :part.', 'أكمل بيانات المنشأة في صفحة بيانات المنشأة.'],
        'SELLER_BUILDING_NUMBER_INVALID' => ['رقم مبنى البائع يجب أن يتكون من 4 أرقام.', 'أكمل بيانات المنشأة في صفحة بيانات المنشأة.'],
        'SELLER_POSTAL_CODE_INVALID' => ['الرمز البريدي للبائع يجب أن يتكون من 5 أرقام.', 'أكمل بيانات المنشأة في صفحة بيانات المنشأة.'],

        // Buyer
        'BUYER_NAME_REQUIRED' => ['الفواتير الضريبية (بين المنشآت) تتطلب اسم المشتري.', 'أرسل customer.name أو customer_id.'],
        'BUYER_IDENTIFICATION_REQUIRED' => ['الفواتير الضريبية تتطلب الرقم الضريبي للمشتري، أو معرّفًا آخر إن لم يكن مسجلًا في ضريبة القيمة المضافة.', 'أرسل customer.vat_number، أو customer.other_id مع other_id_scheme.'],
        'BUYER_VAT_NUMBER_INVALID' => ['الرقم الضريبي للمشتري يجب أن يتكون من 15 رقمًا ويبدأ وينتهي بالرقم 3.', 'صحّح الرقم الضريبي أو أرسل other_id بدلًا منه.'],
        'BUYER_VAT_NUMBER_NOT_ALLOWED' => ['فاتورة التصدير لا تحمل رقمًا ضريبيًا للمشتري.', 'احذف vat_number للمشترين من خارج المملكة.'],
        'BUYER_ID_INVALID' => ['معرّف المشتري يقبل الحروف والأرقام فقط.', 'احذف المسافات والرموز من other_id.'],
        'BUYER_ID_SCHEME_INVALID' => ['نوع معرّف المشتري غير مقبول لدى الهيئة.', 'استخدم أحد الأنواع: :list.'],
        'BUYER_ADDRESS_INCOMPLETE' => ['عنوان المشتري ينقصه :part.', 'أرسل حقل :part في عنوان المشتري.'],
        'BUYER_POSTAL_CODE_INVALID' => ['الرمز البريدي للمشتري داخل المملكة يجب أن يتكون من 5 أرقام.', 'صحّح customer.address.postal_code.'],

        // Document
        'SUPPLY_DATE_REQUIRED' => ['الفاتورة الضريبية تتطلب تاريخ التوريد.', 'أرسل supply_date (تاريخ توريد السلع أو تقديم الخدمات).'],
        'ISSUE_DATE_IN_FUTURE' => ['لا يمكن أن يكون تاريخ الإصدار بعد تاريخ اليوم (بتوقيت المملكة).', 'استخدم تاريخ اليوم أو تاريخًا سابقًا.'],
        'BILLING_REFERENCE_REQUIRED' => ['الإشعار الدائن أو المدين يجب أن يشير إلى الفاتورة الأصلية.', 'أرسل رقم الفاتورة الأصلية.'],
        'NOTE_REASON_REQUIRED' => ['الإشعار الدائن أو المدين يتطلب سبب الإصدار.', 'أرسل السبب، مثل «بضاعة مرتجعة».'],
        'PAYMENT_MEANS_REQUIRED' => ['الإشعار الدائن أو المدين يتطلب رمز وسيلة الدفع لحمل سبب الإصدار.', 'أرسل payment.means_code.'],
        'PAYMENT_MEANS_CODE_INVALID' => ['رمز وسيلة الدفع غير مقبول.', 'استخدم أحد الرموز: :list.'],
        'SIMPLIFIED_FLAG_NOT_ALLOWED' => ['الفاتورة المبسطة تقبل فقط علامات: طرف ثالث، أو اسمية، أو ملخصة.', 'احذف علامة التصدير أو الفوترة الذاتية.'],
        'SELF_BILLED_EXPORT_NOT_ALLOWED' => ['فاتورة التصدير لا تكون فوترة ذاتية.', 'احذف إحدى العلامتين.'],
        'CHARGE_REASON_REQUIRED' => ['كل رسم على مستوى المستند يحتاج إلى رمز السبب ونص السبب.', 'أرسل reason_code و reason للرسم.'],

        // VAT
        'NOT_SUBJECT_TO_VAT_MIXED' => ['البنود «خارج نطاق الضريبة» (الفئة O) لا تُجمع مع فئات ضريبية أخرى في مستند واحد.', 'أصدر مستندًا مستقلًا لبنود الفئة O.'],
        'SDK_STANDARD_WITH_EXEMPTIONS' => ['أداة الهيئة الرسمية (SDK 3.0.8) ترفض المستندات التي تجمع بنودًا بالنسبة الأساسية مع بنود بالنسبة الصفرية أو معفاة، مع أن مثال معيار XML نفسه يجمعها.', 'أصدر البنود الخاضعة للنسبة الأساسية في مستند مستقل حتى تقبلها الأداة.'],
        'SDK_LINE_VAT_NOT_EXACT' => ['ضريبة هذا البند فيها أكثر من خانتين عشريتين قبل التقريب؛ وأداة الهيئة الرسمية (SDK 3.0.8) تنبّه على ذلك في الفواتير المبسطة.', 'عدّل السعر أو الكمية لتكون الضريبة بخانتين عشريتين.'],
        'SDK_MULTIPLE_ALLOWANCE_CHARGES' => ['أداة الهيئة الرسمية (SDK 3.0.8) لا تستطيع فحص مستند فيه أكثر من خصم أو رسم واحد على مستوى المستند، مع أن المعيار يسمح بذلك.', 'اجمع الخصومات أو الرسوم في بند واحد إن أمكن.'],

        // QR code
        'QR_MISSING' => ['المستند لا يحمل رمز الاستجابة السريعة (QR).', null],
        'QR_TOO_LONG' => ['رمز QR أطول من 700 حرف.', null],
        'QR_MALFORMED' => ['رمز QR ليس بصيغة TLV مرمّزة بـ Base64.', null],
        'QR_TAG_MISSING' => ['الحقل :tag (:label) غير موجود في رمز QR.', null],
        'QR_TAG_MISMATCH' => ['الحقل :tag (:label) في رمز QR لا يطابق الفاتورة.', null],

        // Cryptographic stamp
        'SIGNATURE_MISSING' => ['المستند لا يحمل ختم التشفير.', null],
        'SIGNATURE_INVALID' => ['قيمة التوقيع لا تتحقق بالشهادة المضمّنة.', null],
        'CERTIFICATE_INVALID' => ['تعذّرت قراءة شهادة التوقيع.', null],
        'INVOICE_HASH_MISMATCH' => ['محتوى الفاتورة لا يطابق التجزئة الموقّعة؛ أي أنه عُدّل بعد التوقيع.', null],
        'SIGNED_PROPERTIES_MISMATCH' => ['الخصائص الموقّعة لا تطابق تجزئتها.', null],
        'SIGNING_CERTIFICATE_MISMATCH' => ['مرجع شهادة التوقيع لا يطابق الشهادة المضمّنة.', null],
    ],
];
