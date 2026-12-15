# 05: Amendments

**What to build:** A signer (or a user with medical_record.amend) amends a signed section with a mandatory reason. The original snapshot and signed_at are kept, a new data version is recorded, old vs new values show in the history, and workflow_timestamp never changes.

**Blocked by:** 03

**Status:** ready-for-agent

- [ ] Amend without a reason → 422; without permission → 403.
- [ ] The original snapshot is retrievable after amendment.
