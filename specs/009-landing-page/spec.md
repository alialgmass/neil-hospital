# Spec: Public Landing Page (الصفحة الرئيسية العامة)

**Created**: 2026-12-28
**Status**: Draft — ready-for-agent
**Source**: One-line request ("add landing page") plus a review of the codebase. The scope below is an inference from the codebase, not something the requester has confirmed; see *Further Notes*.

---

## Problem Statement

The hospital's public address opens a lightly edited copy of the Laravel starter page. It names the hospital «مستشفى نيل», while the name saved in Settings is «مركز النيل الدولي للعيون». It says nothing about the eye services offered, and gives a visitor no phone number, address or working hours. Its look does not match the rest of the system.

A patient who reaches the site cannot tell what the centre does or how to contact it. Staff only need the page for its login link.

## Solution

Replace the page at the site root with an Arabic, right-to-left landing page for patients:

1. **Header**: logo, hospital name, and «تسجيل الدخول» (or «لوحة التحكم» when signed in).
2. **Hero**: hospital name, specialty, a short introduction, and a call button.
3. **Services**: one card per department that is currently enabled, with a short plain-language description.
4. **Contact**: phone, WhatsApp, email, address, map link and working hours.
5. **Footer**: hospital name and current year.

Hospital details come from the existing Settings screen, so staff can correct them without a developer. Any detail left empty is not shown.

## User Stories

### Patients and visitors

1. As a patient, I want to see the hospital's real name and logo, so that I know I am on the right site.
2. As a patient, I want to see that this is an eye centre, so that I know it fits my need.
3. As a patient, I want a short introduction to the centre, so that I understand what it offers.
4. As a patient, I want to see the available services, so that I know whether my case can be handled here.
5. As a patient, I want each service described in plain Arabic, so that I do not need to know medical terms.
6. As a patient on a phone, I want to tap the number to call, so that I can book without copying it.
7. As a patient, I want to open a WhatsApp chat, so that I can ask a question in writing.
8. As a patient, I want to see the address and open it on a map, so that I can get there.
9. As a patient, I want to see working hours, so that I do not come when the centre is closed.
10. As a patient, I want to email the centre, so that I can send a non-urgent enquiry.
11. As a patient on a small screen, I want a layout that fits it, so that I can read without zooming or scrolling sideways.
12. As a patient with weak eyesight, I want large text and strong contrast, so that I can read the page.
13. As a keyboard or screen-reader user, I want proper headings, landmarks, labels and visible focus, so that I can use the page.
14. As a visitor who prefers dark mode, I want the page to follow my setting, so that it is comfortable to read.
15. As a visitor, I want no empty headings or dead links when a detail is missing, so that the page looks trustworthy.
16. As a person finding the centre through search or a shared link, I want a correct title and description, so that I recognise it before opening it.

### Staff

17. As a staff member, I want a login link in the header, so that I can reach the system from the root address.
18. As a signed-in staff member, I want a dashboard link instead of the login link, so that I can return to work in one click.
19. As a staff member, I want the login and dashboard addresses unchanged, so that my bookmarks keep working.

### Administrators

20. As an administrator, I want the page to use the name, specialty, logo, phone, address and email already in Settings, so that I maintain them once.
21. As an administrator, I want to edit the introduction, WhatsApp number, map link and working hours in Settings, so that I can keep them current myself.
22. As an administrator, I want to clear an optional field to hide it, so that I control what the public sees.
23. As an administrator, I want a department whose module is switched off to disappear from the page, so that we do not advertise a service we are not offering.
24. As a user without the settings permission, I should be refused when changing these details, so that public information stays controlled.

### Hospital owner

25. As the hospital owner, I want no patient, doctor, price or financial data sent to the page, so that public access exposes nothing internal.
26. As the hospital owner, I want no sign-up link on the page, so that the public is not invited to create staff accounts.

## Implementation Decisions

### Page and route

- The page stays at the root address under the existing `home` route name, open to guests and signed-in users. Signed-in users are not redirected.
- The existing Welcome page is rewritten in place. It keeps its component name, which the app already renders without the staff layout.
- The inline route becomes a small controller that assembles the page's data. The unused `canRegister` prop is removed.
- The page is one Vue page. Split out child components only where it helps readability.

### Page data

- The hospital name, specialty and logo are already shared with every page and are reused from there.
- The controller passes three page props:
  - `contact`: phone, the first dialable number in that field, WhatsApp, email, address, map link, working hours and introduction. Empty strings are normalised to `null`.
  - `services`: value, label and description for each enabled department.
  - `seo`: title and description, also used by the initial HTML.
- Only these named settings are passed. The full settings collection is never sent, since it holds the tax number and financial configuration.

### Services

- The list comes from the `Department` enum and its existing enabled-module filter. The frontend must not keep its own department list.
- The enum gains a public description per department, next to its label. All six cases need one: Clinic, Labs, Surgery, Lasik, Laser and Pentacam.
- If no department is enabled, the services section is hidden.

### Settings

- Four optional keys are added: `hospital_about`, `hospital_whatsapp`, `hospital_map_url` and `hospital_working_hours`. All are free text.
- A data migration adds the missing rows with empty values and never overwrites existing ones, following earlier settings migrations. There is no table change.
- The fields go in the existing «بيانات المستشفى» section and use the existing save endpoint and `settings.manage` permission.
- The save endpoint accepts any string, so the controller must treat these values as untrusted. A map link that is not `http` or `https` is passed as `null`. Text is rendered escaped, never as HTML.

### Links

- The call button uses a `tel:` link and email uses `mailto:`.
- WhatsApp needs an international number. Strip non-digits, then convert an Egyptian local number (`01xxxxxxxxx`) to the `20` prefix. If the result is not a plausible number, omit the link.
- With no phone number, the hero button falls back to WhatsApp, and is hidden if neither exists.
- Login and dashboard links use Wayfinder route functions.

### Appearance, title and description

- Use the existing hospital colour tokens, the Cairo and Tajawal fonts already loaded, and existing UI components. Remove the starter page's hard-coded colours and external Inter stylesheet.
- No new dependency and no stock photography.
- The title and meta description use the hospital name, specialty and introduction. They must be in the initial HTML, because crawlers and link previews may not run JavaScript.
- The browser title currently gets the application name as a suffix, and that is still `Laravel` in the local environment. The landing page must show the hospital name without it.

## Testing Decisions

- **What makes a good test here**: request the page as a visitor would and check what the response contains. Do not assert on CSS classes, markup structure or private methods.
- **One seam**: an HTTP request to the `home` route, with Inertia assertions on the component and props. No new seam is needed.
- **Cases to cover**:
  - A guest and a signed-in user both get a successful response.
  - Saved contact settings appear in `contact`; empty or missing ones are `null`.
  - A disabled module's department is absent from `services`; enabled ones carry a label and description.
  - With every department module disabled, the page still loads and `services` is empty.
  - A `javascript:` map link becomes `null`; an `https` link is kept.
  - Local, international and invalid WhatsApp numbers are handled as described.
  - `contact` contains only the agreed keys, and the tax number is not in the response.
  - The initial HTML contains the hospital name and the description.
- **Settings**: post the new keys to the existing settings endpoint as an administrator, then check the landing page shows them. Check a user without permission is refused.
- **Prior art**: the example feature test (already requests `home`), the settings logo test, the system module toggle test and the dashboard test.
- **Manual check**: phone and desktop widths, light and dark mode, and keyboard navigation.

## Out of Scope

- Online booking, appointment requests, contact forms or any other public data entry.
- Patient accounts, result lookup or online payment.
- Doctor profiles and prices.
- Offers, articles, testimonials, galleries and statistics.
- An English version.
- A page builder, or editing service descriptions from Settings.
- Analytics, cookie banners and advertising tags.
- Correcting «مستشفى النور» where it is hard-coded on the login page and in the staff layout.
- Changing whether registration is enabled (see below).

## Further Notes

- **Public registration is open.** The registration feature is on, and new accounts need no approval or email verification: the user model does not require it. Anyone who finds the register address can create an account and open the dashboard route. This exists today, but a page that draws public traffic makes it more pressing. Decide on it before promoting the site.
- **Doctors are left out on purpose.** In the local database, 20 of 21 active doctors have no specialty recorded, and publishing names is the hospital's decision.
- **Content needed from the hospital**: introduction, working hours, map link, WhatsApp number, and approval of the six service descriptions. The page works without the settings content. Descriptions should avoid medical claims or promised outcomes.
- **Local settings**: phone and address are filled in and email is empty. The production values were not checked.
- **Deployment**: run the migration and rebuild the frontend assets.
- **Assumption to confirm**: the audience is patients. If the page is meant to present the system to staff or to sell the software, the content sections change, while the route and test seam stay the same.
