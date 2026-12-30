# Secrets and tenancy

> **Historical (v1/M2).** In v2 there is no platform AI key: every shop saves its own. Current: [ADR 0010](../decisions/0010-sales-turn-tools-and-order-authority.md), [ADR 0011](../decisions/0011-reliable-inbound-and-outbound-messages.md), [R4_PLAN](../project/R4_PLAN.md).


Rule: a secret belongs to whoever owns it. Platform secrets live in server
env; merchant secrets live in the database, encrypted, entered by the
merchant in their own dashboard. Merchants never touch env.

## Platform-level (env only, operator sets)

- `APP_KEY` — encrypts merchant secrets at rest. Losing/rotating it without
  re-encryption makes stored merchant secrets unreadable; back it up with
  the database, never in repo/chat.
- `MESSENGER_APP_SECRET`, `MESSENGER_VERIFY_TOKEN` — one Meta app for the
  platform; webhook signature verification is platform-wide.
- `MAIL_*` (SMTP) — platform sends password-reset mail.
- `GEMINI_API_KEY` — platform fallback AI key (see BYOK below).
- `MESSENGER_PAGE_ACCESS_TOKEN` — migration fallback only, for the first
  single page connected before per-page tokens existed. New pages must use
  dashboard tokens; remove this once that page's token is saved in DB.

## Per-merchant (DB, encrypted, dashboard write-only)

- Messenger Page access token: `messenger_pages.page_access_token`,
  Laravel `encrypted` cast (Crypt, APP_KEY). One token per page; a merchant
  can connect multiple pages, each with its own token.
- Optional Gemini API key (BYOK): `merchants.gemini_api_key`, same cast.
  Resolution: merchant key first, platform env key as fallback. Removing
  the merchant key returns the shop to the platform key.

## Handling rules

- Write-only UI: masked password input, status only (`has_token`,
  `has_key`, updated-at). A saved secret is never returned by any endpoint,
  never serialized (`$hidden`), never logged or audited (audit records the
  action: rotated/removed, never the value).
- Rotate = paste a new value; remove = explicit null (token) or DELETE
  (AI key). Absent field keeps the existing secret.
- Tenant scope: every read/write goes through the signed-in user's current
  merchant; cross-tenant page id returns 404, no existence leak.
- Send path: Messenger send decrypts that page's token; env token is used
  only when the page has none (migration path). AI path resolves the
  conversation merchant's key, never another tenant's.
- Validation: length-bounded strings; app secret is never accepted from
  the dashboard (platform env only).

## Future

- OAuth connect flow for Messenger (merchant authorizes, platform receives
  page token) replaces manual paste; storage model stays the same.
- WhatsApp per-merchant tokens follow this same pattern.
- APP_KEY rotation runbook (re-encrypt with previous key) before any key
  change; per-merchant KMS envelope encryption only if scale demands it.
