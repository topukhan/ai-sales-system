# UI Design — Merchant Dashboard & Auth

> **v1 only.** This describes the v1 dashboard. The v2 screens are redesigned in R8.


Reviewer spec for the current UI. Implemented in
`platform/resources/css/app.css`, `platform/resources/js/components/Dashboard.vue`,
`platform/resources/js/components/AuthForm.vue`. Section components (Inbox, Orders,
Widgets, Messenger, Pricing) inherit the shared primitives from `app.css`.
Guidelines: `.agents/skills/web-design-guidelines` (Vercel) + `frontend-ui`.

## Tokens

| Token | Value |
|---|---|
| Font | Inter (400–800), system fallback |
| Primary | Indigo `#4F46E5`, hover `#4338CA`, soft bg `#EEF2FF` |
| Canvas | Slate `#F8FAFC`; ink `#0F172A`; muted `#64748B` |
| Card | White, 1px `#E2E8F0` border, radius 16px, subtle shadow |
| Controls | Radius 12px, min height 44px (36px small), indigo focus ring |
| Status | Green = ready/done, amber = needs attention, red = destructive/out, slate = neutral |
| Numbers | `tabular-nums` for counts, prices, badges |

Shared primitives (one language everywhere): `.btn-primary/.btn-ghost/.btn-danger`,
`.input`, `.label`, `.card`, `.empty`, `.alert-error/.alert-ok`, `.badge-*`,
`.section-title/.section-sub`, `.data-table`. Defined in `@layer components`
so Tailwind utilities can override them.

## Layout shell (Dashboard)

- **Desktop (≥1024px):** fixed 248px sidebar, dark indigo-tinted gradient
  (`#171233 → #1E1B4B`), logo mark + "AI Sales System / Merchant dashboard",
  nav grouped Main (Overview, Products, Inbox, Orders) / Channels (Widgets,
  Messenger) / Manage (Pricing, Settings), inline SVG stroke icons, active item
  = indigo pill, unread badge on Inbox, shop card (initial avatar + shop name)
  and Logout pinned at the bottom.
- **Topbar (all sizes, sticky, blurred white):** section title + shop name,
  unread pill linking to Inbox when > 0, shop initial avatar. No search box —
  there is no global search, so none is faked.
- **Content:** max width 72rem, slate canvas, page header = title + subtitle +
  primary action where one exists (Overview/Products: "Add product").
- Sections are hash deep-linked (`#products`, `#inbox`, …); one at a time.

## Screens

- **Overview:** 6 KPI cards from real API data only — Products (count),
  Conversations (total + unread), Orders (total + pending), Messenger
  (Connected/Not connected + pages linked), Website widget (Active/Not
  installed + count), AI key (Your key saved/Platform key). Missing data shows
  `—`, never an invented number. Below: setup checklist with progress bar
  (`role=progressbar`, % + done count), check circles, Open buttons to the
  relevant section.
- **Products:** add-product card (name, price, availability), search + CSV
  import card, success/error alerts, import row errors. Desktop: table
  (Product, Price, Availability select, Active toggle switch, Edit/Delete);
  inline edit row. Mobile: one card per product with availability badge,
  select, toggle, Edit/Delete. Synced stock count shown read-only. All
  existing API calls, validation, confirm-on-delete unchanged.
- **Settings:** consistent cards in a 2-column grid — Shop (name), AI key
  (status badge + manage link), Legal (Privacy/Terms/Data deletion), Account
  (Logout). Each with icon chip, title, body.
- **Inbox / Orders / Widgets / Messenger / Pricing:** unchanged logic; they
  pick up the new cards, buttons, inputs, badges and headings from `app.css`.
- **Auth (login/register/forgot/reset):** split layout on desktop — indigo
  gradient brand panel (logo, headline, 3 product-value bullets, no metrics)
  + centered form card (radius 16, shadow). Mobile: compact gradient brand
  header, form card below. All modes, endpoints, errors, notices and redirects
  unchanged; submit shows spinner + "Please wait…" while busy.

## Mobile (<1024px)

- Compact topbar (logo mark, section, shop, unread).
- **Bottom nav, 5 items:** Overview, Products, Inbox (unread badge), Orders,
  More. Active item gets an indigo pill behind the icon. Safe-area inset
  padding; content has bottom padding so nothing hides behind the nav.
- **More** opens a bottom sheet (backdrop, grab handle, close button, Esc to
  close) with Widgets, Messenger, Pricing, Settings, Logout. More is
  highlighted while any of those sections is active.
- No horizontal scroll: `min-w-0` + truncation on flex children, tables become
  cards, tap targets ≥ 44px, `touch-action: manipulation`.

## Rules

- **No fake data:** no invented metrics, testimonials, search, or counts.
  Every number/badge comes from the existing APIs; unknown = `—` or a neutral
  status. Brand copy states product behaviour only.
- Accessibility: labels on every control, `aria-label` on icon-only buttons,
  decorative icons `aria-hidden`, visible `:focus-visible` indigo ring,
  `aria-live` on async feedback, semantic table/nav/headings, skip link.
- Motion: transform/opacity/background only, never `transition: all`;
  `prefers-reduced-motion` disables transitions and the spinner.
- Copy: specific button labels ("Add product", "Save"), loading text ends
  with `…`, placeholders show an example pattern ending with `…`.
- Verify before calling UI ready: `npm run build` in `platform/`, then
  screenshot login/register/dashboard at phone (390px) and desktop width,
  horizontal overflow must be 0 (AGENTS.md rule 13).
