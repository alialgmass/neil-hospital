interface CaseWithService {
    procedure?: string | null;
    booking?: { service_name?: string | null } | null;
}

/**
 * What a case is for: the booked service, plus the procedure the operations
 * staff typed when it differs. Null only when neither was recorded.
 */
export function caseService(surgery: CaseWithService): string | null {
    const names = [surgery.booking?.service_name, surgery.procedure]
        .map((name) => name?.trim())
        .filter((name): name is string => !!name);

    return names.length ? [...new Set(names)].join(' — ') : null;
}
