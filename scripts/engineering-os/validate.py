#!/usr/bin/env python3
"""Validate Engineering OS structure. Stdlib only. Exit 1 on any error."""
import argparse
import pathlib
import re
import sys

REQUIRED_FILES = [
    "AGENTS.md",
    "INTENT.md",
    "CURRENT_STATE.md",
    "REVIEW_PACKET.md",
    "README.md",
    "LICENSE",
    "CONTRIBUTING.md",
    "SECURITY.md",
    ".github/PULL_REQUEST_TEMPLATE.md",
    ".github/workflows/engineering-os.yml",
    ".github/workflows/ci.yml",
    "docs/product/PRODUCT_VISION.md",
    "docs/product/BUSINESS_MODEL.md",
    "docs/product/BUSINESS_RULES.md",
    "docs/product/TENANCY_AND_ROLES.md",
    "docs/product/CHANNEL_SCOPE.md",
    "docs/engineering/ENGINEERING_PRINCIPLES.md",
    "docs/engineering/AGENT_WORKFLOW.md",
    "docs/engineering/DECISION_POLICY.md",
    "docs/engineering/CHANGE_RISK_POLICY.md",
    "docs/engineering/STATE_MANAGEMENT.md",
    "docs/engineering/SKILL_GOVERNANCE.md",
    "docs/engineering/QUALITY_STRATEGY.md",
    "docs/engineering/SECURITY_BASELINE.md",
    "docs/engineering/research/LARAVEL_ECOSYSTEM.md",
    "docs/engineering/research/NUNO_MADURO_PRACTICES.md",
    "docs/architecture/README.md",
    "docs/project/ROADMAP.md",
    "docs/project/RISKS.md",
    "docs/project/HANDOFF.md",
    "docs/project/SALVAGE_INVENTORY.md",
    "docs/decisions/README.md",
    "docs/decisions/0001-engineering-os.md",
    "docs/decisions/0005-scratch-rebuild-and-m0-os.md",
    "docs/templates/ADR_TEMPLATE.md",
    "docs/templates/FEATURE_BRIEF_TEMPLATE.md",
    "docs/templates/HANDOFF_TEMPLATE.md",
    "docs/templates/RISK_ASSESSMENT_TEMPLATE.md",
    "docs/templates/REVIEW_PACKET_TEMPLATE.md",
    "docs/operations/DEPLOYMENT_RUNBOOK.md",
    "docs/operations/BACKUP_AND_RECOVERY.md",
]

RETIRED_FILES = [
    "docs/project/PROJECT_STATE.md",
]

CORE_SKILLS = [
    "engineering-guardian",
    "business-analysis",
    "architecture-review",
    "skill-stewardship",
    "agent-handoff",
]

CURRENT_STATE_FIELDS = [
    "Current milestone",
    "Current phase",
    "Completed Work",
    "Active Work",
    "Pending Work",
    "Blockers",
    "Known Risks",
    "Last verified commit",
    "Verification Evidence",
    "Next Action",
]

INTENT_SECTIONS = [
    "Product",
    "Target Users",
    "Business Goals",
    "First-Release Scope",
    "Non-Goals",
    "Locked Architectural Direction",
    "Open Business Decisions",
]

REVIEW_PACKET_SECTIONS = [
    "Objective",
    "Business Context",
    "Requirements",
    "Proposed Changes",
    "Affected Modules",
    "Architectural Implications",
    "Risks",
    "Research References",
    "Test Strategy",
    "Implementation Evidence",
    "Open Questions",
    "Required Approvals",
]


def validate_repo(root: pathlib.Path) -> list[str]:
    errors: list[str] = []

    for rel in REQUIRED_FILES:
        if not (root / rel).is_file():
            errors.append(f"missing required file: {rel}")

    for rel in RETIRED_FILES:
        if (root / rel).exists():
            errors.append(f"retired file must not exist (use CURRENT_STATE.md): {rel}")

    skills_root = root / ".agents" / "skills"
    discovered = (
        sorted(p.name for p in skills_root.iterdir() if p.is_dir())
        if skills_root.is_dir()
        else []
    )
    for name in sorted(set(CORE_SKILLS) | set(discovered)):
        p = skills_root / name / "SKILL.md"
        if not p.is_file():
            errors.append(f"missing skill: {name}")
            continue
        text = p.read_text(encoding="utf-8")
        m = re.match(r"^---\n(.*?)\n---\n(.*)$", text, re.S)
        if not m:
            errors.append(f"skill {name}: missing YAML frontmatter")
            continue
        fm, body = m.group(1), m.group(2).strip()
        if not re.search(rf"^name:\s*{re.escape(name)}\s*$", fm, re.M):
            errors.append(f"skill {name}: frontmatter name mismatch")
        if not re.search(r"^description:\s*\S", fm, re.M):
            errors.append(f"skill {name}: missing description")
        if len(body) < 80:
            errors.append(f"skill {name}: body too short to be actionable")

    for filename, fields in [
        ("CURRENT_STATE.md", CURRENT_STATE_FIELDS),
        ("INTENT.md", INTENT_SECTIONS),
        ("REVIEW_PACKET.md", REVIEW_PACKET_SECTIONS),
    ]:
        path = root / filename
        if path.is_file():
            text = path.read_text(encoding="utf-8")
            for field in fields:
                if field not in text:
                    errors.append(f"{filename} missing required section/field: {field}")

    for md in root.rglob("*.md"):
        if {".git", "vendor", "node_modules"} & set(md.parts):
            continue
        content = md.read_text(encoding="utf-8")
        for target in re.findall(r"\[[^\]]*\]\(([^)]+)\)", content):
            target = target.split("#")[0].strip()
            if not target or "://" in target or target.startswith(("mailto:", "#")):
                continue
            if not (md.parent / target).resolve().exists():
                errors.append(f"broken link in {md.relative_to(root)}: {target}")

    return errors


def main() -> int:
    parser = argparse.ArgumentParser(description="Validate Engineering OS structure.")
    parser.add_argument(
        "--root",
        type=pathlib.Path,
        default=pathlib.Path(__file__).resolve().parents[2],
        help="Repository root directory to validate.",
    )
    args = parser.parse_args()
    root = args.root.resolve()
    errors = validate_repo(root)
    if errors:
        print("Engineering OS validation FAILED:")
        for e in errors:
            print(" -", e)
        return 1
    skills_dir = root / ".agents" / "skills"
    skill_count = sum(1 for p in skills_dir.iterdir() if p.is_dir()) if skills_dir.is_dir() else 0
    print(f"Engineering OS validation OK ({len(REQUIRED_FILES)} required files, {skill_count} skills)")
    return 0


if __name__ == "__main__":
    sys.exit(main())
