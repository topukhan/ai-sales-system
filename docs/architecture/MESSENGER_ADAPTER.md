# Messenger Adapter

> **Historical (v1/M2).** v2 sends and receives differently. Current: [ADR 0010](../decisions/0010-sales-turn-tools-and-order-authority.md), [ADR 0011](../decisions/0011-reliable-inbound-and-outbound-messages.md), [R4_PLAN](../project/R4_PLAN.md).


Status: IMPLEMENTED + TESTED locally 2026-12-25 (not deployed, no real
secrets, Graph send faked in tests). WhatsApp later reuses the same contract
(AGENTS.md rule 4: channels are adapters over one shared sales domain, never
separate systems).

## Implemented v1
- `GET/POST /api/messenger/webhook`: verify-token handshake from env;
  `X-Hub-Signature-256` HMAC-SHA256 over raw body with env app secret,
  constant-time compare, invalid/missing -> 403 no writes; rate-limited
  300/min/IP (env-tunable); CSRF-exempt like widget API.
- `messenger_pages` mapping `page_id -> tenant_id` (unique page_id, active
  flag, composite tenant FK from conversations). Tenant resolved only from
  stored mapping; unknown/inactive page acknowledged 200, dropped, audited
  event-type only. Dashboard config is page_id + active only; app secret and
  page access token are server env (`MESSENGER_*`), never DB/dashboard/repo.
- Conversations gain `channel`/`messenger_page_id`/`channel_customer_id`
  (PSID, hidden from serialization)/`last_customer_message_at`; widget_id and
  visitor_token_hash nullable for Messenger rows. Closed conversation is
  never reopened: new inbound opens a fresh conversation.
- Dedup: unique `(tenant_id, channel, channel_message_id)` on messages
  (Messenger `mid`); duplicate delivery creates no second message/AI call/
  send. Echoes and delivery/read receipts ignored. Text messages only v1.
- Reply reuses shared domain: same AiProvider catalog grounding as widget,
  assistant message persisted `delivery_status` pending->sent/failed, send
  via `MessengerClient` (Graph `/{page_id}/messages`, bearer page token,
  RESPONSE messaging type; faked in tests). AI failure persists customer
  message + waiting_merchant; send failure persists failed reply + audit;
  Meta retry re-attempts exactly one reply/send. Merchant inbox manual reply
  on a Messenger conversation sends via the same client, blocked outside the
  24h window (nothing sent, clear error).
- Tests: MessengerAdapterTest 8 tests (handshake, invalid/missing signature,
  grounded reply + dedup, echo/receipts, cross-tenant page isolation,
  closed->fresh, dashboard config isolation/no secret, manual reply send).
  Full suite 82/82 (579 assertions), npm build OK, visual-check overflow 0.

## Gaps before real Page traffic
1. Meta app review / advanced access: Standard Access only reaches people
   with a role on the app; messaging real customers needs `pages_messaging`
   (+ `pages_manage_metadata` for webhook subscription) approved via App
   Review, business verification where Meta requires it, app in Live mode,
   Page subscribed to the app webhook fields (`messages`,
   `messaging_postbacks`). Verify current Meta policy at go-live.
2. One env page token for v1: multi-merchant needs per-page encrypted token
   storage + rotation/revocation handling (dashboard never shows secrets).
3. Sync processing (Topu decision: worker later); queue + backoff retry and
   token-unhealthy dashboard state not built yet.
4. Postbacks, attachments, reactions, outside-24h tags/human-agent flow,
   order propose/confirm from Messenger chat: not in v1. Order domain is
   shared and unchanged; Messenger order capture needs its own node.
5. Real Graph send + webhook subscription untested (no real secrets used).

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
1. Page connection UX for other merchants: manual page_id (v1) vs Facebook
   Login flow with per-page tokens.
2. Outside-24h behavior: silent queue (v1) vs human-agent tag.
3. Whether Messenger launches before or after production cutover.
