# Laravel 13 Ecosystem & AI SDK Research (M0)

- **Researched:** 2026-12-26 (primary official sources consulted directly via web retrieval)
- **Scope:** Ecosystem-first evaluation before M1 architecture and M2 stack finalization (Master Prompt §6.1, §17, §20 #18/#20). **No packages installed during M0.**

## 1. Laravel 13 Core Platform (Verified from `laravel.com/php/docs/releases`)
- **Version & support:** Laravel `13.x` (released March 17, 2026; requires **PHP 8.3–8.6**; bug fixes until Q3 2027; security fixes until March 17, 2028). License: MIT.
- **High-value first-party capabilities for our rebuild:**
  - **First-party Laravel AI SDK (`laravel/ai`):** Unified provider-agnostic agent, structured output, tool calling, streaming, failover, and fake-testing layer.
  - **Queue routing & job attributes:** `Queue::route(Job::class, connection: ..., queue: ...)` plus declarative `#[Tries]`, `#[Backoff]`, `#[Timeout]`, `#[FailOnTimeout]` attributes — ideal for channel webhook and AI reply jobs.
  - **Controller attributes & CSRF:** `#[Middleware]`, `#[Authorize]`, and enhanced origin-aware `PreventRequestForgery` middleware.
  - **JSON:API Resources & `Cache::touch()`:** Available natively if needed without extra packages.
  - **Semantic/vector search (`whereVectorSimilarTo`):** Built for PostgreSQL + `pgvector`; noted as a future option while MySQL 8.x remains the current baseline.

## 2. Laravel AI SDK (`laravel/ai`) Evaluation (Verified from `laravel.com/php/docs/ai-sdk`)
- **Package:** `laravel/ai` (first-party Laravel package; v1.0 shipped Sept 23, 2026; v1.3.0 Oct 19, 2026; MIT; PHP 8.3+; Laravel 12/13).
- **Capabilities directly solving our v1 `GeminiProvider` problems:**
  - **Provider support (Text):** OpenAI, OpenAI-Compatible (Ollama/vLLM/LiteLLM/gateways), Anthropic, Gemini, Azure, Bedrock, Groq, xAI, DeepSeek, Mistral, Ollama, OpenRouter, Cohere, Laravel Cloud. Also supports Images, TTS, STT (future voice/audio), Embeddings, Classification, Files.
  - **On-Demand Providers (`Ai::build([...])`):** Explicitly built for **multi-tenant BYOK API keys stored in DB**; supports dynamic per-call provider arrays, failover lists, custom base URLs, and queue-safe agent `provider()` methods.
  - **Structured Output (`HasStructuredOutput` + `JsonSchema`):** Replaces fragile regex markdown-fence stripping and untyped `json_decode` in v1 `GeminiProvider`.
  - **Tool Calling (`HasTools`) & Human Tool Approval:** Enables safe backend-validated catalog/order tools without giving the LLM direct DB mutation authority.
  - **Conversation Context (`Conversational`) & Built-in Testing Fakes:** Supports deterministic CI testing without hitting live APIs, while allowing our own domain `Conversation` / `Message` tables to remain the authoritative store (we do **not** have to couple business conversations to the SDK's `agent_conversations` table).
- **Boundary rule (non-negotiable):** Wrap `laravel/ai` inside Infrastructure adapters behind our application-layer AI contracts so domain services never import `Laravel\Ai\*` directly and business rules remain 100% provider-neutral.

## 3. Adopt / Reject / Defer Matrix

| Area / Candidate | Problem Solved | Alternatives Considered | Compatibility & Maintenance | Security & License | Decision | Rationale |
|---|---|---|---|---|---|---|
| **Laravel 13 (`laravel/framework: ^13.0`)** | Modular monolith web/API/queue/auth foundation | Symfony, Node/NestJS | PHP 8.3–8.6; security fixes through Mar 2028; active first-party | Strong defaults, `PreventRequestForgery`, encrypted casts; MIT | **ADOPT** | Matches owner expertise, v1 baseline, and first-party AI/queue ecosystem |
| **Laravel AI SDK (`laravel/ai`)** | Multi-provider LLM transport, BYOK (`Ai::build()`), structured outputs, tools, test fakes | Hand-rolled HTTP clients per provider; community wrappers (`gemini-laravel`, `laravel-ai-orchestrator`) | PHP 8.3+, Laravel 12/13; first-party maintained (v1.3.0+) | First-party supply chain, MIT; keep behind domain contract | **ADOPT (in M2)** | Directly replaces hand-rolled `GeminiProvider` and unlocks merchant-chosen providers + future voice/images |
| **Explicit `TenantContext` + Policies + Composite FKs** | Multi-tenant + multi-shop isolation (`TENANT -> SHOPS -> CHANNELS`) | `spatie/laravel-multitenancy`, `stancl/tenancy` | Native Laravel 13; zero extra dependency lock-in | Explicit, auditable, no hidden global magic; tenant-safe job middleware | **ADOPT custom explicit; REJECT heavy tenancy packages** | Heavy packages target multi-DB/domain-switching and add hidden global state prohibited by Master Prompt §5.3 |
| **Native Scoped Role Enum + Laravel Policies** (vs `spatie/laravel-permission` v8) | Per-merchant RBAC (`owner`/`admin`/`staff`) | `spatie/laravel-permission` v8.6+ (Laravel 13, MIT, team-scoped) | Native Laravel 13; Spatie v8 also Laravel 13 compatible | Simple, zero extra permission cache/table complexity | **ADOPT native Policies for M1/M2; DEFER Spatie Permission** | Revisit `spatie/laravel-permission` v8 only if Topu adds dynamic merchant-defined custom role builders |
| **Laravel Queues (Database -> Redis/Horizon later) + `webhook_events` table** | Async idempotent webhook & AI processing | `spatie/laravel-webhook-client`, synchronous HTTP processing | Native Laravel 13 (`Queue::route`, `#[Tries]`, `#[Backoff]`, `#[Timeout]`) | Prevents webhook timeouts & duplicate side effects; MIT | **ADOPT native Queues + thin webhook verifier; DEFER Horizon until Redis** | Shared-hosting/VPS friendly with DB queue initially; clean upgrade path to Redis + Horizon under higher load |
| **Thin Typed Laravel `Http` Adapters for Meta Messenger & WhatsApp Cloud API** | Bidirectional messaging, `debug_token`, HMAC webhooks, 24h window, templates | Community PHP SDKs (`netflie/whatsapp-cloud-api`, etc.) | Meta provides **no official PHP SDK** for Messenger or WhatsApp Cloud API | Lower supply-chain risk; full control over safe error redaction & `appsecret_proof` | **ADOPT thin internal `Http` adapters; REJECT third-party Meta wrappers** | Graph API contract is a small JSON HTTPS API; v1 already proved Graph v25 quirks are safer handled directly |
| **Vue 3 + TypeScript (Strict) + Vite + ESLint + Prettier + Vitest** | Typed, modular, screen-by-screen merchant dashboard | Inertia.js vs Vue SPA + JSON API; React/Next.js | Vue 3.5+, Vite 8+, official Laravel Vite plugin; MIT | Strict compile-time API contract checks; preserves v1 Vue UX patterns | **ADOPT Vue 3 + strict TS + Vitest; EVALUATE Vue Router vs Inertia in M1/M2** | Decide Inertia vs JSON-API SPA during M1/M2 ADR based on widget/API sharing & auth simplicity |
| **Laravel Fortify / Breeze / Sanctum** | Merchant auth, password reset, MFA (future), API tokens | Hand-rolled auth controllers (v1) | First-party Laravel 13 packages; MIT | Battle-tested throttling, password reset, session invalidation | **EVALUATE in M2** | Prefer Fortify/native Laravel auth conventions over ad-hoc auth boilerplate |
