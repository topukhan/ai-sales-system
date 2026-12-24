# Architecture

Diagram: "AI Sales System Flow Dec 2026.drawio" (Topu Google Drive).
Flow: Customer -> Channel Adapter -> Validator -> AI Core -> Reply | Order Tool -> Log + Eval.
Catalog adapter feeds AI Core in contract format. Provider is a plug (config).
Decisions log: add dated entries here when Topu decides.

- 2026-12-23: contracts first; fake slice; validator layer (fixed skeleton, config rules).

## Plan (Topu, 2026-12-23): finish initial flow first, then review
Build the full initial flow end to end (through order processing) in the
normal way first. Then reviewer reviews point by point; fix/change each
place understanding why. Face issues first, then fix — improvement
before the initial flow exists teaches nothing.
