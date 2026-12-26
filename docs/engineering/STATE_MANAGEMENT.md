# State Management

- [CURRENT_STATE.md](../../CURRENT_STATE.md) is the **single authoritative execution snapshot** for this repository. (`docs/project/PROJECT_STATE.md` was retired on 2026-12-26 per ADR 0005 to eliminate duplicate/contradictory state files.)
- [docs/project/HANDOFF.md](../project/HANDOFF.md) records the latest session handoff summary and cannot override `CURRENT_STATE.md`.
- [REVIEW_PACKET.md](../../REVIEW_PACKET.md) holds the active task's independent review context and cannot override `INTENT.md` or `CURRENT_STATE.md`.
- **Never conflate three distinct truths:**
  1. **Repository state** (branches, commits, tags, files on disk)
  2. **Runtime / deployed state** (what is actually running on staging/production)
  3. **Project state** (milestone progress, blockers, verified acceptance criteria)
- Always update `CURRENT_STATE.md` in the same change that modifies reality, backed by executed evidence — never mark planned work completed.
