# Handoff
2026-12-25: M1 auth+tenancy node Implemented+Tested in platform/.
Register creates user+merchant+owner membership (transaction); session
login/logout; current merchant validated server-side from membership,
client tenant_id never trusted; Product CRUD policy-scoped.
Tests: php artisan test 9/9 (41 assertions) incl cross-tenant
read/update/delete denial, tampering, unauthenticated; npm build OK.
Not deployed, production untouched. Next: website widget slice.
See PROJECT_STATE.md (authoritative).
