import {
    Activity, Ambulance, BedDouble, BarChart3, Building2, CalendarDays, ClipboardPlus, ConciergeBell,
    FileText, FlaskConical, HeartPulse, Hospital, Landmark, Network, Package, Pill, ReceiptText,
    ScanLine, ShieldCheck, ShieldPlus, Stethoscope, Users, UserRound, WalletCards,
} from 'lucide-vue-next';
import type { Component } from 'vue';

export const icons: Record<string, Component> = {
    accounting: Landmark,
    bed: BedDouble,
    billing: ReceiptText,
    calendar: CalendarDays,
    center: Building2,
    clinic: Stethoscope,
    emergency: Ambulance,
    group: Network,
    hospital: Hospital,
    insurance: ShieldPlus,
    inventory: Package,
    lab: FlaskConical,
    nursing: HeartPulse,
    patient: UserRound,
    payroll: WalletCards,
    pharmacy: Pill,
    radiology: ScanLine,
    reception: ConciergeBell,
    record: FileText,
    reports: BarChart3,
    roles: ShieldCheck,
    specialized: ClipboardPlus,
    staff: Users,
    surgery: Activity,
};
