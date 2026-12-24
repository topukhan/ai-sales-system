# Contract 3 — Config

Everything that differs between shops/channels/deployments lives here.
Nothing shop-specific is hardcoded in AI Core or adapters.
Test vs live = config change only (Topu's Page → owner's Page).

```json
{
  "shop": {
    "shop_id": "hayatiq-test",
    "name": "shop display name",
    "language": "bn | en | mixed",
    "tone": "friendly, short, Bangla-first",
    "currency": "BDT",
    "delivery": { "inside_dhaka": 60, "outside_dhaka": 120, "cod": true }
  },
  "channels": [
    { "channel": "messenger", "account_id": "PAGE_ID", "enabled": true },
    { "channel": "website", "account_id": "example.com", "enabled": false },
    { "channel": "whatsapp", "account_id": "PHONE_NUMBER_ID", "enabled": false }
  ],
  "catalog": {
    "type": "site_api | whatsapp_catalog | facebook_catalog | excel | csv | import | mcp_tool",
    "location": "url, file path, catalog id, or tool name — whatever the source uses",
    "mapping": { "id": "source field for id", "name": "source field for name", "price": "source field for price" },
    "refresh_minutes": 60,
    "auth_ref": "name of the secret in env/vault, never the secret itself"
  },
  "ai": {
    "provider": "model provider name",
    "model": "model name",
    "temperature": 0.3,
    "max_reply_chars": 600
  },
  "order": {
    "notify": ["telegram | email | ..."],
    "handoff_when": ["customer asks for human", "ai unsure", "complaint"],
    "courier": "steadfast | pathao | none"
  },
  "eval": {
    "test_cases_file": "eval/test-cases.json",
    "log_every_conversation": true
  }
}
```

## Rules
- Secrets (tokens, API keys) never in config file — environment/vault only.
  Config holds ids and choices, not credentials.
- Changing Page/channel/model/tone/catalog source must never require code change.
- Eval test cases define "correct answer": product facts from catalog,
  tone from config, order rules from config. Log + Eval checks replies against them.
