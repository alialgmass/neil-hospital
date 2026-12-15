# 10: Tracer for shared forms — FM-16 surgical safety checklist

**What to build:** Sign-in (ward nurse, OR nurse), time-out and sign-out (surgeon, anesthesiologist, circulating nurse) are separate sections each signed by its own role. Surgeon/anesthesiologist come from the linked Doctor (is_anesthesiologist); surgeon parts only by the case's surgeon or a manager. The form shows awaiting until all are signed.

**Blocked by:** 03

**Status:** ready-for-agent

- [ ] Another surgeon is refused on the surgeon sections.
- [ ] A non-anesthesiologist doctor is refused on anesthesia sections.
- [ ] Form completes only when every required section is signed.
