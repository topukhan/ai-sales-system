# Meta App Review readiness

> **v1 only.** Written for the v1 app. It does not describe v2; see AC-R2-36 for v2.


Last updated: 2026-12-25 (Asia/Dhaka)

## Purpose

AI Sales System is an open-source, multi-tenant AI sales assistant. A
merchant connects their own Facebook Page; customer Messenger messages are
received by webhook, stored in that merchant's tenant-scoped inbox, answered
from that merchant's catalog/settings, and replied to through the Messenger
Platform. The merchant can also reply manually from the dashboard inbox.

## Current status (evidence, 2026-12-25)

- Page token validation uses Graph `debug_token` when the platform app ID
  and app secret are configured: token must be valid, type `PAGE`,
  `profile_id` equal to the entered Page ID, issued by this app, and include
  `pages_messaging`.
- Production merchant/Page connection is saved and active; merchant Gemini
  key is saved encrypted; production AI provider is set to Gemini.
- Meta webhook verification succeeded. A Meta test webhook POST reached
  production and returned HTTP 200.
- A real customer message has not yet completed end to end: the app is
  unpublished, so Meta only delivers messages from people with an app role
  (admin/developer/tester). This is the App Review / Live-mode blocker, not
  a webhook failure.
- Legal pages are implemented in Laravel but are not live until deployed:
  `/privacy`, `/terms`, `/data-deletion`.

## Permissions to request

### `pages_messaging` — Advanced Access

Justification (copy-ready):

> AI Sales System lets a merchant connect their own Facebook Page and
> answer customer Messenger conversations from one dashboard. We use
> `pages_messaging` to receive customer messages sent to the merchant's
> Page, show them in the merchant's tenant-scoped inbox, send an
> AI-assisted reply grounded in that merchant's product catalog, and let
> the merchant send a manual reply. Without this permission the connected
> Page cannot receive or answer customer messages through the service.

Data used: Page ID, page-scoped customer ID, message text/ID/timestamp,
delivery state. The page-scoped ID is stored only to route replies to the
same conversation and is not exposed in the dashboard API serialization.

### `pages_manage_metadata` — request only if Meta requires it

Use only for subscribing the connected Page to the app webhook fields
(`messages`, `messaging_postbacks`) and checking that subscription.

Justification (copy-ready):

> When a merchant connects their Facebook Page, AI Sales System subscribes
> that Page to the `messages` and `messaging_postbacks` webhook fields so
> customer messages reach the merchant's inbox. `pages_manage_metadata` is
> used only to create and verify this Page webhook subscription for Pages
> the merchant has authorized. It is not used to change Page content,
> settings, roles, or advertising.

Do not request broader Page, profile, email, ads, or business permissions
unless a later feature demonstrably needs them.

## Submission checklist

- [ ] Deploy legal pages; verify publicly, logged out:
      `https://sales.topukhan.pro.bd/privacy`,
      `https://sales.topukhan.pro.bd/terms`,
      `https://sales.topukhan.pro.bd/data-deletion`.
- [ ] Meta app settings: app name, contact email, category, app icon,
      privacy policy URL, terms URL, data-deletion instructions URL.
- [ ] Business verification if Meta requires it for this app/permission.
- [ ] Webhook callback remains
      `https://sales.topukhan.pro.bd/api/messenger/webhook`; verify token
      and app secret stay server-side only.
- [ ] Page subscription fields: `messages`, `messaging_postbacks` only.
- [ ] Create a dedicated reviewer merchant account with sample products,
      pricing, a connected test Page, and no real customer data. Put its
      credentials only in Meta's reviewer-instructions field, never in git.
- [ ] Ensure the reviewer/tester Facebook account can message the test
      Page during review; after approval, retest with a non-role account.
- [ ] Record screencast (script below) with no secrets, tokens, real
      customer data, or unrelated tabs visible.
- [ ] Submit `pages_messaging` Advanced Access; add
      `pages_manage_metadata` only if the dashboard requires it.
- [ ] After approval: switch app to Live mode, send a real message from a
      non-role account, verify webhook, inbox, AI reply, manual reply,
      dedup on retry, and disconnect behaviour.

## Reviewer test instructions (paste into Meta, add credentials there)

> AI Sales System is a merchant dashboard for answering Facebook Page
> Messenger customers with AI assistance grounded in the merchant's own
> catalog.
>
> 1. Open https://sales.topukhan.pro.bd/login and sign in with the
>    reviewer merchant account provided in this submission.
> 2. Review the sample products and pricing already configured for the
>    reviewer merchant.
> 3. Open the Messenger section. It shows the connected test Facebook Page
>    and that a Page token is saved. The token itself is never displayed.
> 4. From the Facebook account provided/approved for testing, send a
>    Messenger message to the connected test Page, for example:
>    “What is the price of the sample product?”
> 5. Return to the dashboard inbox. The customer message appears in the
>    merchant's conversation list. An AI-assisted reply based on the
>    sample catalog is sent back to Messenger.
> 6. Open the conversation and send a manual merchant reply. It is
>    delivered to the same Messenger conversation.
> 7. Disconnecting the Page or removing its token in the Messenger section
>    stops future use of that connection. Privacy, terms, and data
>    deletion pages are linked at /privacy, /terms, and /data-deletion.

Reviewer credentials, test Page name/ID, and tester Facebook account must
be filled in at submission time; do not commit them.

## Screencast script (2–3 minutes)

1. **0:00–0:15 — Purpose.** Show the login page and say: “AI Sales System
   lets a merchant answer Facebook Page Messenger customers from one
   dashboard, with AI replies grounded in the merchant's catalog.”
2. **0:15–0:40 — Merchant setup.** Sign in as reviewer merchant. Show
   sample products/pricing briefly. Do not show any secret values.
3. **0:40–1:00 — Page connection.** Open Messenger section; show connected
   test Page, active state, and “token saved” status only. State that the
   token is validated with Meta and stored encrypted.
4. **1:00–1:30 — Customer message.** Switch to Messenger as the tester
   customer and send: “What is the price of the sample product?” Show the
   AI-assisted reply arriving in Messenger.
5. **1:30–2:00 — Merchant inbox.** Return to dashboard; open the same
   conversation; show customer message and AI reply in the tenant inbox.
6. **2:00–2:25 — Manual reply.** Send a short manual reply from the
   dashboard; switch to Messenger and show it delivered.
7. **2:25–2:45 — Control and privacy.** Show disconnect/remove-token
   controls without completing deletion, then open `/privacy` and
   `/data-deletion`. End: “Only the connected Page's Messenger data is
   used, only for that merchant's customer conversations.”

## Rejection-risk notes

- Do not claim real-customer Messenger is live before Advanced Access and
  Live mode are approved and retested with a non-role account.
- Keep the screencast focused on `pages_messaging`; unrelated dashboard
  features invite questions.
- If Meta asks why an AI replies: the merchant authorizes the Page, AI is
  grounded in merchant catalog/settings, prices/charges/order state are
  application-controlled, and the merchant can inspect and manually reply
  in the inbox or disconnect the Page.
- Rotate any app secret or token that was ever shared outside server env /
  encrypted merchant storage before submission.
