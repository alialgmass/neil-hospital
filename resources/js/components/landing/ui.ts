import type { LandingContact } from './types';

/** Shared class strings for the public patient page. */
export const container = 'mx-auto w-full max-w-6xl px-5';
export const focusRing =
    'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-hms-teal';
export const sectionHeading =
    'text-3xl leading-snug font-bold text-balance text-hms-blue md:text-4xl md:leading-snug';
export const callTone =
    'border-hms-teal-dark bg-hms-teal-dark text-white transition-colors hover:border-hms-blue hover:bg-hms-blue';
export const whatsappTone =
    'border-hms-blue bg-hms-blue text-white transition-colors hover:bg-hms-blue-deep';

export function phoneLink(contact: LandingContact): string | null {
    return contact.phone_dial ? `tel:${contact.phone_dial}` : null;
}

export function whatsappLink(contact: LandingContact): string | null {
    return contact.whatsapp ? `https://wa.me/${contact.whatsapp}` : null;
}
