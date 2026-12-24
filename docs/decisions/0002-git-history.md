# ADR 0002 — Git history may restart from zero
Context: local master (41 commits, no remote) diverged from GitHub main
(fresh 2-commit snapshot). Decision (Topu, 2026-12-25): history preservation
is not required; starting from zero is acceptable. Constraints: do not
accidentally overwrite the GitHub remote, production must not depend on
removed files, prototype source/runtime data are not discarded with history.
Canonical publish base is decided when M0 is pushed. Revisit: at publish.
