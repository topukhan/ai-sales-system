# Handoff
2026-12-25: M1 reliability node Implemented+Tested in platform/ (on top of
scaffold + auth/tenancy + website widget slice).
Rate limiting (config/rate_limits.php, env-tunable, per minute): widget
bootstrap 60, conversations 10, messages 30 — keyed IP + widget public_id,
so one widget exhausted does not block another merchant's widget from same
IP; login 10 keyed IP+email, register 5 keyed IP. 429 JSON on widget API.
Origin hardening: Widget::normalizeOrigin canonicalizes scheme://host[:port]
(lowercase host, default port dropped); path/query/fragment/userinfo/
non-http(s)/malformed rejected; exact match only. Widget creation validates
+ stores normalized origins, deduped.
Abuse tests (WidgetAbuseTest, 8): message limit 429 creates no message/AI
call/audit; bootstrap+conversation limits; per-widget isolation; auth
throttle; origin confusion (subdomain/scheme/port/path/userinfo/malformed)
denied, case/default-port allowed; creation normalization; prompt injection
cannot invent discount/price or leak other merchant catalog (FakeProvider);
audit log contains no visitor token/hash.
Tests 23/23 (123 assertions); npm build OK; validator OK; run_fake OK;
eval 6/6. CI green incl MySQL 8.4 migrate (51733967943) via deploy key.
Not deployed, production untouched, not pushed (parent publishes).
Gaps: no order flow/inbox yet; Gemini provider untested live; rate limit
store is cache-backed (database cache in prod config — verify under load
before cutover); no per-conversation limit. Next: order flow + inbox.
See PROJECT_STATE.md (authoritative).
