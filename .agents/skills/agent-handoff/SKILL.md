---
name: agent-handoff
description: Update persistent repository state, review packet, and handoff log before ending any session so a fresh agent can continue accurately without conversation history.
---

# Agent Handoff

Use this skill before ending any work session, pausing at a review gate, or switching agents/models. Chat history is temporary; the repository is the authoritative memory.

## Handoff Protocol
1. **Update `CURRENT_STATE.md` (single source of truth):**
   - Current milestone, current phase, active branch, and last verified commit
   - Completed work (with exact commit hashes and executed test/check evidence)
   - Active work and remaining pending work (never mark planned work completed)
   - Explicit blockers and updated top risks
   - Separate **Repository state**, **Runtime/deployed state**, and **Project state**
   - Clear, concrete **Next action**
2. **Update `REVIEW_PACKET.md` (when awaiting review or crossing a milestone):**
   - Ensure all 12 sections (`Objective` through `Required Approvals`) are current and self-contained so Reviewer or a fresh agent needs zero chat history.
   - Separate evidence explicitly: `Implemented`, `Tests written`, `Tests executed`, `Tests passed`, `Tests failed`, `Not tested`, `Independently reviewed`, `Not independently reviewed`, `UI changes`, `Deployed`.
3. **Append concise dated entry to `docs/project/HANDOFF.md`:**
   - Date in `YYYY-MM-DD (Asia/Dhaka)`, branch/commit hashes, what changed vs untouched, exact verification results, and open questions/next step.
   - Keep `HANDOFF.md` subordinate to `CURRENT_STATE.md`.
4. **Verify repository hygiene before finishing:**
   - Confirm `git status` is clean (or explicitly document any intentional uncommitted work).
   - Confirm all commits are authored and committed solely as `topukhan <topukhan735@gmail.com>` with no co-author trailers.
   - Run `python3 scripts/engineering-os/validate.py` and `python3 scripts/engineering-os/test_validator.py`.
   - Report commit messages, commit hashes, and explicit `UI changes: Yes / No` to Topu after pushing.
