<?php

namespace Modules\MedicalRecord\Catalog;

use Modules\MedicalRecord\Catalog\FieldDefinition as F;

/**
 * Field schemas of each section, transcribed from the hospital medical-file
 * PDF (revision 01-03-2026). Labels keep the original wording (Arabic or
 * English as printed). Do not add clinical fields that are not on the paper
 * form without medical approval.
 */
final class FormFields
{
    private const YES_NO = ['yes' => 'نعم', 'no' => 'لا'];

    private const EYE = ['right' => 'يمين', 'left' => 'يسار', 'na' => 'لا ينطبق'];

    /** NIC-INDEX.02 — high-risk categories and preventive measures. */
    public static function fallRisk(): array
    {
        return [
            F::multi('high_risk', 'الأنواع التالية من المرضى لديهم خطورة عالية للسقوط', [
                'age' => 'السن أكبر من 65 والأطفال أقل من أو يساوي 6 سنوات',
                'covered_eye' => 'إحدى عينيه مغطاة (أو كلاهما)',
                'general_anesthesia' => 'تم أخذ تخدير كلي بغرض الجراحة',
                'dilating_drops' => 'قطرات توسيع',
                'anticoagulants' => 'أدوية سيولة',
                'hypoglycemics' => 'خافضات سكر',
                'sedatives' => 'مهدئات نفسية',
                'antidepressants' => 'مضادات الاكتئاب',
            ]),
            F::checklist('measures', 'في حالة المخاطر المتوسطة والمرتفعة يتم اتخاذ الإجراءات الآتية', [
                'companion' => 'التأكيد على الاحتياج لوجود مرافق',
                'room_sign' => 'وضع علامة على غرفة المريض للتعريف أنه معرض للسقوط',
                'yellow_band' => 'وضع علامة صفراء على الإسورة وملف المريض',
                'bed_rails' => 'رفع أجناب السرير',
                'hourly_observation' => 'مراقبة المريض كل ساعة وملاحظته عن قرب',
                'family_education' => 'تثقيف المريض والأسرة فيما يتعلق بمخاطر السقوط',
            ]),
            F::checklist('environment', 'البيئة والإرشاد', [
                'call_help' => 'تم إرشاد المريض كيفية استدعاء وطلب المساعدة إذا احتاج لك',
                'corridors_clear' => 'الطرقات والممرات فارغة من أي عوائق',
                'bathroom_path_clear' => 'الطريق إلى أقرب حمام خالٍ من أي عوائق',
                'companions_educated' => 'تم تثقيف الأسرة / المرافقين لمخاطر السقوط والإجراءات المناسبة لتفاديه',
                'floor_dry' => 'التأكد من خلو الأرض من أي سوائل أو انسكابات قد تؤدي للانزلاق',
            ]),
            F::textarea('note', 'ملحوظة'),
        ];
    }

    /** NIC-MR-FM-04 — initial nursing assessment. */
    public static function initialNursingAssessment(): array
    {
        return [
            F::reference('patient_age', 'العمر'),
            F::reference('clinic_allergies', 'الحساسية (من الكشف)'),
            F::reference('clinic_medications', 'الأدوية الحالية (من الكشف)'),
            F::reference('operation', 'نوع العملية'),
            F::time('arrival_time', 'توقيت الوصول'),
            F::textarea('history', 'التاريخ المرضي / الجراحي'),
            F::textarea('chief_complaint', 'الشكوى الرئيسية'),
            F::number('height_cm', 'الطول', 0, 250),
            F::number('weight_kg', 'الوزن', 0, 300),
            F::multi('info_sources', 'مصادر المعلومات', ['patient' => 'المريض', 'family' => 'الأسرة / الأقارب', 'previous_records' => 'ملفات طبية سابقة', 'unavailable' => 'غير متاحة']),
            F::choice('surgical_side', 'الجهة الجراحية', ['right' => 'يمين', 'left' => 'يسار']),
            F::table('home_medications', 'الأدوية بالمنزل', [F::text('drug', 'الدواء'), F::text('dose_frequency', 'الجرعة – التكرار')]),
            F::table('vitals', 'العلامات الحيوية', [F::date('date', 'التاريخ'), F::time('time', 'الساعة'), F::text('pulse', 'نبض'), F::text('bp', 'ضغط'), F::text('temp', 'حرارة'), F::text('resp', 'تنفس'), F::text('sugar', 'السكر'), F::text('notes', 'ملاحظات')]),
            F::choice('mobility', 'التقييم الحركي', ['walking' => 'سائر', 'wheelchair' => 'كرسي متحرك', 'stretcher' => 'نقالة']),
            F::choice('cultural_reservations', 'هل المريض لديه تحفظات أو ملاحظات فيما يخص التقاليد والعادات', self::YES_NO),
            F::choice('child_growth_deficit', 'للأطفال: هل عانى الطفل من نقص نمو', self::YES_NO),
            F::choice('child_vaccinated', 'هل تم تطعيم الطفل', self::YES_NO),
            F::choice('child_congenital', 'هل يعاني الطفل من أي عيوب خلقية', self::YES_NO),
            F::choice('diabetic_diet', 'لمرضى السكر: هل أنت منتظم على الطعام السكري', self::YES_NO + ['na' => 'NA']),
            F::choice('hypertension_diet', 'لمرضى الضغط: هل أنت منتظم على الطعام قليل الملح', self::YES_NO + ['na' => 'NA']),
            F::choice('renal_diet', 'لمرضى الكلى: هل أنت منتظم على الطعام الخاص بك', self::YES_NO + ['na' => 'NA']),
            F::choice('psychological', 'التقييم النفسي', ['none' => 'لا يوجد مشاكل', 'anxious' => 'قلق', 'uncooperative' => 'غير متعاون', 'agitated' => 'في حالة هياج']),
            F::choice('abuse_signs', 'وجود أعراض وعلامات لسوء المعاملة أو الإهمال', self::YES_NO),
            F::choice('living', 'البيئة المحيطة', ['alone' => 'يعيش بمفرده', 'family' => 'مع الأسرة', 'homeless' => 'بدون مسكن', 'other' => 'أخرى']),
            F::multi('special_needs', 'احتياجات خاصة', ['hearing' => 'سمعية', 'visual' => 'بصرية', 'motor' => 'حركية', 'language' => 'لغة-تخاطب']),
            F::choice('allergy', 'الحساسية', self::YES_NO),
            F::multi('allergy_types', 'في حالة نعم', ['drug' => 'دوائية', 'food' => 'غذائية', 'other' => 'أخرى']),
            F::text('allergy_details', 'في حالة وجود حساسية اذكرها'),
            F::choice('needs_walking_aid', 'يحتاج إلى أجهزة مساعدة للمشي', self::YES_NO),
            F::choice('needs_home_equipment', 'يحتاج إلى أجهزة طبية بالمنزل', self::YES_NO),
            F::choice('needs_ambulance', 'يحتاج إلى الخروج بسيارة إسعاف', self::YES_NO),
            F::time('physician_notified_at', 'في حال وجود أي مخاطر: تم إبلاغ الطبيب الساعة'),
            F::text('physician_notified_name', 'اسم الطبيب'),
            F::table('lines', 'جدول متابعة التركيبات', [
                F::choice('type', 'النوع', ['iv_cannula' => 'كانيولا وريدية', 'cvp' => 'CVP', 'urinary_catheter' => 'قسطرة بولية', 'ett' => 'أنبوبة حنجرية', 'chest_tube' => 'أنبوبة صدرية', 'ryle' => 'أنبوبة رايل', 'arterial' => 'كانيولا شرياني', 'other' => 'أخرى']),
                F::text('site', 'مكان التركيب'), F::date('inserted_on', 'تاريخ التركيب'), F::time('inserted_at', 'ساعة التركيب'),
                F::text('inserted_by', 'توقيع القائم'), F::date('removed_on', 'تاريخ النزع'), F::text('removed_by', 'توقيع القائم بالنزع'),
            ]),
        ];
    }

    /** NIC-MR-FM-05 — Modified Morse scale (one column: admission or reassessment). */
    public static function morse(): array
    {
        return [
            F::time('time', 'الوقت'),
            F::choice('previous_fall', 'هل حدث السقوط من قبل؟', ['0' => 'لا (0)', '25' => 'نعم (25)'], true),
            F::choice('ambulatory_aid', 'وسائل معينة للحركة', ['0' => 'لا يوجد / طريح الفراش / يتحرك فقط بمرافق (0)', '15' => 'عكاز / مشاية (15)', '30' => 'كرسي متحرك (30)'], true),
            F::choice('iv_access', 'يوجد وصلات وريدية (كانيولا)', ['0' => 'لا (0)', '20' => 'نعم (20)'], true),
            F::choice('secondary_diagnosis', 'أكثر من تشخيص', ['0' => 'لا (0)', '15' => 'نعم (15)'], true),
            F::choice('mental_status', 'القدرة العقلية', ['0' => 'مدرك وواعٍ لما يحيط به (0)', '15' => 'يقيم ما حوله بدرجات غير صحيحة وخاطئة (15)'], true),
        ];
    }

    /** NIC-MR-FM-05 — post-fall immediate actions. */
    public static function postFall(): array
    {
        return [
            F::checklist('actions', 'الإجراءات الفورية', [
                'physician_called' => 'تم الاتصال بالطبيب',
                'family_called' => 'تم الاتصال بأحد أفراد الأسرة',
                'supervisor_called' => 'تم الاتصال بالمسؤول',
                'first_aid' => 'تم إسعاف المريض والاطمئنان على استقراره',
                'neuro_assessment' => 'تم الانتهاء من التقييم العصبي',
                'reported' => 'تم الانتهاء من الإبلاغ والتوثيق',
            ]),
            F::text('bp', 'ضغط الدم'), F::text('resp', 'معدل التنفس'), F::text('pulse', 'النبض'), F::text('spo2', 'نسبة الأكسجين بالدم'),
        ];
    }

    /** NIC-MR-FM-05 — pain assessment / reassessment. Scale descriptions are on NIC-INDEX.03. */
    public static function painAssessment(): array
    {
        return [
            F::textarea('predisposing_factors', '(4) Predisposing Factors العوامل المسببة'),
            F::choice('onset', '(5) Onset البداية', ['acute' => 'Acute حاد', 'gradual' => 'Gradual متدرج']),
            F::text('frequency', '(6) Frequency التكرار'),
            F::text('duration', '(7) Duration فترة استمرار الألم'),
            F::text('better', '(8-A) What makes your pain better? ما الذي يجعل الألم أحسن'),
            F::text('worse', '(8-B) What makes your pain worse? ما الذي يجعل الألم أسوأ'),
            F::table('readings', 'التقييمات', [
                F::date('date', 'Date التاريخ'), F::time('time', 'Time الساعة'), F::text('location', 'Pain Location مكان الألم'),
                F::choice('scale', 'المقياس', ['nrs' => 'Numerical', 'faces' => 'Wong-Baker', 'flacc' => 'FLACC']),
                F::number('rating', 'Pain Rating مقياس الألم', 0, 10), F::text('intervention', 'Intervention التدخل العلاجي'), F::text('comment', 'Comment تعليق'),
            ]),
        ];
    }

    /** NIC-MR-FM-06 — nursing notes, critical results, verbal orders, alarms. */
    public static function nursingNotes(): array
    {
        $critical = [F::time('time', 'الساعة'), F::text('reporter', 'المبلغ'), F::text('reporter_dept', 'القسم'), F::text('result', 'النتيجة'), F::text('receiver', 'المستلم'), F::text('receiver_dept', 'القسم'), F::boolean('confirmed', 'هل تم التأكيد على النتيجة'), F::text('action', 'الإجراء المتخذ'), F::time('action_time', 'الساعة')];

        return [
            F::table('notes', 'ملاحظات التمريض', [F::date('date', 'التاريخ'), F::time('time', 'الوقت'), F::textarea('note', 'ملاحظات التمريض')]),
            F::table('critical_received', 'استلام نتيجة حرجة', $critical),
            F::table('critical_reported', 'إبلاغ بنتيجة حرجة', $critical),
            F::choice('verbal_order_mode', 'استلام أوامر شفهية', ['verbal' => 'شفهية', 'phone' => 'تليفونية']),
            F::table('verbal_orders', 'الأوامر الشفهية', [F::time('time', 'الساعة'), F::text('ordered_by', 'المبلغ'), F::textarea('order', 'الأمر'), F::text('received_by', 'المستلم'), F::boolean('read_back', 'read back')]),
            F::table('critical_alarms', 'إنذارات حرجة', [F::time('time', 'الساعة'), F::text('alarm_type', 'نوع الإنذار'), F::text('device', 'اسم الجهاز'), F::text('cause', 'سبب الإنذار'), F::boolean('anesthesiologist_notified', 'تم إبلاغ طبيب التخدير'), F::text('action', 'الإجراء المتخذ')]),
        ];
    }

    /** NIC-MR-FM-07 — inpatient physician assessment sheet. */
    public static function physicianAssessment(): array
    {
        return [
            F::reference('exam_history', 'التاريخ المرضي (من الفحص الطبي)'),
            F::textarea('complaints', 'Complaints'),
            F::multi('medical_history', 'Medical History', ['dm' => 'DM', 'htn' => 'HTN', 'liver' => 'Liver Diseases', 'renal' => 'Renal Diseases', 'autoimmune' => 'Autoimmune Disease']),
            F::text('medical_history_other', 'Others'),
            F::textarea('medication', 'Medication'),
            F::text('ophthalmic_history_rt', 'Ophthalmic History R.T'),
            F::text('ophthalmic_history_lt', 'Ophthalmic History L.T'),
            F::choice('candidate_for_surgery', 'Candidate for Surgery', ['yes' => 'Yes', 'no' => 'NO'], true),
            F::textarea('candidate_notes', 'ملاحظات'),
            F::table('orders', 'أوامر الطبيب', [F::date('date', 'التاريخ'), F::time('time', 'الوقت'), F::textarea('order', 'أوامر الطبيب')]),
            F::table('one_time_medication', 'One Time Medication', [F::text('medication', 'Medication'), F::text('dose', 'Dose'), F::text('frequency', 'Frequency'), F::text('route', 'Route'), F::choice('status', 'Continue-Discontinue', ['continue' => 'Continue', 'discontinue' => 'Discontinue'])]),
        ];
    }

    /** NIC-MR-FM-08 — one drug order. */
    public static function drugPrescription(): array
    {
        return [
            F::text('drug_name', 'Drug Name', true),
            F::text('dose', 'Dose', true),
            F::text('route', 'Route', true),
            F::text('duration', 'Duration'),
            F::text('frequency', 'Frequency', true),
            F::text('max_dose_prn', 'Max Dose if PRN'),
            F::text('iv_diluent', 'I.V Diluent'),
            F::text('iv_infusion_rate', 'I.V Infusion Rate'),
        ];
    }

    /** NIC-MR-FM-08 — administrations; given-by and checked-by are recorded per row by the server. */
    public static function drugAdministration(): array
    {
        return [
            F::table('doses', 'Given by / Checked by', [F::date('date', 'Date'), F::time('time', 'Time'), F::text('given_by', 'Given by'), F::text('checked_by', 'Checked by')]),
        ];
    }

    /** NIC-MR-FM-09 — physician part (all items mandatory) + ophthalmic plan of care. */
    public static function educationPhysician(): array
    {
        return [
            F::checklist('explanations', 'شرح من قبل الطبيب (كافة البنود إجبارية)', [
                'diagnosis' => 'شرح التشخيص الطبي',
                'treatment' => 'شرح طريقة العلاج والآثار الجانبية',
                'procedures' => 'شرح الإجراءات أو الفحوصات المطلوبة قبل إجرائها',
                'diet' => 'شرح ضرورة التقيد بالبرنامج الغذائي المقترح (إن وجد)',
                'discharge' => 'تعليمات الخروج والمتابعة',
                'understood' => 'هل تم استيعاب تعليمات الخروج والمتابعة',
            ]),
            F::checklist('ophthalmic_plan', 'Ophthalmic Plan of care', [
                'preop_assessment' => 'Preoperative assessment by ophthalmologist',
                'side_marking' => 'Side and site marking',
                'consent' => 'Consent documentation',
                'discharge_instructions' => 'Discharge instructions',
            ]),
            F::textarea('plan', 'Plan'),
        ];
    }

    /** NIC-MR-FM-09 — nursing part: learning needs, explanations and nurses plan of care. */
    public static function educationNursing(): array
    {
        return [
            F::choice('education_level', 'التعليم', ['high' => 'مؤهل عالي', 'medium' => 'مؤهل متوسط', 'literate' => 'يقرأ ويكتب', 'none' => 'لا يوجد']),
            F::choice('willingness', 'الحالة النفسية والقابلية للتعلم', ['willing' => 'يريد ويستجيب', 'unwilling' => 'لا يريد ولا يستجيب']),
            F::multi('barriers', 'عوائق التثقيف', ['organic' => 'عضوية (السمع - الكلام)', 'language' => 'اللغة', 'cognitive' => 'معرفية (مستوى الذكاء والاستيعاب)']),
            F::multi('recipient', 'بناءً على المعلومات السابقة سيتم تقديم التثقيف لـ', ['patient' => 'المريض', 'family' => 'الأسرة']),
            F::multi('method', 'طريقة التثقيف', ['verbal' => 'شفاهة', 'written' => 'مكتوبة', 'audiovisual' => 'مسموعة/مرئية', 'other' => 'أخرى']),
            F::checklist('explanations', 'شرح من قبل التمريض', [
                'diet_explained' => 'هل تم شرح النظام الغذائي (إن وجد)',
                'risk_reduction' => 'تقليل المخاطر مثل التدخين وأهمية الرياضة والنظام الغذائي',
            ]),
            F::checklist('plan_of_care', 'Nurses Plan of Care', [
                'initial_assessment' => 'Initial nursing Assessment — تم التقييم التمريضي المبدئي في أول ربع ساعة من دخول المريض',
                'pain_assessment' => 'Pain Assessment — تم تقييم الألم بعد 15 دقيقة من دخول المريض',
                'pain_intervention' => 'Intervention of Pain Management — تدخلات لعلاج الألم عند وجود ألم',
                'fall_assessment' => 'Fall Risk Assessment — تم تقييم السقوط بعد 15 دقيقة من دخول المريض',
                'fall_intervention' => 'Fall risk intervention in case of High-Risk Patient',
                'preop_checklist' => 'Preoperative Checklist — إعداد المريض للعمليات',
                'vital_signs' => 'Vital Signs — تم أخذ العلامات الحيوية',
                'fasting' => 'Patient Fasting — صيام المريض',
                'investigations' => 'Investigations Done — إتمام الفحوصات والتحاليل',
                'isbar' => '(Nursing Notes) and ISBAR — ملاحظات التمريض والتسليم والتسلم',
            ]),
        ];
    }

    /** NIC-MR-FM-10 — items 1–9 (ward nurse). */
    public static function preopWard(): array
    {
        return [
            F::reference('operation_eye', 'العين'),
            F::checklist('items', 'ضع علامة (√) لما تم عمله', [
                'identity_band' => '1. التأكد من شخصية المريض وإسورة التعريف',
                'site_skin_prep' => '2. تحضير منطقة الجراحة والجلد',
                'bath' => '3. حمام المريض ونظافته',
                'or_clothes' => '4. ارتداء المريض ملابس العمليات',
                'jewelry_dentures' => '5. إزالة المجوهرات وأطقم الأسنان وخلافه',
                'belongings' => '6. الاحتفاظ بمتعلقات المريض الشخصية بالقسم',
                'voided' => '7. تبول المريض قبل إجراء العملية',
                'fasting' => '8. صوم المريض قبل إجراء الجراحة',
            ]),
            F::number('fasting_hours', 'لمدة (ساعة)', 0, 48),
            F::text('last_meal', '9. إذا لم يكن صائماً متى تناول آخر وجبة ونوعها'),
        ];
    }

    /** NIC-MR-FM-10 — items 10–18 (OR nurse). */
    public static function preopOr(): array
    {
        return [
            F::checklist('investigations', '10. إتمام الفحوصات', ['labs' => 'الفحوصات', 'radiology' => 'الأشعة', 'medical_notes' => 'الملاحظات الطبية', 'ecg' => 'رسم القلب']),
            F::checklist('items', 'ضع علامة (√) لما تم عمله', [
                'anesthesia_consent' => '11. التأكد من إمضاء إقرار الموافقة على التخدير',
                'surgical_consent' => '12. التأكد من إمضاء إقرار الموافقة على الجراحة',
                'file_complete' => '13. إتمام استكمال ملف المريض وإرساله مع التمريض',
                'vitals_taken' => '14. تم أخذ قراءة للعلامات الحيوية بالقسم',
                'premedication' => '15. إعطاء الأدوية قبل العملية طبقاً لتعليمات الطبيب',
                'fitness' => '16. تم عمل لياقة للمريض',
                'site_marked' => '17. تم وضع علامة لتحديد مكان الجراحة',
            ]),
            F::text('bp', 'ضغط'), F::text('pulse', 'نبض'), F::text('temp', 'حرارة'), F::text('resp', 'معدل تنفس'),
            F::textarea('notes', '18. ملاحظات – الأجهزة المزروعة – الأجهزة الجراحية المستخدمة'),
        ];
    }

    /** NIC-MR-FM-11 checklist (ward → OR). */
    public const HANDOVER_TO_OR = [
        'anesthesia_sheet' => '1. نموذج شيت التخدير (قبل)',
        'preop_checklist' => '2. القائمة التحقق قبل الجراحة',
        'operation_consent' => '3. إقرار العملية',
        'anesthesia_consent' => '4. إقرار التخدير',
        'site_marking' => '5. علامة موقع الجراحة',
    ];

    /** NIC-MR-FM-12 checklist (OR → ward). */
    public const HANDOVER_TO_WARD = [
        'anesthesia_sheet' => '1. نموذج شيت التخدير (قبل وأثناء وبعد)',
        'intraop_nursing' => '2. ملاحظة ممرضة أثناء إجراء جراحي',
        'safety_checklist' => '3. القائمة التفقدية للجراحة الآمنة',
        'instrument_count' => '4. نموذج عد الآلات والشاش',
        'operative_report' => '5. نموذج تقرير إجراء جراحي',
        'labs' => '6. التحاليل والفحوصات للمريض',
        'pathology_request' => '7. نموذج طلب فحص باثولوجي (إن وجد)',
        'rest_of_file' => '8. باقي الملف الطبي',
    ];

    /**
     * NIC-MR-FM-11 / FM-12 — ISBAR handover by the handing-over party.
     *
     * @param  array<string, string>  $checklist
     */
    public static function handover(array $checklist): array
    {
        return [
            F::choice('identified', 'Identification — المريض معرف وتمت مراجعة تعريف المريض وإسورة التعريف والإجراء وموقع الجراحة', self::YES_NO, true),
            F::choice('situation', 'Situation', ['conscious' => 'واعٍ', 'unconscious' => 'غير واعٍ']),
            F::textarea('background', 'Background — التاريخ المرضي (الأمراض المزمنة/المعدية/الحساسية)'),
            F::choice('skin', 'Assessment — حالة الجلد', ['intact' => 'سليم', 'burn_ulcer' => 'حروق أو قرح']),
            F::text('skin_site', 'مكانها بالجسم'),
            F::multi('lines', 'الوصلات والتركيبات', ['cvc' => 'قسطرة وريدية مركزية', 'ngt' => 'أنبوبة معدية', 'drain_1' => 'درنقة جرح (1)', 'arterial' => 'كانيولا شريانية', 'urinary' => 'قسطرة بولية', 'drain_2' => 'درنقة جرح (2)', 'mahurkar' => 'ماهوكر', 'chest_tube' => 'أنبوبة صدرية', 'other' => 'أخرى']),
            F::multi('recommendation_items', 'Recommendation', ['labs' => 'المحاليل', 'blood' => 'دم ومشتقاته']),
            F::text('recommendation_type', 'النوع'),
            F::text('recommendation_other', 'أخرى'),
            F::checklist('documents', 'ضع علامة (√) لما تم عمله', $checklist),
            F::choice('transport_level', 'النقل — المستوى', ['A' => 'A — كرسي بعجل / سائراً — الناقل', 'B' => 'B — سرير/ترولي — الناقل، التمريض — متابعة العلامات الحيوية', 'C' => 'C — سرير/ترولي — الناقل، التمريض، الطبيب — مونيتور وجهاز تنفس متنقل']),
        ];
    }

    /** NIC-MR-FM-11 / FM-12 — receiving party. */
    public static function handoverReceipt(): array
    {
        return [
            F::choice('received_as_described', 'تم استلام المريض كما هو موضح بالتسليم', self::YES_NO, true),
            F::textarea('notes', 'ملاحظات'),
        ];
    }

    /** NIC-MR-FM-13 — pre-anesthesia / sedation assessment. */
    public static function preAnesthesia(): array
    {
        $yn = ['no' => 'No', 'yes' => 'Yes'];

        return [
            F::reference('procedure', 'Procedure'), F::reference('surgeon', 'Surgeon'), F::reference('patient_age', 'Age'),
            F::number('weight_kg', 'Wt (kg)', 0, 300), F::number('height_cm', 'Ht (cm)', 0, 250),
            F::choice('consent', 'Consent', $yn),
            F::choice('asa', 'ASA', ['1' => '1', '2' => '2', '3' => '3', '4' => '4', '5' => '5', 'E' => 'E'], true),
            F::choice('smoker', 'Smoker', $yn), F::choice('cardiac', 'Cardiac', $yn), F::choice('htn', 'HTN', $yn), F::choice('respiratory', 'Respiratory', $yn),
            F::choice('diabetic', 'Diabetic', $yn), F::choice('hepatic', 'Hepatic', $yn), F::choice('renal', 'Renal', $yn), F::choice('surg_anesthetic', 'Surg/Anesthetic', $yn),
            F::textarea('medications', 'Medications'),
            F::text('chest', 'Chest'), F::text('heart', 'Heart'), F::text('bp', 'BP'), F::text('hr', 'HR'), F::text('temp', 'Temp'),
            F::text('ecg', 'ECG'), F::text('echo', 'ECHO'), F::text('cxr', 'CXR'),
            F::text('drug_allergy', 'Drug allergy (Not known if empty)'),
            F::choice('mallampati', 'Mallampati class', ['I' => 'I', 'II' => 'II', 'III' => 'III', 'IV' => 'IV']),
            F::multi('limited', 'Limited', ['neck_extension' => 'Neck extension', 'mouth_opening' => 'Mouth opening', 'thyromental' => 'Thyromental distance']),
            F::choice('teeth', 'Teeth', ['normal' => 'Normal', 'prominent' => 'Prominent']),
            F::multi('dentures', 'Full dentures', ['upper' => 'Upper', 'lower' => 'Lower', 'movable' => 'Movable', 'non_movable' => 'Non-movable']),
            F::text('dental_chart', 'Missing (M) / Broken (X) / Capped (C) / Loose (L)'),
            F::table('labs', 'Labs', [F::choice('test', 'Test', array_combine($labs = ['HB', 'CR', 'FBS', 'Plat.', 'Urea', 'RBS', 'PT', 'AST', 'Hba1c', 'PTT', 'ALT', 'INR', 'Alb', 'TLC', 'NA', 'K', 'Others'], $labs)), F::text('value', 'Value')]),
            F::textarea('patient_requests', 'Patient requests'),
            F::choice('npo', 'Keep NPO from', ['midnight' => '12 mid-night', 'time' => '... O\'clock']),
            F::time('npo_time', 'NPO from (O\'clock)'),
            F::choice('medication_plan', 'Medication', ['continue' => 'Continue', 'hold' => 'Hold ...', 'give' => 'Give ...']),
            F::text('medication_plan_details', 'Medication details'),
            F::textarea('further_investigations', 'Further investigations'),
            F::text('cross_match', 'X-match ( ) Whole blood ( ) PRBCs ( ) Ffp'),
            F::multi('prophylaxis', 'Prophylaxis', ['ice' => 'ICE', 'steroid' => 'Steroid', 'dvt' => 'DVT']),
            F::textarea('comment', 'Comment'),
            F::choice('anesthesia_type', 'Type of Anesthesia', ['general' => 'GA', 'local' => 'Local', 'sedation' => 'Sedation', 'topical' => 'Topical'], true),
            F::text('postop_pain_management', 'Postoperative Pain Management'),
            F::text('anticipated_outcome', 'Anticipated post Anesthesia Outcome'),
            F::text('monitoring_frequency', 'Frequency of Monitoring'),
            F::text('anesthesia_agent', 'Anesthesia agent'),
        ];
    }

    /** NIC-MR-FM-14 — anesthesia / sedation record. */
    public static function anesthesiaRecord(): array
    {
        return [
            F::reference('procedure', 'The Procedure'),
            F::boolean('pre_assessment_done', 'Pre-Sedation/Anesthesia Assessment: Done'),
            F::choice('anesthesia_type', 'Type of Anesthesia', ['general' => 'GA', 'local' => 'Local', 'topical' => 'Topical', 'sedation' => 'Sedation'], true),
            F::choice('equipment_checked', 'Anesthetic equipment checked', ['yes' => 'Yes', 'na' => 'Not Applicable']),
            F::text('bp', 'B.P'), F::text('hr', 'H.R'), F::text('rr', 'R.R'), F::text('sao2', 'SaO2'),
            F::multi('pre_induction', 'Pre-Induction Assessment', ['no_change' => 'No change in patient\'s condition', 'still_fit' => 'Patient is still fit for the planned anesthesia & procedure']),
            F::choice('clearance', 'Clearance to proceed with anesthesia', ['yes' => 'Clearance to proceed', 'no' => 'NO (for further assessment)']),
            F::textarea('pre_medication', 'Pre-Medication'),
            F::multi('induction', 'For G.A — Induction', ['iv' => 'Intravenous', 'pre_oxygenation' => 'Pre-Oxygenation', 'rapid_sequence' => 'Rapid Sequence', 'cricoid' => 'Cricoid Pressure', 'inhalation' => 'Inhalation', 'im' => 'Intramuscular']),
            F::multi('airway', 'Airway Management', ['face_mask' => 'Face Mask', 'nasal_cannula' => 'Nasal Cannula', 'lma' => 'LMA', 'ett' => 'ETT', 'oral_airway' => 'Oral Airway']),
            F::choice('ventilation', 'Ventilation', ['spontaneous' => 'SPONTANEOUS RESP.', 'controlled' => 'Controlled']),
            F::boolean('reversal', 'Reversal'),
            F::multi('non_operative_eye', 'Non-operative Eye', ['lubricant' => 'Lubricant', 'taped' => 'Taped Closed']),
            F::textarea('notes', 'Notes'),
            F::time('start_time', 'Anesthesia/Sedation Start Time'),
            F::table('timeline', 'Intra-operative record', [F::time('time', 'Time'), F::text('medication', 'Medication'), F::text('route', 'Route'), F::text('bp', 'BP'), F::text('hr', 'HR'), F::text('rr', 'RR'), F::text('sao2', 'SaO2'), F::text('fluids', 'Fluids')]),
            F::boolean('ready_for_discharge', 'Patient is ready for discharge from OR'),
            F::multi('discharge_state', 'Condition', ['awake' => 'Awake', 'arousable' => 'Arousable', 'unarousable' => 'Unarousable', 'stable' => 'Stable', 'unstable' => 'Unstable', 'poor' => 'Poor', 'good' => 'Good', 'fair' => 'Fair', 'critical' => 'Critical']),
            F::choice('post_pain_management', 'Post-Procedural Pain Management', ['not_indicated' => 'Not Indicated', 'nsaids' => 'NSADs', 'narcotics' => 'Narcotics']),
            F::table('pain_agents', 'Agent/Conc.', [F::text('agent', 'Agent/Conc.'), F::text('dose', 'Dose'), F::text('frequency', 'Frequency'), F::text('notes', 'Notes')]),
            F::time('end_time', 'End Time'),
        ];
    }

    /** Modified Aldrete score items (0–2 each). */
    private static function aldrete(string $suffix): array
    {
        return [
            F::choice("motor_{$suffix}", 'Motor', ['2' => 'Moves all extremities (2)', '1' => 'Moves 2 extremities (1)', '0' => 'Unable to move extremities / Apneic (0)'], true),
            F::choice("abp_{$suffix}", 'ABP', ['2' => '± 20 mmHg of pre-anesthesia (2)', '1' => '20 - 50 mmHg of pre-anesthesia (1)', '0' => '50 mmHg of pre-anesthesia (0)'], true),
            F::choice("consciousness_{$suffix}", 'Consciousness', ['2' => 'Fully awake (2)', '1' => 'Arousable on calling (1)', '0' => 'Not responding (0)'], true),
            F::choice("spo2_{$suffix}", 'SpO₂', ['2' => '> 92% on room air (2)', '1' => '> 90% on O₂ supplement (1)', '0' => '< 92% on O₂ supplement (0)'], true),
            F::choice("respiratory_{$suffix}", 'Respiratory', ['2' => 'Breathing deeply & cough freely (2)', '0' => 'Apnea (0)'], true),
        ];
    }

    /** NIC-MR-FM-15 — PACU nursing part (arrival). */
    public static function pacuNursing(): array
    {
        return [
            F::reference('anesthesia_type', 'Type of Anesthesia'),
            F::time('time_in', 'Time In'),
            F::table('vitals', 'Vitals Signs', [F::choice('minute', 'min', ['0' => '0', '15' => '15', '30' => '30', '45' => '45', '60' => '60', 'other' => '—']), F::text('bp', 'BP'), F::text('spo2', 'SpO₂'), F::text('hr', 'HR'), F::text('temp', 'Temp'), F::text('rr', 'RR')]),
            F::number('pain_score', 'Pain score', 0, 10),
            F::table('medications', 'Medication / fluids', [F::text('indication', 'Indication'), F::text('drug', 'Drug'), F::time('time', 'Time'), F::text('dose', 'Dose'), F::text('route', 'Route')]),
            F::text('urinary_output', 'Urinary output'),
            F::text('drain_count', 'Drain: No. of drains'), F::text('drain_colour', 'Colour'), F::text('drain_volume', 'Volume'), F::text('drain_patency', 'Patency'), F::text('drain_positioning', 'Positioning'),
            F::choice('o2_therapy', 'O₂ therapy', ['nc' => 'N/C', 'face_mask' => 'Face mask']),
            F::number('o2_l_min', 'L/min', 0, 15),
            ...self::aldrete('arrival'),
            F::textarea('recovery_concerns', 'Recovery concerns & instructions (Post anesthesia care plan)'),
        ];
    }

    /** NIC-MR-FM-15 — discharge from PACU. */
    public static function pacuDischarge(): array
    {
        return [
            ...self::aldrete('discharge'),
            F::choice('ready_for_discharge', 'Patient is ready for discharge from PACU', ['yes' => 'Yes', 'no' => 'NO'], true),
            F::text('destination', 'Destination'),
            F::time('time_out', 'Time out'),
        ];
    }

    /** NIC-MR-FM-16 — Sign in. */
    public static function signIn(): array
    {
        return [
            F::checklist('confirmed', 'أكد على المريض لما يلي', ['identity' => 'هويته', 'site' => 'موضع الجراحة', 'procedure' => 'اسم العملية', 'consent' => 'موافقة المريض']),
            F::choice('site_side', 'موضع الجراحة', self::EYE),
            F::choice('allergy', 'هل تعاني من حساسية؟', self::YES_NO),
            F::text('allergy_details', 'اذكر'),
            F::choice('surgeon_assessed', 'تم تقييم المريض بواسطة الجراح', self::YES_NO),
            F::choice('pre_anesthesia_complete', 'نموذج ما قبل التخدير كامل', self::YES_NO),
            F::choice('site_marked', 'تم تحديد موضع الجراحة بعلامة مميزة', ['yes' => 'نعم', 'no' => 'لا', 'na' => 'لا ينطبق']),
            F::choice('equipment_available', 'توافر جميع التجهيزات والمعدات الخاصة بالجراحة', ['yes' => 'ينطبق', 'na' => 'لا ينطبق']),
            F::boolean('implant_available', 'التأكد من توافر نسيج الزرع'),
            F::boolean('anesthesia_safety_check', 'اكتمال فحص سلامة التخدير'),
            F::boolean('pulse_oximeter', 'توصيل جهاز قياس النبض'),
            F::time('time', 'التوقيت'),
        ];
    }

    /** NIC-MR-FM-16 — Time out. */
    public static function timeOut(): array
    {
        return [
            F::boolean('assessed_before_start', 'يتم تقييم المريض بواسطة الجراح والتخدير قبل بدء العملية مباشرة'),
            F::checklist('team_confirms', 'يتأكد فريق العمل من الآتي', ['patient_name' => 'اسم المريض', 'procedure' => 'الإجراء الجراحي', 'site' => 'موضع الإجراء', 'surgeon' => 'اسم الجراح']),
            F::choice('antibiotic_before', 'تم إعطاء المريض المضادات الحيوية قبل العملية', self::YES_NO),
            F::choice('antibiotic_during', 'أثناء العملية', self::YES_NO),
            F::time('time', 'التوقيت'),
        ];
    }

    /** NIC-MR-FM-16 — Sign out. */
    public static function signOut(): array
    {
        return [
            F::checklist('before_leaving', 'قبل مغادرة المريض لغرفة الجراحة تقوم الممرضة بالتأكد من الآتي', [
                'op_report_written' => 'كتابة الجراح لتقرير العملية',
                'anesthesia_form_complete' => 'نموذج التخدير والإفاقة كامل',
                'discharge_order_signed' => 'توقيع أمر الخروج والنقل من طبيب التخدير',
                'transfer_orders' => 'أوامر وتعليمات النقل الكاملة',
            ]),
            F::time('time', 'التوقيت'),
        ];
    }

    /** NIC-MR-FM-17 — instrument count before / during / after. */
    public static function instrumentCount(): array
    {
        $state = ['absent' => 'غير موجود', 'present' => 'موجود ويعمل', 'na' => 'NA'];

        return [
            F::time('before_time', 'قبل العملية — الساعة'),
            F::time('during_time', 'أثناء العملية — الساعة'),
            F::time('after_time', 'بعد العملية — الساعة'),
            F::table('instruments', 'الآلات الجراحية', [
                F::text('name', 'اسم الآلات الجراحية'), F::number('count', 'العدد', 0, 500),
                F::choice('before', 'قبل العملية', $state), F::choice('during', 'أثناء العملية', $state), F::choice('after', 'بعد العملية', $state),
            ]),
            F::text('scrub_nurse', 'Scrub Nurse — الممرض المعقم'),
            F::text('technician', 'Technician — الممرض المناول'),
        ];
    }

    /** NIC-MR-FM-18 — fields the Surgery record does not hold. */
    public static function operativeReport(): array
    {
        return [
            F::reference('procedure', 'Operation'),
            F::reference('anaesthesia', 'Type of Anesthesia'),
            F::reference('eye', 'Eye'),
            F::choice('operation_category', 'Operation Category', ['elective' => 'Elective', 'emergency' => 'Emergency'], true),
            F::textarea('pre_op_diagnosis', 'Pre-Operative Diagnosis', true),
            F::textarea('op_report', 'Operative Findings and Procedures & Closure', true),
            F::choice('has_complications', 'Complications', ['no' => 'No', 'yes' => 'Yes'], true),
            F::textarea('complications', 'Complications details'),
            F::textarea('post_op_diagnosis', 'Post-Operative Diagnosis', true),
            F::choice('has_implant', 'Implantable Devices', ['no' => 'No', 'yes' => 'Yes'], true),
            F::text('implant_site', 'Implant Site'), F::text('implant_device', 'Device Name'), F::text('implant_manufacturer', 'Manufacturer'),
            F::text('implant_type', 'Type'), F::text('implant_size', 'Size'),
        ];
    }

    /** NIC-MR-FM-19 — post-operative care plan. */
    public static function postOpPlan(): array
    {
        return [
            F::choice('transfer_to', 'Transfer to المحطة التالية', ['ward' => 'Ward القسم الداخلي', 'icu' => 'ICU الرعاية']),
            F::choice('positioning', 'Positioning الوضع', ['supine' => 'Supine مستلقي على ظهره', 'lateral_lt' => 'Lateral LT', 'lateral_rt' => 'Lateral RT', 'semi_sitting' => 'Semi sitting شبه جالس', 'other' => 'Other أخرى']),
            F::text('positioning_other', 'Other (specify) حدد'),
            F::choice('mobility', 'Mobility الحركة', ['asap' => 'As soon as possible بأسرع وقت', 'bed_rest' => 'Strict bed rest الالتزام بالسرير']),
            F::choice('feeding', 'Feeding التغذية', ['npo' => 'NPO for/until بدون أكل حتى الساعة', 'oral' => 'Oral التغذية عن طريق الفم', 'not_required' => 'Not required غير مطلوب', 'feeding' => 'Feeding طعام']),
            F::text('feeding_details', 'specify حدد'),
            F::textarea('monitoring', 'Monitoring متابعة'),
            F::choice('wound', 'Wound الجرح', ['covered' => 'Covered مغطى', 'exposed' => 'Exposed مكشوف']),
            F::text('wound_care_frequency', 'Frequency of care every يتم العناية بالجرح كل'),
            F::multi('connections', 'Other connections وصلات أخرى', ['sheath' => 'Sheath', 'other' => 'Other connections تركيبات أخرى']),
            F::choice('reoperation', 'Reoperation إعادة عملية', self::YES_NO),
            F::date('reoperation_date', 'Date التاريخ'),
            F::text('reoperation_cause', 'Cause السبب'),
            F::choice('consultation', 'Consultation استشارة', ['yes' => 'نعم', 'no' => 'لا', 'na' => 'غير مطبق']),
            F::choice('expected_complications', 'Expected post-operative complications مضاعفات متوقعة', self::YES_NO),
            F::choice('alarming_symptoms', 'Alarming symptoms to report urgently', self::YES_NO),
            F::boolean('medications_attached', 'Medications: Attach the Medication prescription تم إرفاق روشتة الأدوية الخاصة'),
            F::textarea('special_remarks', 'Special remarks ملاحظات معينة إن طلب (if required)'),
        ];
    }

    /** NIC-MR-FM-20 — discharge summary / medical report. */
    public static function dischargeSummary(): array
    {
        return [
            F::reference('admitted_at', 'Date of Admission تاريخ الدخول'),
            F::reference('procedure', 'Operational / Procedure done العمليات / الإجراءات المجراة'),
            F::reference('lab_results', 'Laboratory Investigations التحاليل'),
            F::textarea('provisional_diagnosis', 'Provisional Diagnosis التشخيص المبدئي', true),
            F::textarea('final_diagnosis', 'Final Diagnosis التشخيص النهائي', true),
            F::textarea('presentation', 'Presentation & Reason of Admission الشكوى الأولية وسبب دخول المريض'),
            F::textarea('laboratory', 'Laboratory Investigations التحاليل'),
            F::textarea('radiology', 'Radiological Investigation الأشعة'),
            F::textarea('consultation', 'Additional Consultation الاستشارات الطبية الإضافية'),
            F::textarea('case_progression', 'Case Progression تقدم الحالة'),
            F::textarea('procedures', 'Operational / Procedure done العمليات / الإجراءات المجراة'),
            F::textarea('auxiliary_services', 'Auxiliary Service e.g.: Blood Usage etc. الخدمات المساعدة'),
            F::textarea('complications', 'Complications (if any) المضاعفات (إن وجدت)'),
            F::table('medications', 'Patient\'s Medications علاجات المريض', [F::text('during_admission', 'During Hospital Admission — Drug Name (Dose x Frequency)'), F::text('upon_discharge', 'Upon Discharge — Drug Name (Dose x Frequency)')]),
            F::choice('condition', 'Patient Condition on Discharge حالة المريض عند الخروج', ['improved' => 'Improved', 'not_improved' => 'Not improved'], true),
            F::choice('transportation', 'Transportation Means وسيلة التنقل بعد الخروج', ['can_drive' => 'Can drive', 'cant_drive' => 'Can\'t drive', 'ambulance' => 'Ambulance']),
            F::text('diet', 'Diet الغذاء'),
            F::text('activity', 'Activity post discharge أنشطة ما بعد الخروج'),
            F::textarea('urgent_symptoms', 'Symptoms requiring urgent care أعراض تتطلب العودة للمستشفى بصورة عاجلة'),
            F::text('follow_up', 'Follow-up Appointment مواعيد المتابعة'),
            F::boolean('family_educated', 'Patient and his/her family were educated about the follow-up care instructions'),
            F::choice('discharged_to', 'Patient Discharged to تم خروج المريض إلى', ['home' => 'Home المنزل', 'another_hospital' => 'Another Hospital مستشفى أخرى'], true),
            F::textarea('arabic_summary', 'Arabic Summary'),
        ];
    }

    /** NIC-MR-FM-21 — intraoperative nursing notes. */
    public static function intraOpNotes(): array
    {
        return [
            F::reference('surgery_times', 'Surgery Start / End time (من سجل العملية)'),
            F::text('anesthesiologist', 'Anesthesiologist طبيب التخدير'),
            F::time('anesthesia_start', 'Anesthesia Start Time بدء التخدير'),
            F::time('anesthesia_end', 'End time ساعة الانتهاء'),
            F::text('allergy_test_site', 'Allergy Test — مكان الاختبار'),
            F::text('allergy_test_result', 'النتيجة'),
            F::text('allergy_test_by', 'الممرض القائم بالاختبار'),
            F::multi('iv_lines', 'IV lines', ['cvl' => 'CVL خط وريدي مركزي', 'arterial' => 'Arterial Line لاين شرياني', 'cannula' => 'IV-Cannula كانيولا', 'other' => 'أخرى']),
            F::multi('iv_site', 'IV site', ['right_arm' => 'Right Arm الذراع الأيمن', 'left_arm' => 'Left Arm الذراع الأيسر']),
            F::text('diathermy_device', 'Blood Product / Diathermy: رقم الجهاز'),
            F::multi('diathermy_site', 'موضع اللوح', ['right_thigh' => 'الفخذ اليمنى', 'left_thigh' => 'الفخذ اليسرى', 'right_leg' => 'Right Leg الساق اليمنى', 'left_leg' => 'Left Leg الساق اليسرى']),
            F::choice('catheter', 'Catheter تركيب القسطرة البولية', ['nursing_unit' => 'Nursing Unit بالوحدة أو بالقسم', 'or' => 'OR بالعمليات']),
            F::multi('specimen', 'Specimen أخذ عينة العملي', ['histology' => 'Histology تحليل نسيجي', 'frozen' => 'Frozen Section للتجميد', 'culture' => 'Culture مزرعة', 'cytology' => 'Cytology تحليل خلوي', 'others' => 'Others']),
            F::text('specimen_other', 'Others'),
            F::text('scrub_nurse', 'Scrub Nurse الممرضة المعقمة'),
            F::time('scrub_relieved', 'Time Relieved ساعة الانتهاء'),
            F::text('circulating_nurse', 'Circulating Nurse الممرضة المناولة'),
            F::time('circulating_relieved', 'Time Relieved ساعة الانتهاء'),
        ];
    }

    /** NIC-MR-FM-22 — OR readiness checklist. */
    public static function orReadiness(): array
    {
        $state = ['absent' => 'غير موجود', 'present' => 'موجود ويعمل', 'na' => 'NA'];
        $devices = ['microscope' => 'الميكروسكوب', 'retina_machine' => 'جهاز الشبكية', 'retina_lenses' => 'عدسات الشبكية', 'retina_set' => 'طقم آلات الشبكية', 'vitrectomy_probe' => 'بروب قاطع الجسم الزجاجي', 'light_probe' => 'بروب لايت', 'laser_probe' => 'بروب ليزر', 'air_line' => 'وصلة هواء', 'silicone_line' => 'وصلة حقن سليكون', 'silicone' => 'سليكون للحقن', 'monitor' => 'جهاز مونيتور', 'oxygen' => 'مصدر أكسجين', 'antibiotic' => 'قطرة + مرهم مضاد حيوي', 'glaucoma_set' => 'طقم آلات المياه الزرقاء', 'super_blade' => 'سوبر بليد 15', 'nylon_10' => 'خيط نايلون 10%', 'crescent' => 'كرسينت', 'chalazion_set' => 'طقم آلات الكيس الدهني', 'cataract_machine' => 'جهاز المياه البيضاء', 'handpiece_ia' => 'الهاندبيس+IA', 'lens_injector' => 'محقن مناسب للعدسة', 'methyl' => 'محلول العين (الميثيل)'];

        return [
            ...array_map(fn (string $key, string $label) => F::choice("device_{$key}", $label, $state), array_keys($devices), $devices),
            F::textarea('notes', 'ملاحظات'),
            F::text('scrub_nurse', 'Scrub Nurse المرضة المعقمة'),
            F::text('technician', 'Technician المرضة المناولة'),
        ];
    }

    /** NIC-MR-FM-23 — patient rights acknowledgement (patient signs on paper; scan attached). */
    public static function rightsAcknowledgement(): array
    {
        return [
            F::text('signer_name', 'اسم المقر بما فيه', true),
            F::text('signer_capacity', 'بصفتي'),
            F::text('relation', 'صلة القرابة'),
            F::boolean('paper_signed', 'تم توقيع المريض / الوكيل على النسخة الورقية (مرفقة)'),
        ];
    }

    /** NIC-MR-FM-24 / FM-25 — patient and witness (patient signs on paper; scan attached). */
    public static function patientConsent(): array
    {
        return [
            F::reference('procedure', 'العملية'),
            F::text('patient_name', 'المقر بما فيه — الاسم', true),
            F::text('patient_address', 'المقيم بالعنوان'),
            F::text('patient_id_no', 'رقم البطاقة', true),
            F::text('witness_name', 'شاهد — الاسم', true),
            F::text('witness_id_no', 'شاهد — رقم البطاقة'),
            F::boolean('paper_signed', 'تم توقيع المقر والشاهد على النسخة الورقية (مرفقة)'),
        ];
    }

    /** NIC-MR-FM-25 — anesthesia consent: patient (or relative) and optional witness; signed on paper, scan attached. */
    public static function anesthesiaConsent(): array
    {
        return [
            F::reference('procedure', 'لإجراء عملية'),
            F::text('patient_name', 'أقر أنا', true),
            F::text('patient_address', 'المقيم بالعنوان'),
            F::choice('anesthesia_type', 'بأنني قد وافقت على إعطاء المخدر', ['general' => 'عام', 'topical' => 'سطحي', 'local' => 'موضعي', 'sedation' => 'مهدئ عام'], true),
            F::text('patient_id_no', 'المقر بما فيه — رقم البطاقة', true),
            F::text('relation', 'صلة القرابة'),
            F::text('witness_name', 'الشاهد إن وجد'),
            F::text('witness_id_no', 'الشاهد — رقم البطاقة'),
            F::boolean('paper_signed', 'تم توقيع المقر (والشاهد إن وجد) على النسخة الورقية (مرفقة)'),
        ];
    }

    /** NIC-MR-FM-26 — surgical-site infection surveillance. */
    public static function ssiSurveillance(): array
    {
        $woundItems = [
            'purulence' => 'Clinical Infection Signs — Purulence',
            'acute_inflammation' => 'Clinical Infection Signs — Acute inflammation without purulence',
            'visceral_perforation' => 'Intraoperative Findings — Visceral perforation',
            'devitalized_tissue' => 'Intraoperative Findings — Devitalized tissue',
            'open_wound_4h' => 'Intraoperative Findings — Open wound > 4 hours',
            'penetrating_4h' => 'Intraoperative Findings — Penetrating injury > 4 hours',
            'aseptic_break' => 'Intraoperative Findings — Break in aseptic technique',
            'git_spillage' => 'Contamination Factors — GIT spillage',
            'necrotic_bowel' => 'Contamination Factors — Infected or necrotic bowel',
            'accidental_wound' => 'Contamination Factors — Open fresh accidental wound',
            'major_sterile_break' => 'Contamination Factors — Major break in sterile technique',
        ];

        return [
            F::reference('admitted_at', 'تاريخ الدخول'), F::reference('discharged_at', 'تاريخ الخروج'), F::reference('operation', 'اسم العملية / تاريخها / الجراح'),
            F::number('length_of_stay', 'عدد أيام الإقامة', 0, 365),
            F::choice('diabetes', 'حالة السكر', ['controlled' => 'منتظم', 'uncontrolled' => 'غير منتظم']),
            F::text('sugar_result', 'نتيجة السكر'),
            F::text('virology', 'تحليل الفيروسات'),
            F::text('education_level', 'المستوى التعليمي'),
            F::text('antibiotic_start', 'تاريخ بدأ المضاد الحيوي : المدة قبل العملية بالساعات'),
            F::text('antibiotic_stop', 'تاريخ توقف إعطاء المضاد الحيوي : المدة بعد العملية بالساعات'),
            F::choice('case_class', 'تصنيف الحالة', ['emergency' => 'طوارئ', 'clinics' => 'عيادات', 'inpatient' => 'داخلي', 'icu' => 'ICU', 'nicu' => 'NICU']),
            F::text('nurse_name', 'اسم الممرضة'),
            F::choice('incident', 'حادث', self::YES_NO),
            F::choice('intervention_site', 'مكان التدخل', ['same' => 'نفس مكان الإجراء', 'other' => 'مكان آخر']),
            F::text('icd10', 'كود ICD-10'),
            F::choice('operation_type', 'نوع العملية', ['elective' => 'اختيارية', 'emergency' => 'طوارئ']),
            F::choice('wound_closure', 'نوع إغلاق الجرح', ['primary' => 'أولي', 'non_primary' => 'غير أولي']),
            F::text('other_site_icd10', 'كود المكان الآخر للإجراء ICD-10'),
            F::text('operation_duration', 'الزمن الذي استغرقته العملية'),
            F::choice('laparoscopy', 'منظار بطن', self::YES_NO),
            F::choice('scope_entry', 'المنظار', ['single' => 'اختراق واحد', 'multiple' => 'متعددة']),
            F::choice('asa', '(ASA) Score', ['1' => '1', '2' => '2', '3' => '3', '4' => '4', '5' => '5']),
            F::choice('preop_antibiotic', 'هل تم إعطاء المريض مضاد حيوي قبل العملية', self::YES_NO),
            F::text('antibiotic_name_dose', 'اسم المضاد الحيوي : الجرعة'),
            F::text('anesthesia_type', 'نوع التخدير'),
            F::choice('cortisone', 'أخذ أدوية كورتيزون', self::YES_NO),
            F::text('intraop_antibiotic', 'اسم المضاد الحيوي أثناء العملية إن وجد'),
            F::text('risk_assessment', 'تقييم المخاطر'),
            ...array_map(fn (string $key, string $label) => F::choice("wound_{$key}", $label, ['yes' => 'Yes', 'no' => 'No']), array_keys($woundItems), $woundItems),
            F::choice('wound_class', 'Wound Class', ['clean' => 'Clean', 'clean_contaminated' => 'Clean-contaminated', 'contaminated' => 'Contaminated', 'dirty' => 'Dirty']),
            F::textarea('notes', 'Notes'),
        ];
    }
}
