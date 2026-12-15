/** Shapes of the medical-record (الملف الطبي) props sent by the MedicalRecord module. */

export type FormStatus = 'pending' | 'in_progress' | 'completed' | 'cancelled';

export interface MedicalFormSummary {
    code: string;
    name_ar: string;
    name_en: string;
    department: string;
    repeatable: boolean;
    kind: 'form' | 'index' | 'reference' | 'tracking';
    revision: string;
    status: FormStatus;
    can_start: boolean;
    awaiting: string[];
    instances: { id: string; sequence_no: number; status: FormStatus }[];
}

export interface TimelineEvent {
    at: string;
    type: 'signature' | 'tracking';
    action: string;
    action_label: string;
    form_code: string;
    form_name: string | null;
    instance_id: string | null;
    section_title: string | null;
    user_name: string;
    reason: string | null;
    out_of_sequence: boolean;
}

export interface EpisodeSummary {
    id: string;
    booking_id: string;
    file_no: string;
    dept: string;
    dept_label: string;
    service_name?: string | null;
    status: 'open' | 'discharged' | 'closed' | 'cancelled';
    status_label: string;
    admitted_at: string;
    discharged_at?: string | null;
    progress: { completed: number; total: number };
    forms: MedicalFormSummary[];
    missing_signatures: { label: string; count: number }[];
    can_track: boolean;
    can_discharge: boolean;
    can_close: boolean;
    can_cancel: boolean;
    can_print: boolean;
    timeline: TimelineEvent[];
}

export interface MedicalRecordTabData {
    episodes: EpisodeSummary[];
    can_open: boolean;
    openable_bookings: {
        id: string;
        service_name?: string | null;
        dept: string;
        visit_date?: string | null;
    }[];
}

export type FieldType =
    | 'text'
    | 'textarea'
    | 'number'
    | 'date'
    | 'time'
    | 'boolean'
    | 'choice'
    | 'multi'
    | 'checklist'
    | 'table'
    | 'reference';

export interface FieldDef {
    key: string;
    label: string;
    type: FieldType;
    options: Record<string, string>;
    columns: FieldDef[];
    required: boolean;
}

export interface SignatureView {
    id: string;
    action: 'sign' | 'amend' | 'override' | 'cancel';
    action_label: string;
    user_name: string;
    role_names: string | null;
    responsibility: string | null;
    signed_at: string;
    data_version: number;
    reason: string | null;
    out_of_sequence: boolean;
}

export interface SectionView {
    key: string;
    title: string;
    responsibilities: { value: string; label: string }[];
    in_workflow: boolean;
    required: boolean;
    append_only: boolean;
    fields: FieldDef[];
    status: 'draft' | 'signed' | 'amended';
    data: Record<string, unknown>;
    data_version: number;
    submitted_at: string | null;
    signed_at: string | null;
    signed_by_name: string | null;
    workflow_timestamp: string | null;
    available_at: string | null;
    out_of_sequence: boolean;
    can_write: boolean;
    can_amend?: boolean;
    can_override?: boolean;
    signatures: SignatureView[];
}

export interface FormScreenProps {
    episode: {
        id: string;
        file_no: string;
        status: string;
        status_label: string;
        admitted_at: string;
        patient_name: string | null;
        patient_age: number | null;
        service_name: string | null;
    };
    form: {
        code: string;
        name_ar: string;
        name_en: string;
        department: string;
        repeatable: boolean;
        revision: string;
        accepts_paper_scan: boolean;
    };
    scans: {
        id: number;
        name: string;
        file_name: string;
        url: string;
        uploaded_at: string | null;
    }[];
    can_attach_scan: boolean;
    instance: {
        id: string;
        sequence_no: number;
        status: FormStatus;
        revision: string;
    };
    references: Record<string, string | number | null>;
    sections: SectionView[];
}
