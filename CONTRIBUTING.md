# Contributing

Read [AGENTS.md](AGENTS.md) first. Small logical commits, one concern each.
Every change: state intended outcome, acceptance criteria, tests run, and
status (Implemented/Tested/Verified/Deployed) separately. Update project
state when status changes. Business/pricing/high-risk changes need owner
approval before implementation. Never commit secrets or customer data.

## Branches

| Branch | Holds | Starts from | Goes into |
|---|---|---|---|
| `main` | Released work | — | — |
| `v2` | v2 work the Reviewer approved | `88ef574` + approved R0 | `main`, only with Topu's approval |
| `r<N>/<topic>` | One roadmap node, e.g. `r1/foundation` | `v2` | `v2`, after Reviewer approval |
| `fix/<topic>` | One bug fix | the branch it fixes | the same branch |
| `docs/<topic>` | Documents only | `v2` | `v2` |

Names: lowercase, words joined by `-`, two to four words, saying **what** the work is. No agent names, dates or random codes.

Planned: `r1/foundation`, `r2/messenger-delivery`, `r3/ai-catalog`, `r4/chat-orders`, `r5/website-widget`, `r6/whatsapp`, `r7/catalog-sync`, `r8/release-gate`.

One node, one branch. After approval, fast-forward `v2` to it (a pull request is needed only for `main`), then delete the branch. Never delete a branch that is not merged yet.
