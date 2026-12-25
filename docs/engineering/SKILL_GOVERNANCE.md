# Skill Governance
Canonical skills live in .agents/skills/<name>/SKILL.md with name+description
frontmatter. Discover from trusted sources, assess fully, owner approval for
executable content, version by git, deprecate explicitly. Agent-specific
files are thin adapters to canonical instructions, never conflicting rules.

## Pinned external skills (copied 2026-12-25, MIT)
- `security-audit` — source https://github.com/cloudflare/security-audit-skill
  (official Cloudflare), copied 2026-12-25. Upstream commit not recorded at
  copy time; local SKILL.md sha256 recorded in SECURITY_AUDIT_2026-12-25.md.
  Update = re-copy from upstream, review diff/scripts, update this pin.
- `web-design-guidelines` — source https://github.com/vercel-labs/agent-skills
  (official Vercel), copied 2026-12-25, same update rule.
