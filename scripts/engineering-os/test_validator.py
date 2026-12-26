#!/usr/bin/env python3
"""Tests for scripts/engineering-os/validate.py (valid repo passes; malformed fixtures fail)."""
import pathlib
import shutil
import subprocess
import sys
import tempfile
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[2]
VALIDATOR = ROOT / "scripts" / "engineering-os" / "validate.py"


def run_validator(target: pathlib.Path) -> subprocess.CompletedProcess[str]:
    return subprocess.run(
        [sys.executable, str(VALIDATOR), "--root", str(target)],
        capture_output=True,
        text=True,
        check=False,
    )


def copy_governance_skeleton(dest: pathlib.Path) -> None:
    """Copy only the governance files/folders needed to form a valid fixture."""
    for rel in [
        "AGENTS.md",
        "INTENT.md",
        "CURRENT_STATE.md",
        "REVIEW_PACKET.md",
        "README.md",
        "LICENSE",
        "CONTRIBUTING.md",
        "SECURITY.md",
    ]:
        shutil.copy2(ROOT / rel, dest / rel)
    for rel_dir in [".github", ".agents/skills", "docs", "platform"]:
        src = ROOT / rel_dir
        if rel_dir == "platform":
            (dest / "platform").mkdir(parents=True, exist_ok=True)
            shutil.copy2(src / "README.md", dest / "platform" / "README.md")
        else:
            shutil.copytree(src, dest / rel_dir)


class ValidatorFixtureTests(unittest.TestCase):
    def test_valid_repository_passes(self) -> None:
        result = run_validator(ROOT)
        self.assertEqual(result.returncode, 0, msg=result.stdout + result.stderr)
        self.assertIn("Engineering OS validation OK", result.stdout)

    def test_missing_intent_md_fails(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            fixture = pathlib.Path(tmp) / "repo"
            fixture.mkdir()
            copy_governance_skeleton(fixture)
            (fixture / "INTENT.md").unlink()
            result = run_validator(fixture)
            self.assertNotEqual(result.returncode, 0)
            self.assertIn("missing required file: INTENT.md", result.stdout)

    def test_malformed_skill_frontmatter_fails(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            fixture = pathlib.Path(tmp) / "repo"
            fixture.mkdir()
            copy_governance_skeleton(fixture)
            skill = fixture / ".agents" / "skills" / "engineering-guardian" / "SKILL.md"
            skill.write_text("---\nname: wrong-name\ndescription: broken\n---\nBody text " * 20, encoding="utf-8")
            result = run_validator(fixture)
            self.assertNotEqual(result.returncode, 0)
            self.assertIn("frontmatter name mismatch", result.stdout)

    def test_missing_current_state_section_fails(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            fixture = pathlib.Path(tmp) / "repo"
            fixture.mkdir()
            copy_governance_skeleton(fixture)
            (fixture / "CURRENT_STATE.md").write_text("# Current State\nIncomplete\n", encoding="utf-8")
            result = run_validator(fixture)
            self.assertNotEqual(result.returncode, 0)
            self.assertIn("CURRENT_STATE.md missing required section/field", result.stdout)

    def test_broken_internal_link_fails(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            fixture = pathlib.Path(tmp) / "repo"
            fixture.mkdir()
            copy_governance_skeleton(fixture)
            (fixture / "docs" / "project" / "BROKEN_TEST.md").write_text(
                "Broken link: [missing](does-not-exist.md)\n", encoding="utf-8"
            )
            result = run_validator(fixture)
            self.assertNotEqual(result.returncode, 0)
            self.assertIn("broken link in docs/project/BROKEN_TEST.md", result.stdout)

    def test_retired_project_state_reintroduced_fails(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            fixture = pathlib.Path(tmp) / "repo"
            fixture.mkdir()
            copy_governance_skeleton(fixture)
            (fixture / "docs" / "project" / "PROJECT_STATE.md").write_text("# Duplicate\n", encoding="utf-8")
            result = run_validator(fixture)
            self.assertNotEqual(result.returncode, 0)
            self.assertIn("retired file must not exist", result.stdout)


if __name__ == "__main__":
    unittest.main(verbosity=2)
