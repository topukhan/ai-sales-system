# ADR 0002 — Git history may restart from zero (SUPERSEDED)

> **Status:** Superseded on 2026-12-26 by [ADR 0005 — Scratch Rebuild & M0 Engineering OS](0005-scratch-rebuild-and-m0-os.md). Full Git history is now preserved under tag `archive/pre-rebuild-v1`; history rewrite and force-push are prohibited.

Context: local master (41 commits, no remote) diverged from GitHub main
(fresh 2-commit snapshot). Decision (Topu, 2026-12-25): history preservation
is not required; starting from zero is acceptable. Constraints: do not
accidentally overwrite the GitHub remote, production must not depend on
removed files, prototype source/runtime data are not discarded with history.
Canonical publish base is decided when M0 is pushed. Revisit: at publish.
