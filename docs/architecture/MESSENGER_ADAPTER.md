# Messenger Adapter — design (no code yet)

Status: DESIGN ONLY. No Messenger code exists; building starts only after
Topu provides own Meta test assets (Facebook Page + app) and approves the
node. WhatsApp later reuses the same contract (AGENTS.md rule 4: channels
are adapters over one shared sales domain, never separate systems).

## Boundary
The adapter translates Messenger events into the existing domain contract
(Conversation/Message/Order, tenant-bound) and domain replies back into
Send API calls. No sales rules, pricing, or order logic in the adapter.
AI proposes, application authorizes — same invariant as website widget.

## Tenant resolution (trusted, server-side)
- Merchant connects a Facebook Page; store mapping
  `page_id → tenant_id` (+ page access token, encrypted at rest, env/vault
  discipline — never repo/chat/logs).
- Inbound webhook: tenant resolved ONLY from the verified `page_id` in
  the payload matched against stored mappings. Client-supplied tenant
  identifiers are never trusted (same rule as widget public_id).
- Unknown/unmapped page_id: acknowledge 200, drop, audit-log the event
  type only (no payload secrets), no reply.

## Webhook verification
- GET handshake: `hub.mode=subscribe` + `hub.verify_token` must equal the
  server-side verify token (env), echo `hub.challenge`; else 403.
- POST: verify `X-Hub-Signature-256` HMAC-SHA256 of the raw body with the
  app secret (env), constant-time compare (`hash_equals`). Invalid
  signature → 403, no processing, no detail leaked.
- Raw body must be read before JSON parsing (signature is over raw bytes).
- Respond 200 fast; process asynchronously (queue) so Meta retries do not
  pile up. Webhook endpoint rate-limited like other public endpoints.

## Idempotency / dedup
- Meta delivers at-least-once and retries. Dedup key: Messenger message
  id (`mid`) — unique index per tenant+channel+mid; duplicate delivery
  returns existing result, creates no second message/AI call/order.
- Same transactional firstOrCreate pattern as widget `client_message_id`.
- Echoes (`is_echo`) and delivery/read receipts: recorded as delivery
  state only, never treated as customer messages.
- Order creation keeps its own business-action idempotency key;
  a repeated "confirm" message must not create a second order.

## Conversation mapping
- One domain Conversation per (tenant, page_id, PSID); PSID stored as
  channel identity, never exposed to other tenants or in public schemas.
- Message roles map to existing visitor/assistant/merchant; merchant
  manual reply from inbox sends via Send API and is distinguishable.
- Closed conversation: new inbound message opens a new conversation
  (visitor cannot reopen closed — same rule as widget, security audit).

## 24-hour window + policy
- Standard messaging window: reply freely within 24h of the customer's
  last message. Outside it: only allowed message tags / sponsored or
  human-agent flows per current Meta policy — verify policy at build
  time, do not assume. Default: queue for merchant, send nothing that
  violates policy.
- No promotional blasts in v1. Greeting rule stands: Wa alaikum assalam
  only if the customer said salam.

## Failure handling
- Send API failure: message persisted with failed delivery state,
  retry with backoff, merchant inbox shows failure (no silent loss).
- AI provider failure: customer message persisted, merchant notified via
  inbox, exactly one reply after recovery (widget pattern).
- Token invalid/expired (page token revoked): mark channel connection
  unhealthy, surface in dashboard, stop retrying, audit event.

## Security checklist (build gate)
- App secret + page tokens: env/encrypted DB only, rotation documented.
- Signature verification tested (valid, invalid, missing, replayed body).
- Cross-tenant tests: page A event cannot read/write tenant B data.
- Prompt injection: catalog grounding identical to widget; AI cannot
  invent price/discount or confirm orders.
- Audit log: connection changes, sends, failures — no tokens/payloads.
- Rate limits: webhook + send paths bounded per page/tenant.

## Open owner decisions
1. Own Meta test Page + app creation (Topu's account action).
2. Page connection UX: manual token paste vs Facebook Login flow.
3. Outside-24h behavior: silent queue vs human-agent tag.
4. Whether Messenger launches before or after production cutover.
