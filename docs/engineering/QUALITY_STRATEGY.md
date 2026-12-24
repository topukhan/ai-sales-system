# Quality Strategy
Layers: unit, integration, architecture/contract, security (incl. cross-tenant
denial), golden cases (facts present/absent, never exact AI text), AI evals.
Evidence required for every completion claim. Preserve golden cases; never
edit them merely to make a change pass. Validator + CI guard governance.

## Golden baseline (protected)
eval/test-cases.json, run: `python3 eval/run_eval.py`. Six cases: price in
stock, out of stock, not-in-catalog (no invented price), and three greeting/
language behaviour cases. Without a provider key these run deterministically
on keyword fallback; with a live model they are fact assertions, not exact
text. Known gaps: no order-flow, tenancy, channel, or security cases yet.
Weakening an assertion to pass is prohibited; changes need owner-visible reason.

## Validator scope (honest boundaries)
validate.py proves structure only: required files, skill metadata, state
fields, internal links. It does NOT prove document quality, skill
effectiveness, architectural consistency, or production safety. Semantic
review stays independent.
