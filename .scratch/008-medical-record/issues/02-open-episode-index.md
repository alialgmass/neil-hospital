# 02: Tracer — open a medical-record episode and show the file index

**What to build:** An admission-office user opens a medical-record episode for a surgery/LASIK/laser booking. The patient file's «الملف الطبي» tab lists the episode and every catalog form (NIC-INDEX.01 view) as pending. Includes the episode and form-instance tables, the form catalog (all 27 forms, metadata only), the view/manage/index.write permissions, and the new roles (anesthesiologist, or_nurse, pacu_nurse, admission_office) via a data migration and the seeder, with translations.

**Blocked by:** 01

**Status:** done

- [x] Opening an episode twice for one booking returns the same episode (unique per booking).
- [x] Clinic-only bookings cannot open an episode.
- [x] A user without the permission gets 403; a viewer sees the tab read-only.
- [x] Catalog consistency test: every section's permission is seeded and translated; predecessors exist and are acyclic; unique forms are not repeatable.
