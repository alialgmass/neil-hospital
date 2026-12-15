# Spec: Inpatient Medical File (الملف الطبي) — Nile International Eye Center

**Created**: 2026-12-15
**Status**: Draft — ready-for-agent (open questions in *Further Notes* must be answered by the document owner before the form catalog is frozen)
**Source**: Hospital medical-file PDF «الملف الطبى» (27 pages, every form revision dated 01-03-2026) + the feature brief. The PDF is the reference for form content and layout only. It is not the data store.

---

## Problem Statement

Each inpatient admission (surgery, LASIK or laser case) at the hospital needs a 26–27-form paper medical file. Nurses, the ward/attending physician, the surgeon, the anesthesiologist, OR nurses, PACU nurses and the admission office each fill in and sign their own part. Today:

- The HMS already stores part of this information, in the wrong shape for the file. The clinic sheet has an outpatient nursing assessment and fall screen. The medical examination has history and medications. The surgery record has a free-text operative report and complications. None of it is laid out as the official forms, signed per section, or printable as the hospital file.
- The rest exists only on paper: Morse fall scale, pain reassessments, drug sheet with given/checked-by, handovers, pre-anesthesia, anesthesia record, PACU Aldrete score, time-out checklist, instrument count, OR readiness, consents, SSI surveillance, file tracking. It cannot be searched or audited, and it can go missing.
- Nobody can see which forms are missing, which are waiting for another department's signature, or who signed what and when.
- A signature is a typed name, e.g. the clinic sheet's `nurse_signature_name`. It is not tied to a user account, and signed data can be overwritten silently.
- The accreditation timing rule (nursing assessment within the first quarter-hour, then each step after the previous one) cannot be shown, because the system records no workflow sequence time.

## Solution

Add a **Medical Record** module that turns each admission into an **episode** with a catalog of the official forms. Each form is split into **sections** owned by exactly one responsibility (inpatient nursing, OR nursing, PACU nursing, physician, surgeon, anesthesiologist, admission office, file custodian).

- A **«الملف الطبي» tab inside the existing patient file** (`booking/PatientFile`) lists each episode of the patient's `file_no`. Each episode shows: progress, forms completed / pending / in progress, missing signatures, responsible departments, and a chronological event timeline.
- A **form screen** per form instance shows the sections. The current user can edit and sign only the sections their permissions cover. Every other section is read-only, with its status, signer, actual times and the separately labelled *workflow time*.
- Data the HMS already holds (booking identity, clinic sheet, medical examination, surgery, lab results) is **shown inside the forms by reference**, not copied. Only fields the HMS does not have get new storage.
- **Signing is immediate.** Saving and signing never wait. The server records the real `submitted_at` / `signed_at` and also computes a `workflow_timestamp` = predecessor's workflow timestamp + 15 minutes (chain rule, approved by the user).
- Signed sections are **locked**. A correction is an **amendment** with a mandatory reason. The original signed snapshot is kept and the history is visible.
- Every form prints on **A4** in the original layout (hospital header and logo, name, medical number, form code, revision date, signer names and real signature times, workflow time where relevant).

## User Stories

### Episode & patient identity
1. As an admission-office clerk, I want to open a medical-record episode for a surgery/LASIK/laser booking, so that all forms for that admission are grouped together.
2. As an admission-office clerk, I want the episode to take the patient's name, medical number (`file_no`), age, gender and national ID from the booking, so that I never type identity twice.
3. As any clinician, I want each admission to be a separate episode, so that documents from different admissions are never mixed.
4. As any clinician, I want to see all episodes of a patient in the patient file, newest first, so that I can review past admissions.
5. As an admission-office clerk, I want opening an episode twice for the same booking to return the existing one, so that duplicate files cannot exist.
6. As the attending physician, I want to mark the episode discharged with a server-recorded discharge time once the discharge summary is signed, so that the admission has a clear end.
7. As a medical-records officer, I want to close an episode only when required forms are complete, or with a reason when they are not, so that incomplete files are flagged rather than hidden.
8. As a manager, I want an episode cancelled with a reason, never deleted, if the admission is cancelled, so that the record trail stays intact.

### Dashboard
9. As a nurse, I want a medical-record tab in the patient file, so that I don't have to leave the screen I already use.
10. As any clinician, I want overall progress per episode, e.g. "14 / 26 forms", so that I can see how complete the file is.
11. As any clinician, I want forms grouped as completed / in progress / pending / awaiting another department, so that I know what is blocking.
12. As a head nurse, I want a list of missing signatures with the responsible department, so that I can chase the right person.
13. As any clinician, I want a chronological timeline of signed sections, amendments and file transfers, so that the admission reads as one story.
14. As any clinician, I want my own pending sections highlighted, so that I see my work first.
15. As a user without write permissions, I want a read-only file, with no edit or sign buttons, so that I can review safely.

### Form catalog & instances
16. As a medical-records officer, I want every official form (code, Arabic/English name, revision date, responsible department) in a catalog, so that the digital file matches the paper index.
17. As a medical-records officer, I want unique forms (initial nursing assessment, pre-anesthesia, operative report, discharge summary, consents, …) limited to one active instance per episode, so that they cannot be duplicated by accident.
18. As a nurse, I want to add as many nursing notes, pain reassessments and drug-sheet entries as needed, so that repeatable forms are not artificially limited.
19. As a medical-records officer, I want each instance to store the form version/revision it was completed against, so that a later revision of the paper form doesn't reinterpret old data.
20. As a medical-records officer, I want to cancel a wrongly created instance with a reason instead of deleting it, so that the trail survives.

### Section responsibility & authorization
21. As an inpatient nurse, I want to fill and sign the inpatient-nursing sections (fall risk, pain, initial and follow-up nursing assessment, nursing notes, ward part of pre-op prep and handovers), so that my work is attributed to me.
22. As an inpatient nurse, I must be refused (403) when I try to save or sign a physician, surgeon or anesthesia section, even by direct HTTP request.
23. As a ward physician, I want to fill and sign the physician assessment, physician orders and drug-sheet prescriptions, but not nursing sections unless explicitly granted, so that responsibility stays clear.
24. As a surgeon, I want to fill and sign the operative report, post-op care plan, discharge summary, the surgeon's part of the time-out checklist, and the physician declaration of the surgical consent.
25. As an anesthesiologist, I want to fill and sign pre-anesthesia assessment, anesthesia record, PACU (physician part), anesthesia consent and my part of the time-out checklist.
26. As an OR nurse, I want to complete OR readiness, instrument count, intra-op nursing notes, the OR part of pre-op prep and handovers and my time-out part, but be refused on admission-office forms.
27. As a PACU nurse, I want to complete the PACU nursing part and the receiving/handing side of the OR↔ward handovers.
28. As an admission-office clerk, I want to record the patient-rights acknowledgement (FM-23), but not clinical sections.
29. As any employee handing over or receiving the physical file, I want to record a file-tracking row (from, to, deliverer, receiver, page count, notes), so that custody is traceable.
30. As an admin, I want write access granted per form family, so that a role in a department does not automatically get every form of that department.
31. As an admin, I want the existing roles to receive sensible defaults, plus new roles for anesthesiologist, OR nurse, PACU nurse, inpatient nurse and admission office, so that I can assign staff without building permission lists from scratch.
32. As any viewer, I want to see who signed a section, their role and department at signing time, so that later role changes don't rewrite history.

### Shared forms (multi-signature)
33. As the time-out team, I want the surgical safety checklist split into Sign-in (ward nurse + OR nurse), Time-out (surgeon + anesthesiologist + circulating nurse) and Sign-out (surgeon + anesthesiologist + circulating nurse), each signed independently, so that one person cannot sign for the team.
34. As an inpatient nurse and OR nurse, I want the pre-op preparation checklist (FM-10) and each handover form (FM-11, FM-12) to have a "handing over" and a "receiving" section, so that both sides sign.
35. As a PACU nurse and anesthesiologist, I want separate PACU signatures, so that discharge from PACU carries both.
36. As a physician and nurse, I want FM-09 health education split into a physician part (explanations + ophthalmic plan of care) and a nursing part (learning-needs assessment, nursing explanations, nurse plan of care), signed separately.
37. As any participant, I want a shared form to show "awaiting <department>" until every required section is signed, so that partial completion is obvious.

### Saving, signing & the 15-minute workflow time
38. As a nurse, I want to save a draft of my section at any time without signing, so that I can complete it in steps.
39. As a nurse, I want to sign immediately after saving, with no waiting period and no disabled button, so that care is never delayed by software.
40. As an auditor, I want `submitted_at` and `signed_at` taken from the server clock, so that a wrong browser clock or a tampered request cannot change them.
41. As an auditor, I want each workflow step to also have a `workflow_timestamp` = predecessor's workflow timestamp + 15 minutes, with the first step anchored to the episode's admission time, so that the accreditation sequence is reconstructable.
42. As an auditor, I want the workflow timestamp always labelled «توقيت سير العمل» and never shown as the signing or clinical time, so that nobody mistakes it for when care happened.
43. As a head nurse, I want parallel steps, e.g. fall and pain assessment, to share a predecessor and not block each other.
44. As a nurse, I want a dependent step to show an `available_at` hint, but still let me save and sign before then, so that the rule informs rather than blocks.
45. As an auditor, I want re-submitting the same section (double-click, network retry) to produce no second signature and no advanced workflow timestamp, so that retries are harmless.
46. As a supervisor with override permission, I want to record an emergency override (reason mandatory, my identity stored) when a step is signed out of sequence, so that legitimate exceptions are documented.
47. As an auditor, I want a section never marked completed just because time passed, and never auto-signed, so that every completion is a human act.

### Amendments & audit
48. As a clinician who signed by mistake, I want to amend my signed section with a mandatory reason, so that the correction is traceable.
49. As an auditor, I want every amendment to keep the original signed data snapshot and show old vs new values, so that nothing is silently overwritten.
50. As an auditor, I want amendments to leave the original `workflow_timestamp` unchanged and add the amendment as its own timeline event, so that workflow history is preserved.
51. As an auditor, I want each sign, amend, override, cancel and transfer action written to the existing activity log as well, so that the admin activity screen keeps working.
52. As a manager, I want an administrative monitoring view of open episodes with overdue or missing signatures per department, so that compliance can be managed.

### Reusing existing data (no duplication)
53. As a ward physician, I want FM-07 to show the patient's existing medical-examination history (systemic diseases, eye history, medications) as context, so that I don't retype it. The inpatient assessment itself is a new signed document.
54. As an inpatient nurse, I want FM-04 to show the clinic sheet's allergies, current medications and outpatient fall screen as read-only context, without copying them into the new form.
55. As a surgeon, I want FM-18 to edit the existing surgery record's procedure, eye, anaesthesia type, operative report text and complications, so that the surgery screen and the medical file show the same report.
56. As a surgeon, I want the FM-18 fields the surgery record lacks (operation category, pre/post-op diagnosis, implant details) stored on the form section.
57. As a surgeon, I want FM-20 to pre-display admission date (episode), procedure (surgery record) and lab results (Labs), so that the discharge summary references the source records.
58. As an OR nurse, I want FM-21 surgery start/end times to come from the surgery record's `started_at` / `ended_at`, so that the two never disagree.

### Printing
59. As a medical-records officer, I want to print any form on A4 in the original layout and language (Arabic RTL, English where the original is English), so that the paper file can be produced on demand.
60. As a medical-records officer, I want to print the whole episode in catalog order with the index (NIC-INDEX.01) first, so that the full file can be archived.
61. As an auditor, I want printed signatures to show the signer's name, role and actual signed time, and the workflow time labelled separately, so that the paper copy is honest.
62. As a medical-records officer, I want amended sections to print the current value with an "amended" mark and the amendment reason, so that the paper shows corrections.

### Consents (patient-signed documents)
63. As a surgeon, I want FM-24 to record the procedure, the patient/guardian and witness names and ID numbers, and my declaration signature, so that the consent is complete.
64. As an admission clerk, I want to attach a scan of the patient-signed paper (FM-23/24/25) to the section, so that the patient's wet signature is kept. The system records the patient's details but never pretends the patient signed digitally.

## Implementation Decisions

### Verified architecture (current `master`)
- **No Patient model.** Identity (`patient_name`, `file_no`, age, gender, national ID, phone, address, kinship) lives on **Booking**. **Correction (found during implementation):** `bookings.file_no` has a UNIQUE index and `MrnGeneratorService` issues a new number per booking, so in practice one `file_no` holds one booking — `file_no` does not group a patient's visits today. The design is unaffected (one episode per booking, episodes never mixed), but "all admissions of one patient" cannot be listed until a patient identity spans bookings. The patient file page loads all bookings by `file_no` with `clinicSheet`, `surgery`, `diagnosticResults`, `insuranceClaim` and archive media.
- **Booking** has one `ClinicSheet`, one `MedicalExamination`, one `Surgery`, and many `DiagnosticResult`. `dept` is the `Department` enum: clinic, labs, surgery, lasik, laser, pentacam.
- **ClinicSheet** (Clinic module) is the *outpatient* sheet: chief complaint, VA/IOP, allergies, current/plan medications, nursing-history answers, a 5-item outpatient fall screen (0/5 scores, unlike Morse), drops given, critical results, nursing notes. Its signature is free-text `nurse_signature_name` / `evaluator_name`.
- **MedicalExamination** (Clinic) has history, systemic diseases, medications, assessment and plan, a `draft`/`finalized` status with `finalized_by`/`finalized_at`, and a policy.
- **Surgery** (Surgery module, also used for LASIK/laser via `dept`) has procedure, eye, `anaesthesia` enum (local/general/topical/sedation), surgeon, OR bed, state machine (scheduled/prep/in_progress/completed/cancelled), free-text `pre_op_notes`, `op_report`, `post_op_notes`, `complications`, and `started_at`/`ended_at`.
- **Users / staff:** `User` uses Spatie `HasRoles`. HR `Employee` links `user_id` to `dept` and `position`. `Doctor` links `user_id` and has `is_anesthesiologist`. Roles today: admin, doctor, reception, accountant, nurse, call_center, store_keeper. There is no anesthesiologist, OR-nurse, PACU-nurse or admission-office role. A `transfer_medical_record` permission exists (clinic → surgery transfer).
- **Permissions** are seeded in the roles/permissions seeder and added on existing installs through data migrations that `firstOrCreate` and grant to roles. `PermissionConsistencyTest` and `PermissionTranslationsTest` enforce that every used permission is seeded and has Arabic and English labels.
- **Audit:** an immutable `ActivityLog` (no `updated_at`, with user name, action, module, record id, old/new values, IP), written through `ActivityLogService::log()` from about 54 call sites. There is no signature concept.
- **Conventions:** modules contain Actions, Controllers, DTOs, Enums, Http/Requests, Models, Policies, Providers, Repositories (interface + implementation), Routes, Services, States (spatie/laravel-model-states). Models use ULIDs. Printing uses a dedicated Inertia print page plus a `usePrint` composable (see the examination print page). The UI reuses shared `Modal`, `Badge`, `DataTable` and `StatCard`, with hospital colour tokens and RTL.
- **Database:** production is MySQL and tests run on SQLite. Some production tables are MyISAM, so **every new table must be created explicitly as InnoDB** for transactions and FKs to hold. Name long FKs and indexes explicitly (64-char limit).

### New module: `MedicalRecord`
A new module is justified: episodes, form instances, sections, signatures, amendments, workflow time and file tracking are new domain responsibilities. It depends on Booking, Clinic, Surgery, Labs and Admin. They do not depend on it, except for one new tab in the patient-file page.

### Schema proposal (all InnoDB, ULID PKs, `created_by`/`updated_by` user FKs where noted)

| Table | Purpose | Key columns / constraints |
|---|---|---|
| `medical_record_episodes` | One admission | `booking_id` FK **unique**, `file_no` (indexed, from booking), `dept` (Department enum), `admitted_at`, `discharged_at` null, `status` (state: open → discharged → closed; cancelled), `close_reason` null, `created_by`, `updated_by` |
| `medical_form_instances` | One filled copy of a catalog form | `episode_id`, `booking_id` (denormalised for scoping), `form_code`, `form_revision`, `sequence_no` (1 for unique forms; 1..n for repeatables), `status` (pending / in_progress / completed / cancelled), `source_type`/`source_id` null (the reused record, e.g. Surgery), `completed_by`, `completed_at`, `cancel_reason`; **unique (`episode_id`, `form_code`, `sequence_no`)**. Unique forms always use `sequence_no = 1`, so the constraint makes duplicates impossible |
| `medical_form_sections` | One independently signed part | `form_instance_id`, `section_key`, `responsibility` (enum), `status` (draft / signed / amended), `data` (JSON, only fields not owned by another model), `data_version` (int, incremented per signed change), `submitted_at`, `submitted_by`, `signed_at`, `signed_by`, `workflow_timestamp`, `available_at` null; **unique (`form_instance_id`, `section_key`)** |
| `medical_record_signatures` | Immutable signature/audit rows (no `updated_at`, never updated or deleted) | `section_id`, `action` (sign / amend / override / cancel / reopen), `user_id`, `user_name`, `role_names`, `department` (snapshot at signing), `signed_at` (server), `data_version`, `data_snapshot` (JSON of the section data + referenced-source fields as signed), `reason` null (required for amend/override/cancel), `idempotency_key` **unique** |
| `medical_record_tracking` | FM-27 custody rows (repeatable, append-only) | `episode_id`, `moved_at`, `from_location`, `to_location`, `delivered_by` (user), `received_by` (user), `page_count`, `notes` |

Repeatable rows *inside* one form, e.g. drug-sheet administrations, nursing-note lines, vitals series, instrument counts, live as arrays in `data`, each row with its own author and server time. A repeatable form *instance* (another pain reassessment) is a new `sequence_no`.

### Form catalog (code, not a table)
The catalog is a PHP enum/config, versioned in code. For each form it defines: code, revision date, Arabic/English names, repeatable or unique, required for closing, linked source model, and sections. For each section: key, responsibility, write permission, validation rules, the fields it owns vs fields it reads from a source model, and its **workflow predecessor**. A catalog consistency test guards it (see Testing).

### Form → existing model mapping

"Reuse" = displayed by reference from the source and never copied. "Write-through" = the section edits the existing model, and the signature snapshot records the values. "New" = stored in the section's `data`.

| Code (as printed in footer) | Form | Section(s) → responsibility | Reuse / write-through | New data |
|---|---|---|---|---|
| NIC-INDEX.01 | Medical file index | — (generated) | Catalog + instance statuses | None. Rendered from catalog; no signature |
| NIC-INDEX.02 | Fall risk & reassessment (high-risk criteria + preventive measures) | `assessment` → inpatient nursing | Age (booking); outpatient fall screen (clinic sheet) shown as context | Risk-criteria checkboxes, preventive-measure done/not-done rows |
| NIC-INDEX.03 | Pain assessment & reassessment | Reference sheet (NRS / Wong-Baker / FLACC). **No data fields of its own** | — | None. Scores are recorded in FM-05 pain rows; INDEX.03 prints as a static reference page |
| NIC-MR-FM-04 | Initial nursing assessment | `assessment` → inpatient nursing | Identity, age (booking); allergies, current medications (clinic sheet / exam) as context; operation type (surgery) | Arrival time, info sources, surgical side, height/weight, home meds, vitals series, functional/psych/social/abuse/nutrition/discharge-needs screens, line/tube tracking table, physician-notified block |
| NIC-MR-FM-05 | Follow-up nursing assessment | `morse_admission`, `morse_reassess_1`, `morse_reassess_2`, `post_fall` (if any), `pain_reassessment` rows → inpatient nursing | — | Modified Morse items + total + risk band, post-fall actions and vitals, pain rows (date, time, location, rating, intervention, nurse sig, physician sig, comment) |
| NIC-MR-FM-06 | Nursing notes | repeatable; `notes`, `critical_result_received`, `critical_result_reported`, `verbal_orders` (read-back), `critical_alarms` → inpatient nursing; verbal-order rows also need a physician countersign section | Clinic sheet `critical_results` shown only if same booking | All rows |
| NIC-MR-FM-07 | Inpatient physician assessment | `assessment`, `orders` (repeatable rows), `one_time_medication` → physician | Medical examination history/systemic diseases/medications as context | Complaints, medical history checkboxes, ophthalmic history R/L, candidate for surgery, orders rows, one-time medication rows |
| NIC-MR-FM-08 | Drug sheet | `prescription` (physician) per drug; `administration` rows (given-by + checked-by, two **distinct** users) → nursing | Existing medication catalogue (exam/clinic `medications`) only as a picker source | Drug, dose, route, duration, frequency, PRN max, IV diluent/rate, administration rows |
| NIC-MR-FM-09 | Patient health education | `nursing_learning_needs`, `physician_education`, `ophthalmic_plan` (physician), `nursing_education`, `nurse_plan_of_care` (nursing) | — | All checklists |
| NIC-MR-FM-10 | Pre-op preparation checklist | `ward_nurse` (items 1–9 + vitals) → inpatient nursing; `or_nurse` (items 10–18) → OR nursing | Eye (surgery); consent presence derived from FM-24/25 status | Checklist ticks, fasting time, notes/implants |
| NIC-MR-FM-11 | Ward → OR handover (ISBAR + transport level) | `handing_over` → inpatient nursing; `receiving` → OR nursing / anesthesia / PACU (see open question 4) | Allergies/history context | ISBAR fields, lines/tubes, labs flag, 6-item checklist, transport level A/B/C |
| NIC-MR-FM-12 | OR → ward handover | `handing_over` → PACU nursing; `receiving` → inpatient nursing | Same | Same structure (8-item checklist) |
| NIC-MR-FM-13 | Pre-anesthesia / sedation assessment | `assessment` → anesthesiologist | Name, file no, age (booking); procedure, surgeon (surgery); consent status (FM-25) | ASA, weight/height, comorbidities, meds, exam, airway (Mallampati, limitations, teeth), labs, recommendations, plan |
| NIC-MR-FM-14 | Anesthesia / sedation record | `plan_pre_induction`, `intra_op_timeline` (rows), `discharge_from_or` → anesthesiologist | Anaesthesia type (surgery, write-through) | Pre-induction vitals, induction/airway/ventilation, timeline rows, OR discharge status, post-procedure pain mgmt, start/end time |
| NIC-MR-FM-15 | PACU assessment | `pacu_nursing` (vitals 0–60, meds, drains, O₂, Aldrete A) → PACU nursing; `pacu_discharge` (Aldrete B, ready, destination) → anesthesiologist + PACU nurse | Anaesthesia type (surgery) | Vitals grid, pain, meds/fluids, urine, drains, O₂, Aldrete A/B with computed totals (≥ 9 suitable), time in/out |
| NIC-MR-FM-16 | Surgical safety checklist (time-out) | `sign_in` → inpatient nurse + OR nurse (two sections); `time_out` → surgeon, anesthesiologist, circulating nurse (three sections); `sign_out` → same three | Patient identity, procedure, eye (surgery) | All checkboxes |
| NIC-MR-FM-17 | Surgical instrument count | `count` → OR nursing (scrub + circulating); `doctor_ack` → surgeon | — | Instrument rows × before/during/after (present / missing / NA) with times |
| NIC-MR-FM-18 | Operative report | `report` → surgeon | **Write-through Surgery**: procedure, eye, anaesthesia, `op_report` (findings/procedure/closure), `complications`; `started_at`/`ended_at` | Operation category (elective/emergency), pre/post-op diagnosis, complications yes/no, implant site/device/manufacturer/type/size, sticker scan (media) |
| NIC-MR-FM-19 | Post-op care plan | `plan` → surgeon | Surgery `post_op_notes` write-through for "special remarks" | Transfer to, positioning, mobility, feeding, wound, connections, reoperation, consultation, complications/alarm flags, meds-attached flag |
| NIC-MR-FM-20 | Discharge summary | `summary` → surgeon / attending | Admission date (episode), procedure & complications (surgery), labs (Labs `DiagnosticResult`) shown | Diagnoses, presentation, course, meds during/at discharge, condition, transport, instructions, destination, Arabic summary |
| NIC-MR-FM-21 | Intra-op nursing notes | `notes` → OR nursing | Surgery `started_at`/`ended_at`; anesthesiologist (FM-14) | Anesthesia start/end, allergy test, IV lines, diathermy, catheter, specimens, scrub/circulating names and relieve times |
| NIC-MR-FM-22 | OR readiness checklist | `readiness` → OR nursing; `anesthesia_ack` → anesthesiologist | — | Equipment rows × availability (present-working / absent / NA) + notes |
| NIC-MR-FM-23 | Patient rights & responsibilities | `acknowledgement` → admission office | Identity (booking) | Signer name, relation (kinship enum), date/time, attached signed scan |
| NIC-MR-FM-24 | Surgical consent | `patient_consent` (recorded by admission/surgeon) + `physician_declaration` → surgeon | Procedure (surgery) | Patient/guardian & witness name/ID, attached signed scan, physician declaration |
| NIC-MR-FM-25 | Anesthesia consent | same pattern → anesthesiologist | Anaesthesia type | Same (page 25 was not inspected field-by-field; follows FM-24 structure, to confirm) |
| NIC-MR-FM-26 *(footer)* | SSI surveillance | `surveillance` → **unassigned, needs owner confirmation**; gated by `medical_record.manage` until decided | Admission/discharge dates (episode), operation date/name, surgeon (surgery), anesthesia type | Diabetes, virology, ICD-10 codes, antibiotic timing, ASA, wound-class table |
| NIC-MR-FM-27 *(footer)* / FM-26 *(index)* | Medical file tracking | Rows → any user with `medical_record.tracking.write` | — | `medical_record_tracking` table (not a form section) |

### Permissions & role matrix
New permissions are added by a data migration (existing pattern) **and** the seeder, with Arabic and English labels:

`medical_record.view`, `medical_record.manage` (open/close/cancel episodes, unassigned forms, monitoring), `medical_record.index.write` (admission office: open episode, FM-23), `medical_record.fall_assessment.write`, `medical_record.pain_assessment.write`, `medical_record.nursing_assessment.write` (FM-04/05), `medical_record.nursing_notes.write` (FM-06), `medical_record.health_education.nursing.write`, `medical_record.health_education.physician.write`, `medical_record.physician_assessment.write` (FM-07), `medical_record.drug_sheet.prescribe`, `medical_record.drug_sheet.administer`, `medical_record.preop.ward.write`, `medical_record.preop.or.write`, `medical_record.handover.write`, `medical_record.anesthesia.write` (FM-13/14/25), `medical_record.pacu.write`, `medical_record.safety_checklist.write` (combined with responsibility), `medical_record.or_nursing.write` (FM-17/21/22), `medical_record.surgery_report.write` (FM-18/19), `medical_record.discharge.write` (FM-20), `medical_record.consent.write`, `medical_record.tracking.write`, `medical_record.amend`, `medical_record.workflow.override`, `medical_record.print`.

There is **no separate `medical_record.sign`**. Holding the section's write permission *and* matching its responsibility lets a user sign that section. This avoids a meaningless global "sign" grant.

A user may write a section only when **both** hold:
1. they have the section's write permission, and
2. their responsibility matches. Responsibility comes from a new `MedicalResponsibility` enum (inpatient_nurse, or_nurse, pacu_nurse, physician, surgeon, anesthesiologist, admission_office). It is resolved from role. Surgeon and anesthesiologist come from the linked `Doctor`, with anesthesiologist requiring `is_anesthesiologist`. For surgeon-only sections, the signer must also be the surgery's `surgeon_id` doctor or hold `medical_record.manage`.

This is enforced in a `MedicalFormSectionPolicy` on every write, sign and amend route. Vue only hides buttons.

Default role grants (changeable by admin):

| Role | Gets |
|---|---|
| admin | all |
| nurse (existing) → treated as inpatient nurse | view, fall, pain, nursing assessment, nursing notes, education.nursing, drug_sheet.administer, preop.ward, handover, safety_checklist, tracking, print |
| doctor (existing) | view, physician_assessment, drug_sheet.prescribe, education.physician, surgery_report, discharge, consent, safety_checklist, tracking, print |
| **anesthesiologist** (new) | view, anesthesia, pacu, safety_checklist, consent, drug_sheet.prescribe, tracking, print |
| **or_nurse** (new) | view, preop.or, or_nursing, handover, safety_checklist, tracking, print |
| **pacu_nurse** (new) | view, pacu, handover, tracking, print |
| **admission_office** (new) | view, index.write, consent (record patient part + scan only), tracking |
| reception | view (read-only) |
| head nurse / quality (assign manually) | manage, amend, workflow.override |

### Workflow engine (15-minute chain, approved)
- Each catalog section declares `predecessor` (section key or `episode_admission`), `offset_minutes` (default 15) and whether it is part of the workflow (consents and tracking are not).
- On the **first sign** of a section, inside one DB transaction that locks the section row: `submitted_at = signed_at = now()` (server). `workflow_timestamp = predecessor.workflow_timestamp + offset`. If the predecessor is not yet signed, use `max(signed predecessors in chain) + offset`, falling back to `episode.admitted_at + offset`, and flag `out_of_sequence = true` on the signature row.
- `available_at = predecessor.workflow_timestamp + offset`, shown as a hint only. **Nothing is ever disabled or delayed.**
- Signing out of sequence is allowed. The UI then asks for an optional note, and only users with `medical_record.workflow.override` can record a formal override (reason mandatory, stored as an `override` signature row).
- Parallel steps share a predecessor, e.g. INDEX.02 fall and FM-05 pain both follow FM-04, so they never block each other.
- **Idempotency:** the client sends an idempotency key per submit/sign. The server also treats "sign of an already-signed section with identical `data_version`" as a no-op returning the existing signature. Neither path advances `workflow_timestamp`.
- **Amendments** never change `workflow_timestamp` or the original `signed_at`. They add an `amend` signature row with reason, a new `data_version` and the full previous snapshot.
- All times come from the server. Client-sent `signed_at`/`submitted_at`/`workflow_timestamp` are ignored. They are not in any Form Request's validated data.

### Interfaces (Actions, one use case each, all transactional)
`OpenEpisodeAction(booking)` (idempotent per booking) · `CreateFormInstanceAction(episode, formCode)` (unique forms return the existing instance) · `SaveSectionDraftAction(section, data)` · `SignSectionAction(section, data, idempotencyKey)` · `AmendSectionAction(section, data, reason)` · `RecordWorkflowOverrideAction(section, reason)` · `CancelFormInstanceAction(instance, reason)` · `RecordFileTransferAction(episode, …)` · `DischargeEpisodeAction` / `CloseEpisodeAction(reason?)`. A `MedicalRecordWorkflowService` computes workflow/available timestamps. A `MedicalRecordDashboardService` builds the dashboard and timeline props. Write-through sections call existing Surgery actions/repository (not raw updates), so surgery-screen behaviour (bed release, status) stays in one place.

### Routes / UI
- Nested under the booking/patient-file area. Inertia pages:
  - episode dashboard (tab content of `booking/PatientFile`, loaded as a deferred prop with a skeleton);
  - form screen;
  - print page per form and per episode, reusing the existing print composable;
  - admin monitoring page.
- All forms are built from one schema-driven section renderer (fields defined by the catalog) on the shared `Modal`/`Badge`/`StatCard` and hospital tokens. Status badges: pending (grey), draft (amber), awaiting another department (blue), signed (green), amended (purple), cancelled (red).
- Wayfinder route functions are used for all calls.

### Activity log
Every action also calls `ActivityLogService::log()` with module `medical_record`. The signature table is the authoritative audit trail. The activity log is the cross-module feed.

## Testing Decisions

- **A good test** drives the feature only through its public HTTP routes as a real logged-in user with a role, then asserts on observable outcomes: response status (incl. 403), database rows, and Inertia props. It never calls internal services directly. The server clock is frozen and moved with `Carbon::setTestNow()`.
- **Seam 1 (main): MedicalRecord HTTP routes** (approved). PHPUnit feature tests, one file per concern:
  - **Authorization:** nurse cannot save or sign a physician/surgeon/anesthesia section (403); physician cannot write nursing sections unless granted; OR nurse can complete FM-17/21/22 but gets 403 on FM-23; a non-assigned surgeon cannot sign another surgeon's FM-18; view-only users see no write props.
  - **Data integrity:** opening an episode twice returns one row; FM-18 sign updates the existing `Surgery` row and creates no copy of `op_report`; no clinic-sheet fields are copied into section `data`; repeatable forms create sequence 1..n; a second instance of a unique form is refused or returned; a replayed sign (same idempotency key) creates one signature; each signature row keeps the right `user_id`, `user_name` and `section_id`.
  - **Workflow:** save and sign succeed immediately at `t0`; `submitted_at`/`signed_at` equal frozen `now()` even when the request carries other timestamps; chain FM-04 → INDEX.02 gives admitted + 15 → + 30; parallel siblings both get predecessor + 15 and neither blocks; re-signing does not move `workflow_timestamp`; override without the permission is 403, and without a reason is a 422.
  - **Record integrity:** two episodes (two admissions) keep separate forms; the dashboard timeline is ordered by actual `signed_at`; an amendment keeps the original snapshot and `signed_at` and requires a reason; a shared form with one of three sections signed shows "awaiting".
- **Seam 2: catalog consistency test**, modelled on `PermissionConsistencyTest`. It checks that every catalog section's write permission is seeded and translated, every predecessor key exists with no cycles, every responsibility is a valid enum case, and unique forms are not marked repeatable.
- **Prior art:** `tests/Feature/Clinic/InitialAssessmentTest` (role + permission setup, booking factory-style creation), `tests/Feature/Clinic/MedicalExaminationTest` (draft/finalize), `tests/Feature/Surgery/SurgeryReportCompletesBedTest` (surgery write-through side effects), `tests/Feature/Permissions/*` (consistency/translation).
- The tests run on SQLite. The InnoDB requirement is checked by migration review, not tests.

## Out of Scope

- Replacing or restructuring ClinicSheet, MedicalExamination or the Surgery screens. They keep working unchanged. Only the FM-18/19 write-through reuses Surgery actions.
- A Patient model or patients table.
- Electronic *patient* signatures (signature pads). Patient-signed forms (FM-23/24/25) store the signer's details plus a scanned paper.
- Bed/ward management, nurse staffing, and medication stock deduction from the drug sheet (no link to Inventory).
- Automatic reminders/notifications for overdue steps. The monitoring page is enough for now.
- Outpatient (clinic-only) visits. Episodes exist only for surgery/LASIK/laser bookings.
- Migrating historical paper files or back-filling episodes for past bookings.
- Changing the official forms' wording or clinical content. Any field not in the PDF needs medical approval first.

## Further Notes

### Business-rule conflicts and open questions (for the document owner)
1. **Form codes disagree between index and footers.** The index (INDEX.01) lists **26** forms and gives *File tracking* code **NIC-MR-FM-26**, with no SSI form. The footers print the SSI surveillance form as **NIC-MR-FM-26** and file tracking as **NIC-MR-FM-27**. The catalog will use the **footer codes** provisionally and keep both values visible. The owner must confirm.
2. **Forms 2 and 3 use `NIC-INDEX.02/.03`** instead of the `NIC-MR-FM-` series, which looks like a template error. Kept as printed until confirmed.
3. **NIC-INDEX.03 has no data fields.** It is a pain-scale reference (NRS / Wong-Baker / FLACC), and actual pain scores are recorded in FM-05. Confirm it is a reference page, not a form to fill.
4. **FM-11 receiving side** lists «تمريض القسم الداخلي + طبيب التخدير/تمريض الإفاقة» in the index, but the form's signature block says *OR nursing* receives. Who signs as receiver: OR nurse, anesthesiologist or PACU nurse?
5. **FM-26 (SSI)** has no responsible department in its footer. Who owns it: infection-control nurse, surgeon, or quality?
6. **Fall risk appears twice.** INDEX.02 has high-risk categories plus preventive measures; FM-05 has the Modified Morse score with reassessments. Is INDEX.02 completed for every patient, or only when Morse ≥ 25?
7. **15-minute rule source.** FM-09 says initial nursing assessment is due "within the first quarter-hour" and pain/fall "15 minutes after admission" (anchored to admission). The user approved the **chained** rule (predecessor + 15 min, first step anchored to admission). For the first two steps both readings give the same result; they diverge afterwards. Recorded here so quality can confirm.
8. **The episode's admission time** needs a source. Bookings have only `visit_date`/`visit_time`. Proposal: `admitted_at` is set by the admission office when opening the episode (server time, editable only with `manage` plus a reason).
9. **The existing `nurse` role** cannot tell inpatient from OR/PACU nurses. New roles are proposed. HR `Employee.dept`/`position` could also be used, but it is free text today.
10. **FM-25** was not read field-by-field (it was assumed to mirror FM-24). Verify before building it.

### Implementation phases
1. Analysis & catalog sign-off (this spec + answers to the questions above).
2. Module skeleton: episodes, instances, sections, signatures, tracking tables; catalog; permissions + roles migration; policy; dashboard tab (read-only).
3. Save/sign/amend/override actions + workflow service, idempotency (the core, test-heavy).
4. Nursing forms: INDEX.02, FM-04, FM-05, FM-06, FM-09 nursing part.
5. Physician & medication: FM-07, FM-08, FM-09 physician part.
6. Peri-operative: FM-10–FM-17, FM-21, FM-22 (multi-signature forms).
7. Surgeon & closure: FM-18 (Surgery write-through), FM-19, FM-20, consents FM-23–25, tracking FM-27, SSI FM-26 (once owner confirmed); discharge/close.
8. Print layouts (per form + whole file), monitoring page.

Each phase must pass the existing suite. Migrations are written but **not run on production**; deployment needs `php artisan migrate`, then `npm run build` on the server. No production data is touched; no episodes are back-filled.
