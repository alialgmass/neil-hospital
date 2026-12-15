# 18: FM-27 file tracking

**What to build:** Anyone with medical_record.tracking.write appends a custody row (time, from, to, deliverer, receiver, page count, notes). Rows are never edited.

**Blocked by:** 02

**Status:** ready-for-agent

- [ ] Rows are append-only; time comes from the server.
