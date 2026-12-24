# Security Baseline
Threat-model every feature: tenant isolation, authorization, webhook sender
verification, rate limiting, prompt/catalog injection, SSRF, secret handling,
supply chain (dependencies + skills), customer-data logging/retention.
Passwords: modern salted hashing. Sessions: expiry + revocation. Admin
credentials never persisted in browser storage in the product build.
