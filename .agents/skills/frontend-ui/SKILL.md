---
name: frontend-ui
description: Build and verify merchant dashboard and widget UI. Use for any Vue/Blade/widget visual work.
---
# Frontend UI
- Mobile-first, simple, clean; UI only where needed. Every form: validation,
  error feedback, success feedback, reset, reload persistence.
- No tenant filtering in frontend as security; server enforces.
- Verify visually: screenshot staging login/register/dashboard/inbox at phone
  and desktop width before calling UI ready. HTTP 200 is not verification.
- States: loading, empty, error, success for every list/form.
