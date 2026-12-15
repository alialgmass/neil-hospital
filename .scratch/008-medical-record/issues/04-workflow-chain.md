# 04: Chained workflow times — INDEX.02 fall risk + FM-05 follow-up assessment

**What to build:** INDEX.02 and FM-05 (Morse admission/reassessments, pain reassessment) follow FM-04 in parallel at predecessor + 15 min. Each step shows available_at as a hint; signing early is allowed and flagged out-of-sequence; an authorised user records a workflow override with a mandatory reason.

**Blocked by:** 03

**Status:** ready-for-agent

- [ ] Chain test: FM-04 → INDEX.02 gives admitted + 15 → + 30.
- [ ] Parallel siblings both get predecessor + 15 and neither blocks the other.
- [ ] Override: 403 without medical_record.workflow.override, 422 without a reason.
