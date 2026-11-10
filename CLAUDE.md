# Instructions for Claude

## Always use the project skills

Before starting any task in this repository, load the matching skill below with the Skill tool and follow it. If a task spans several areas, load each matching skill. Do not produce architecture, database, payment, API, security, test, review, debugging or documentation work without the matching skill loaded.

| Task | Skill |
|---|---|
| Architecture, service boundaries, BPA, BPMN and other diagrams, ADRs | `anthropic-skills:payment-management-architecture` |
| Rebuild planning, phases, migration sequencing, approval gates, cross-workstream coordination | `anthropic-skills:payment-rebuild-orchestrator` |
| Database schema, tables, migrations, queries, data integrity | `anthropic-skills:payment-database-engineer` |
| PayMongo QR Ph, payment posting, allocation, receipts, reconciliation, payment emails | `anthropic-skills:payment-engineer` |
| REST API endpoints, contracts, versioning, service-to-service calls, PayMongo or Google OCR APIs | `anthropic-skills:payment-management-api-integration` |
| RBAC, MFA, CSRF, sessions, OWASP, audit trails, hardening | `anthropic-skills:security-engineer` |
| Unit, integration, regression, security and acceptance testing | `anthropic-skills:qa-engineer` |
| Code review before approval or deployment | `anthropic-skills:code-reviewer` |
| Bugs, errors, root-cause analysis | `anthropic-skills:debugging-specialist` |
| Technical documentation, API docs, changelogs, setup guides | `anthropic-skills:documentation-engineer` |

## Working rules

- The target architecture is microservices with REST APIs. Treat the current PHP application as legacy to assess and migrate, not as the target design.
- Label claims as existing and verified, proposed, approved, implemented, tested, or pending verification. Never present a proposal or an assumption as fact.
- Inspect the code, schema and documentation before stating how something works.
- Business-process documentation lives in `docs/bpa/`. Its README classifies every requirement and lists unresolved policies and contradictions; keep those classifications current.
