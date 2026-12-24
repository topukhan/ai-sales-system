# Backup and Recovery
Runtime data (data.db, catalog.json, config.json, log.jsonl) lives only on
the VPS, never in git. Before any production change: backup runtime data +
code copy, record checksums, verify restore path. Secret recovery via owner
vault/env recreation, never from repo. Recovery is verified only by an
actual restore test.

Backup frequency/retention: OPEN owner decision; until set, backup before every production change and keep at least the last known-good copy.
