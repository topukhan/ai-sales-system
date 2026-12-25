# Handoff
2026-12-25: M1 website widget slice Implemented+Tested in platform/.
Widget (tenant_id, public_id, allowed_origins JSON); merchant creates via
auth POST /widgets. Public /api/widget/{publicId}: bootstrap, start
conversation (visitor token, stored hashed), send message. Origin checked
against allowed_origins; tenant resolved server-side from widget, forged
tenant_id ignored. Idempotency: unique (conversation_id, client_message_id),
duplicate returns existing reply. AI plug: FakeProvider default grounded
only in merchant Product catalog; GeminiProvider via AI_PROVIDER=gemini +
GEMINI_API_KEY. AI failure: visitor message persisted, status
waiting_merchant, 202, retry same client_message_id recovers, no duplicate.
Embed: platform/public/widget.js (public_id only). Audit log table/events.
Tests 15/15 (67 assertions) incl unapproved origin, cross-widget denial,
grounded/unknown, duplicate, AI failure recovery; npm build OK; validator
OK; run_fake OK; eval 6/6. Not deployed, production untouched.
Gaps: no order flow/inbox yet, rate limiting not added, MySQL unexercised
(sqlite tests), CI workflow still manual. Next: order flow + inbox.
See PROJECT_STATE.md (authoritative).
