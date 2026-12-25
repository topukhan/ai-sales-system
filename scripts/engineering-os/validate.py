#!/usr/bin/env python3
"""Validate Engineering OS structure. Stdlib only. Exit 1 on any error."""
import pathlib, re, sys
ROOT = pathlib.Path(__file__).resolve().parents[2]
REQUIRED = ["AGENTS.md","README.md","LICENSE","CONTRIBUTING.md","SECURITY.md",
 ".github/PULL_REQUEST_TEMPLATE.md",".github/workflows/ci.yml",
 "docs/product/PRODUCT_VISION.md","docs/product/BUSINESS_MODEL.md",
 "docs/product/BUSINESS_RULES.md","docs/product/TENANCY_AND_ROLES.md",
 "docs/product/CHANNEL_SCOPE.md","docs/engineering/ENGINEERING_PRINCIPLES.md",
 "docs/engineering/AGENT_WORKFLOW.md","docs/engineering/DECISION_POLICY.md",
 "docs/engineering/CHANGE_RISK_POLICY.md","docs/engineering/STATE_MANAGEMENT.md",
 "docs/engineering/SKILL_GOVERNANCE.md","docs/engineering/QUALITY_STRATEGY.md",
 "docs/engineering/SECURITY_BASELINE.md","docs/architecture/README.md",
 "docs/project/PROJECT_STATE.md","docs/project/ROADMAP.md","docs/project/RISKS.md",
 "docs/project/HANDOFF.md","docs/decisions/README.md",
 "docs/decisions/0001-engineering-os.md","docs/templates/ADR_TEMPLATE.md",
 "docs/templates/FEATURE_BRIEF_TEMPLATE.md","docs/templates/HANDOFF_TEMPLATE.md",
 "docs/templates/RISK_ASSESSMENT_TEMPLATE.md",
 "docs/operations/DEPLOYMENT_RUNBOOK.md","docs/operations/BACKUP_AND_RECOVERY.md"]
SKILLS = ["engineering-guardian","business-analysis","architecture-review",
          "skill-stewardship","agent-handoff","frontend-ui","security-audit","web-design-guidelines"]
STATE_FIELDS = ["Current milestone","Active work","Completed work","Pending work",
 "Blockers","Known risks","Last verified commit","Next recommended action"]
errors = []
for rel in REQUIRED:
    if not (ROOT/rel).is_file(): errors.append(f"missing required file: {rel}")
for name in SKILLS:
    p = ROOT/".agents/skills"/name/"SKILL.md"
    if not p.is_file():
        errors.append(f"missing skill: {name}"); continue
    text = p.read_text(encoding="utf-8")
    m = re.match(r"---\n(.*?)\n---", text, re.S)
    if not m: errors.append(f"skill {name}: missing frontmatter"); continue
    fm = m.group(1)
    if not re.search(rf"^name:\s*{re.escape(name)}\s*$", fm, re.M):
        errors.append(f"skill {name}: frontmatter name mismatch")
    if not re.search(r"^description:\s*\S", fm, re.M):
        errors.append(f"skill {name}: missing description")
state = ROOT/"docs/project/PROJECT_STATE.md"
if state.is_file():
    text = state.read_text(encoding="utf-8")
    for field in STATE_FIELDS:
        if field not in text: errors.append(f"PROJECT_STATE missing field: {field}")
for md in ROOT.rglob("*.md"):
    if {".git","vendor","node_modules"} & set(md.parts): continue
    for target in re.findall(r"\[[^\]]*\]\(([^)]+)\)", md.read_text(encoding="utf-8")):
        target = target.split("#")[0].strip()
        if not target or "://" in target or target.startswith(("mailto:","#")): continue
        if not (md.parent/target).resolve().exists():
            errors.append(f"broken link in {md.relative_to(ROOT)}: {target}")
if errors:
    print("Engineering OS validation FAILED:")
    [print(" -", e) for e in errors]; sys.exit(1)
print(f"Engineering OS validation OK ({len(REQUIRED)} docs, {len(SKILLS)} skills)")
