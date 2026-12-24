# M1 vertical slice acceptance
One merchant -> website widget -> conversation -> AI response, verified:
merchant auth+tenant isolation denial test; widget install token resolves
tenant; catalog-grounded reply (no invented price/stock); duplicate message
does not duplicate reply/order; conversation lifecycle transitions; audit
record; fresh/reload/error paths; production backup+rollback before cutover.
Status words separate; Done only on Topu verification.
Reviewer additions: async job cross-tenant denial, DB backup restore demo in
isolated env, widget unauthorized origin/malformed rejection, AI provider
failure recovery without lost message/duplicate reply, transactional
idempotency (message uniqueness separate from order idempotency), composite
FKs where appropriate, widget public id + server mapping, no secrets in widget.
Production isolation: separate dir/env/service/port/health/nginx plan, tested
rollback; scaffold ready != deploy.
