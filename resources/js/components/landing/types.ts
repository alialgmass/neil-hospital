export type LandingContact = {
    about: string | null;
    phone: string | null;
    phone_dial: string | null;
    whatsapp: string | null;
    email: string | null;
    address: string | null;
    map_url: string | null;
    working_hours: string | null;
};

export type LandingService = {
    value: string;
    label: string;
    description: string;
};

export type LandingSection = { id: string; label: string };
