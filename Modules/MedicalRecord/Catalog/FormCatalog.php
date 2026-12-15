<?php

namespace Modules\MedicalRecord\Catalog;

use Modules\MedicalRecord\Enums\FormKind;
use Modules\MedicalRecord\Enums\MedicalResponsibility as R;

/**
 * The official forms of the hospital medical file (الملف الطبي), revision
 * 01-03-2026. Codes follow the page footers; the index page disagrees for the
 * last two forms — see specs/008-medical-record (open question 1).
 *
 * Workflow predecessors encode the default 15-minute chain: a section's
 * workflow timestamp is its predecessor's workflow timestamp + offset, the
 * first step being anchored to the episode's admission time.
 */
final class FormCatalog
{
    public const ADMISSION = 'admission';

    /** @var array<string, FormDefinition>|null */
    private static ?array $forms = null;

    /**
     * @return array<string, FormDefinition> keyed by form code, in file order
     */
    public static function all(): array
    {
        return self::$forms ??= self::build();
    }

    public static function find(string $code): ?FormDefinition
    {
        return self::all()[$code] ?? null;
    }

    public static function findOrFail(string $code): FormDefinition
    {
        return self::find($code) ?? abort(404, 'نموذج غير معروف في الملف الطبي.');
    }

    /**
     * Resolves "{form code}.{section key}" to its definitions.
     *
     * @return array{0: FormDefinition, 1: SectionDefinition}|null
     */
    public static function resolveRef(string $ref): ?array
    {
        $dot = strrpos($ref, '.');
        if ($dot === false) {
            return null;
        }

        $form = self::find(substr($ref, 0, $dot));
        $section = $form?->section(substr($ref, $dot + 1));

        return $form && $section ? [$form, $section] : null;
    }

    /**
     * @return array<string, FormDefinition>
     */
    private static function build(): array
    {
        $p = static fn (string $name): string => "medical_record.{$name}";
        $s = static fn (string $key, string $title, array $who, string $permission, ?string $predecessor = null, bool $required = true, array $fields = []): SectionDefinition => new SectionDefinition($key, $title, $who, $permission, $predecessor, 15, $required, $fields);

        $forms = [
            new FormDefinition('NIC-INDEX.01', 'محتويات الملف الطبي', 'Medical File Index', '—', kind: FormKind::Index, requiredForClose: false),

            new FormDefinition('NIC-INDEX.02', 'تقييم مخاطر السقوط وإعادة التقييم', 'Fall Risk Assessment', R::InpatientNurse->label(), [
                $s('assessment', 'تقييم مخاطر السقوط والإجراءات الوقائية', [R::InpatientNurse], $p('fall_assessment.write'), 'NIC-MR-FM-04.assessment', fields: FormFields::fallRisk()),
            ]),

            new FormDefinition('NIC-INDEX.03', 'تقييم الألم – إعادة تقييم الألم', 'Pain Assessment Scales (reference)', R::InpatientNurse->label(), kind: FormKind::Reference, requiredForClose: false),

            new FormDefinition('NIC-MR-FM-04', 'التقييم المبدئي التمريضي', 'Initial Nursing Assessment', R::InpatientNurse->label(), [
                $s('assessment', 'التقييم المبدئي التمريضي', [R::InpatientNurse], $p('nursing_assessment.write'), self::ADMISSION, fields: FormFields::initialNursingAssessment()),
            ]),

            new FormDefinition('NIC-MR-FM-05', 'تابع التقييم المبدئي التمريضي', 'Follow-up Nursing Assessment', R::InpatientNurse->label(), [
                $s('morse_admission', 'مقياس مورس المعدل — الدخول', [R::InpatientNurse], $p('fall_assessment.write'), 'NIC-MR-FM-04.assessment', fields: FormFields::morse()),
                $s('pain_assessment', 'تقييم الألم – إعادة تقييم الألم', [R::InpatientNurse], $p('pain_assessment.write'), 'NIC-MR-FM-04.assessment', fields: FormFields::painAssessment()),
                $s('morse_reassess_1', 'مقياس مورس — إعادة التقييم 1', [R::InpatientNurse], $p('fall_assessment.write'), 'NIC-MR-FM-05.morse_admission', required: false, fields: FormFields::morse()),
                $s('morse_reassess_2', 'مقياس مورس — إعادة التقييم 2', [R::InpatientNurse], $p('fall_assessment.write'), 'NIC-MR-FM-05.morse_reassess_1', required: false, fields: FormFields::morse()),
                $s('post_fall', 'إجراءات ما بعد السقوط', [R::InpatientNurse], $p('fall_assessment.write'), required: false, fields: FormFields::postFall()),
            ]),

            new FormDefinition('NIC-MR-FM-06', 'ملاحظات التمريض', 'Nursing Notes', R::InpatientNurse->label(), [
                $s('notes', 'ملاحظات التمريض', [R::InpatientNurse], $p('nursing_notes.write'), fields: FormFields::nursingNotes()),
                $s('physician_countersign', 'توقيع الطبيب على الأوامر الشفهية', [R::Physician, R::Surgeon], $p('physician_assessment.write'), required: false, fields: [FieldDefinition::textarea('comment', 'تعليق الطبيب')]),
            ], repeatable: true),

            new FormDefinition('NIC-MR-FM-07', 'تقييم طبيب القسم الداخلي', 'Inpatient Physician Assessment Sheet', R::Physician->label().' / '.R::Surgeon->label(), [
                $s('assessment', 'تقييم الطبيب وأوامره', [R::Physician, R::Surgeon], $p('physician_assessment.write'), fields: FormFields::physicianAssessment()),
            ]),

            new FormDefinition('NIC-MR-FM-08', 'ورقة الأدوية', 'Drug Sheet', R::Physician->label().' / '.R::Surgeon->label(), [
                $s('prescription', 'وصف الدواء', [R::Physician, R::Surgeon, R::Anesthesiologist], $p('drug_sheet.prescribe'), fields: FormFields::drugPrescription()),
                new SectionDefinition('administration', 'إعطاء الدواء (Given by / Checked by)', [R::InpatientNurse, R::PacuNurse], $p('drug_sheet.administer'), required: false, fields: FormFields::drugAdministration(), appendOnly: true),
            ], repeatable: true),

            new FormDefinition('NIC-MR-FM-09', 'التثقيف الصحي للمريض', 'Patient Health Education', R::Physician->label().' + التمريض', [
                $s('physician', 'شرح الطبيب وخطة رعاية العيون', [R::Physician, R::Surgeon], $p('health_education.physician.write'), fields: FormFields::educationPhysician()),
                $s('nursing', 'تقييم احتياجات التعلم وشرح التمريض وخطة الرعاية التمريضية', [R::InpatientNurse], $p('health_education.nursing.write'), fields: FormFields::educationNursing()),
            ]),

            new FormDefinition('NIC-MR-FM-10', 'قائمة تحضير المريض قبل إجراء الجراحة', 'Preoperative Patient Preparation', R::InpatientNurse->label().' + '.R::OrNurse->label(), [
                $s('ward_nurse', 'تمريض القسم الداخلي (البنود 1–9)', [R::InpatientNurse], $p('preop.ward.write'), self::ADMISSION, fields: FormFields::preopWard()),
                $s('or_nurse', 'تمريض العمليات (البنود 10–18)', [R::OrNurse], $p('preop.or.write'), 'NIC-MR-FM-10.ward_nurse', fields: FormFields::preopOr()),
            ]),

            new FormDefinition('NIC-MR-FM-11', 'التسليم والتسلم للمريض من القسم الداخلي إلى جناح العمليات', 'Inpatient to OR Handover', R::InpatientNurse->label().' + '.R::Anesthesiologist->label().' / '.R::PacuNurse->label(), [
                $s('handing_over', 'المسلِّم — تمريض القسم', [R::InpatientNurse], $p('handover.write'), 'NIC-MR-FM-10.or_nurse', fields: FormFields::handover(FormFields::HANDOVER_TO_OR)),
                $s('receiving', 'المستلِم — تمريض العمليات', [R::OrNurse, R::Anesthesiologist, R::PacuNurse], $p('handover.write'), 'NIC-MR-FM-11.handing_over', fields: FormFields::handoverReceipt()),
            ]),

            new FormDefinition('NIC-MR-FM-12', 'التسليم والتسلم للمريض من العمليات إلى القسم الداخلي', 'OR to Inpatient Handover', R::InpatientNurse->label().' + '.R::PacuNurse->label(), [
                $s('handing_over', 'المسلِّم — تمريض العمليات / الإفاقة', [R::OrNurse, R::PacuNurse], $p('handover.write'), 'NIC-MR-FM-16.sign_out_nurse', fields: FormFields::handover(FormFields::HANDOVER_TO_WARD)),
                $s('receiving', 'المستلِم — تمريض القسم', [R::InpatientNurse], $p('handover.write'), 'NIC-MR-FM-12.handing_over', fields: FormFields::handoverReceipt()),
            ]),

            new FormDefinition('NIC-MR-FM-13', 'تقييم ما قبل التخدير / التهدئة', 'Pre-Anesthesia / Sedation Assessment', R::Anesthesiologist->label(), [
                $s('assessment', 'تقييم ما قبل التخدير', [R::Anesthesiologist], $p('anesthesia.write'), fields: FormFields::preAnesthesia()),
            ]),

            new FormDefinition('NIC-MR-FM-14', 'سجل التخدير / التهدئة', 'Anesthesia - Sedation Record', R::Anesthesiologist->label(), [
                $s('record', 'سجل التخدير', [R::Anesthesiologist], $p('anesthesia.write'), fields: FormFields::anesthesiaRecord()),
            ]),

            new FormDefinition('NIC-MR-FM-15', 'تقييم وحدة الإفاقة', 'Post-Anesthesia/Sedation Care Unit (PACU) Assessment', R::Anesthesiologist->label().' + '.R::PacuNurse->label(), [
                $s('pacu_nursing', 'متابعة الإفاقة — تمريض الإفاقة', [R::PacuNurse], $p('pacu.write'), fields: FormFields::pacuNursing()),
                $s('pacu_discharge', 'الخروج من الإفاقة — طبيب التخدير', [R::Anesthesiologist], $p('pacu.write'), 'NIC-MR-FM-16.sign_out_anesthesia', fields: FormFields::pacuDischarge()),
            ]),

            new FormDefinition('NIC-MR-FM-16', 'قائمة السلامة الجراحية (الوقت المستقطع)', 'Surgical Safety Checklist (Time-out)', R::Surgeon->label().' + '.R::Anesthesiologist->label().' + '.R::OrNurse->label().' + '.R::InpatientNurse->label(), [
                $s('sign_in_ward', 'الدخول — ممرض القسم', [R::InpatientNurse], $p('safety_checklist.write'), 'NIC-MR-FM-11.receiving', fields: FormFields::signIn()),
                $s('sign_in_or', 'الدخول — ممرض العمليات', [R::OrNurse], $p('safety_checklist.write'), 'NIC-MR-FM-11.receiving', fields: FormFields::signIn()),
                $s('time_out_surgeon', 'الوقت المستقطع — الجراح', [R::Surgeon], $p('safety_checklist.write'), 'NIC-MR-FM-16.sign_in_or', fields: FormFields::timeOut()),
                $s('time_out_anesthesia', 'الوقت المستقطع — طبيب التخدير', [R::Anesthesiologist], $p('safety_checklist.write'), 'NIC-MR-FM-16.sign_in_or', fields: FormFields::timeOut()),
                $s('time_out_nurse', 'الوقت المستقطع — الممرضة المناولة', [R::OrNurse], $p('safety_checklist.write'), 'NIC-MR-FM-16.sign_in_or', fields: FormFields::timeOut()),
                $s('sign_out_surgeon', 'الخروج — الجراح', [R::Surgeon], $p('safety_checklist.write'), 'NIC-MR-FM-16.time_out_surgeon', fields: FormFields::signOut()),
                $s('sign_out_anesthesia', 'الخروج — طبيب التخدير', [R::Anesthesiologist], $p('safety_checklist.write'), 'NIC-MR-FM-16.time_out_anesthesia', fields: FormFields::signOut()),
                $s('sign_out_nurse', 'الخروج — الممرضة المناولة', [R::OrNurse], $p('safety_checklist.write'), 'NIC-MR-FM-16.time_out_nurse', fields: FormFields::signOut()),
            ]),

            new FormDefinition('NIC-MR-FM-17', 'نموذج عد الآلات الجراحية', 'Surgical Instrument Counting', R::OrNurse->label(), [
                $s('count', 'عد الآلات — المرضة المعقمة والمناولة', [R::OrNurse], $p('or_nursing.write'), fields: FormFields::instrumentCount()),
                $s('doctor_ack', 'توقيع الطبيب', [R::Surgeon], $p('surgery_report.write'), fields: []),
            ]),

            new FormDefinition('NIC-MR-FM-18', 'تقرير العملية', 'Operative Report', R::Surgeon->label(), [
                $s('report', 'تقرير العملية', [R::Surgeon], $p('surgery_report.write'), fields: FormFields::operativeReport()),
            ]),

            new FormDefinition('NIC-MR-FM-19', 'خطة الرعاية ما بعد الجراحة', 'Post Operative Care Plan', R::Surgeon->label(), [
                $s('plan', 'خطة الرعاية ما بعد الجراحة', [R::Surgeon], $p('surgery_report.write'), fields: FormFields::postOpPlan()),
            ]),

            new FormDefinition('NIC-MR-FM-20', 'ملخص الخروج / تقرير طبي', 'Discharge Summary / Medical Report', R::Surgeon->label().' / '.R::Physician->label(), [
                $s('summary', 'ملخص الخروج', [R::Surgeon, R::Physician], $p('discharge.write'), fields: FormFields::dischargeSummary()),
            ]),

            new FormDefinition('NIC-MR-FM-21', 'ملاحظات التمريض أثناء الجراحة', 'Intraoperative Nursing Notes', R::OrNurse->label(), [
                $s('notes', 'ملاحظات التمريض أثناء الجراحة', [R::OrNurse], $p('or_nursing.write'), fields: FormFields::intraOpNotes()),
            ]),

            new FormDefinition('NIC-MR-FM-22', 'قائمة استعداد غرفة العمليات', 'Operating Room Readiness Checklist', R::OrNurse->label(), [
                $s('readiness', 'استعداد الغرفة — تمريض العمليات', [R::OrNurse], $p('or_nursing.write'), fields: FormFields::orReadiness()),
                $s('anesthesia_ack', 'توقيع طبيب التخدير', [R::Anesthesiologist], $p('anesthesia.write'), fields: []),
            ]),

            new FormDefinition('NIC-MR-FM-23', 'إقرار بمعرفة المريض بحقوقه وواجباته', 'Patient Rights and Responsibilities', R::AdmissionOffice->label(), [
                $s('acknowledgement', 'إقرار المريض / الوكيل', [R::AdmissionOffice], $p('consent.write'), fields: FormFields::rightsAcknowledgement()),
            ]),

            new FormDefinition('NIC-MR-FM-24', 'إقرار موافقة على إجراء تدخل جراحي', 'Surgical Consent', R::Surgeon->label(), [
                $s('patient_consent', 'إقرار المريض والشاهد', [R::AdmissionOffice, R::Surgeon], $p('consent.write'), fields: FormFields::patientConsent()),
                $s('physician_declaration', 'إقرار الطبيب المعالج', [R::Surgeon], $p('consent.write'), fields: []),
            ]),

            new FormDefinition('NIC-MR-FM-25', 'إقرار موافقة على التخدير', 'Anesthesia Consent', R::Anesthesiologist->label(), [
                $s('patient_consent', 'إقرار المريض والشاهد', [R::AdmissionOffice, R::Anesthesiologist], $p('consent.write'), fields: FormFields::anesthesiaConsent()),
                $s('physician_declaration', 'إقرار طبيب التخدير', [R::Anesthesiologist], $p('consent.write'), fields: []),
            ]),

            new FormDefinition('NIC-MR-FM-26', 'نموذج استمارة تجميع مقام الترصد لعدوى موضع العمليات الجراحية', 'Surgical Site Infection Surveillance Form', 'لم يُحدَّد بعد', [
                $s('surveillance', 'بيانات الترصد', [R::Manager], $p('ssi.write'), fields: FormFields::ssiSurveillance()),
            ], requiredForClose: false),

            new FormDefinition('NIC-MR-FM-27', 'تتبع الملف الطبي', 'Medical File Tracking', 'كل من يستلم الملف أو يسلمه', kind: FormKind::Tracking, requiredForClose: false),
        ];

        return collect($forms)->keyBy(fn (FormDefinition $form) => $form->code)->all();
    }
}
