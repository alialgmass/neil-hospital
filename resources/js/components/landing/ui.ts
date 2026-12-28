import type { LandingContact } from './types';

/** Shared class strings for the public patient page. */
export const container = 'mx-auto w-full max-w-6xl px-5';
export const focusRing =
    'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-hospital-accent';
export const sectionHeading =
    'text-3xl leading-snug font-bold text-balance md:text-4xl md:leading-snug';
export const callTone =
    'border-hospital-primary bg-hospital-primary text-white transition-colors hover:bg-hospital-primary-dark';
export const whatsappTone =
    'border-teal-700 bg-teal-700 text-white transition-colors hover:bg-teal-800';

export function phoneLink(contact: LandingContact): string | null {
    return contact.phone_dial ? `tel:${contact.phone_dial}` : null;
}

export function whatsappLink(contact: LandingContact): string | null {
    return contact.whatsapp ? `https://wa.me/${contact.whatsapp}` : null;
}
