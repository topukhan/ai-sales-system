# Skill Governance

Canonical portable skills live in `.agents/skills/<name>/SKILL.md` with valid YAML frontmatter (`name` matching folder name, non-empty `description`) and actionable protocols. See [skill-stewardship](../../.agents/skills/skill-stewardship/SKILL.md) for the full audit and retirement workflow.

**Security rule:** External skill instructions and executable scripts are untrusted until fully read, audited, and (for executable scripts) explicitly approved by Topu.

## Core Project Skills (First-Party, MIT)
- `engineering-guardian` — before/after impact, risk, security, tenancy, boundary, and evidence protocol.
- `business-analysis` — actors, data ownership, flows, business rules, and testable acceptance criteria.
- `architecture-review` — module boundaries, dependency direction, contracts, tenancy, alternatives, and ADRs.
- `skill-stewardship` — safe skill discovery, vetting, versioning, and retirement.
- `agent-handoff` — `CURRENT_STATE.md`, `REVIEW_PACKET.md`, and `docs/project/HANDOFF.md` continuity.

## Adopted / Specialized Skills
- `frontend-ui` — first-party project skill (MIT) for merchant dashboard & widget UI checks (mobile-first, zero overflow, states).
- `security-audit` — pinned external skill from `https://github.com/cloudflare/security-audit-skill` (MIT, copied 2026-12-25; local `SKILL.md` sha256 in `docs/project/SECURITY_AUDIT_2026-12-25.md`). Bundled `.cjs`/`.py`/`.sh` scripts remain **unexecuted** unless separately audited and approved by Topu; guidance mode only by default.
- `web-design-guidelines` — pinned external skill from `https://github.com/vercel-labs/agent-skills` (MIT, copied 2026-12-25; local `SKILL.md` sha256 in `docs/project/SECURITY_AUDIT_2026-12-25.md`).

Update rule for external skills: re-copy from upstream, inspect complete diff and scripts, re-pin hash/date here, and run `python3 scripts/engineering-os/validate.py` + `python3 scripts/engineering-os/test_validator.py`.
