# Security Review - Portfolio Edition

## Findings addressed

- Removed PII, names, registrations and personal emails.
- Removed corporate IPs, network paths and private URLs.
- Removed corporate logos and screenshots.
- Removed backups, event exports, EVTX files and operational logs.
- Removed fixed demo passwords and plaintext credential fallbacks.
- Restricted level-changing utilities to CLI execution.
- Removed password and password-hash logging.
- Disabled private indicator integrations by default.
- Rewrote Git history to remove sensitive artifacts and blobs.

## Publishing checks

- Keep `.env` untracked.
- Do not add real customer, employee or corporate infrastructure data.
- Rotate any real credentials that were ever used in the original environment.
- Confirm publication authorization for the original software architecture.
