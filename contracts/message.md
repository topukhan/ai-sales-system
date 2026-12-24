# Contract 1 — Common Message Format

Every channel adapter (Messenger, website chat, WhatsApp, ...) converts its raw
payload into this shape before anything else sees it. Replies go back out in
this shape; the adapter converts to the channel's own format.
AI Core only ever sees this format — it never knows which channel a message came from.

## Inbound message (customer → system)
```json
{
  "message_id": "unique id from channel, or generated",
  "channel": "messenger | website | whatsapp | ...",
  "channel_account_id": "which Page / number / site it came through (from config)",
  "customer": {
    "id": "channel-specific customer id",
    "name": "display name if known, else null",
    "phone": "if known, else null"
  },
  "type": "text | image | audio | postback | order_intent",
  "text": "message text (Bangla / English / Banglish as sent)",
  "attachments": [{ "kind": "image", "url": "..." }],
  "timestamp": "ISO 8601 with timezone",
  "raw": "original channel payload, kept untouched for debugging/log"
}
```

## Outbound reply (system → customer)
```json
{
  "in_reply_to": "message_id",
  "channel": "same as inbound",
  "channel_account_id": "same as inbound",
  "customer_id": "same as inbound customer.id",
  "type": "text | image | quick_replies",
  "text": "reply text",
  "quick_replies": ["Order now", "Price?", "Talk to human"]
}
```

## Rules
- Adapter must fill every field; unknown = null, never missing.
- `raw` is never read by AI Core; it exists for log/eval/debug only.
- New channel = new adapter producing this shape. Core does not change.
