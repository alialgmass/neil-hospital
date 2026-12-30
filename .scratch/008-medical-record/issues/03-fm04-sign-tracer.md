# 03: Tracer — fill and sign FM-04 initial nursing assessment

**What to build:** An inpatient nurse opens FM-04 for an episode, saves a draft and signs it immediately. The server records submitted_at/signed_at and computes workflow_timestamp = admitted_at + 15 min. Includes the sections and signatures tables, idempotent signing, a policy combining write permission + responsibility, a schema-driven form screen (read-only for others), and activity-log entries.

**Blocked by:** 02

**Status:** done

- [x] Save then sign succeed with no delay; times come from the server, never the request.
- [x] Replaying a sign (same idempotency key or same data version) creates no second signature and does not move workflow_timestamp.
- [x] A physician/OR nurse gets 403 on FM-04 save and sign.
- [x] Signed sections are locked against plain saves.
