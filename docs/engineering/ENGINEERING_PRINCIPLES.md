# Engineering Principles & Code Quality Standards

## 1. Core Principles
- **Modular monolith first:** Separate cohesive business modules, contracts, and adapters within one deployable application; avoid premature microservices.
- **Ecosystem-first:** Reuse mature Laravel 13 first-party packages and vetted libraries rather than hand-rolling infrastructure. Document Adopt/Reject/Defer rationale for every significant dependency.
- **Merchant-first:** Non-technical merchants must be able to onboard and operate safely (OAuth/guided auth where supported, sensible defaults, clear errors, progressive disclosure).
- **Contracts as boundaries:** Channels (Website, Messenger, WhatsApp) and AI providers are replaceable adapters behind explicit application contracts. Provider-specific or channel-specific behavior must never leak into domain rules.
- **Authoritative backend validation:** AI proposes replies and structured extractions; domain rules and pricing/catalog services are the sole authority for state mutations.
- **Security & tenancy by design:** Explicit server-side tenant context, defense-in-depth authorization, encrypted secrets, idempotent queued webhooks.

## 2. Architectural Layers (Dependency Direction Inward)
1. **Controllers (`Http`):** HTTP parsing, request validation (Form Requests), authorization, invoking Application actions, formatting HTTP responses. Stay thin — no business logic or direct external API orchestration.
2. **Application Layer:** Use-case orchestration, transaction boundaries, cross-module coordination, job dispatching, DTO mapping.
3. **Domain Layer:** Business rules, invariants, state-machine transitions, pricing/policy calculations, value objects, domain enums. Zero dependency on HTTP controllers, external SDKs, or AI provider transports.
4. **Infrastructure Layer:** Eloquent persistence, migrations, external APIs (Meta Graph, WhatsApp Cloud API), AI provider adapters (behind application contracts), queue workers, file storage.
5. **Frontend (`Vue + TypeScript`):** Screen-level presentation, typed API clients, loading/empty/error/success states, accessible responsive UI, minimal global state, zero duplicated business authority.

## 3. Code Quality & Size Guidelines
- **File size:** Target **~200 lines** per file; **~300 lines** is a review threshold requiring justification.
- **Method size:** Target **~25 lines** per method; **~50 lines** is a review threshold requiring review.
- **No artificial fragmentation:** Keep classes cohesive; avoid pointless 1-to-1 interfaces where no real boundary, swap, or test seam exists.
- **Backend PHP standards:** `declare(strict_types=1)`, PSR-12 via Laravel Pint, strong parameter/property/return typing, PHPStan/Larastan static analysis, explicit `#[Fillable]` / DTOs (no silent mass assignment), thin controllers, no giant service classes.
- **Frontend standards:** Vue 3 + strict TypeScript, ESLint, Prettier, Vitest/component tests, screen-by-screen implementation (never rewrite 40+ UI files in one batch), mobile-first responsive with zero horizontal overflow.

## 4. AI & Conversation Separation Rules
Separate into cohesive, testable components (never one giant service or provider class):
1. AI provider transport (provider-neutral adapter supporting per-tenant BYOK credentials; candidate SDKs evaluated in M0 research, subject to M1/M2 validation)
2. Prompt construction & versioning
3. Context preparation (authoritative DB snapshot)
4. Explicit conversation state machine with **typed slots** (distinguishing AI-inferred, customer-provided, merchant-verified, and authoritative data)
5. Sales workflow decisions & business-rule validation
6. Tool execution & response generation
7. Channel delivery & persistence (queued, idempotent)
