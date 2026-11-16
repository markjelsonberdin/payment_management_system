# ADR-001: Microservices-First Target, Hybrid Migration Path

| Field | Value |
|---|---|
| Status | **APPROVED** |
| Decided by | Owner (Jay), 2026-11-16 |
| Supersedes | The "modular monolith first" wording (withdrawn 2026-11-14) and the P2 "after integration" order in `ROADMAP_CHECKLIST_2026-11.md` |
| Applies to | `CLAUDE.md` section 3 (Architecture Rules) |

## Context

The Payment system is moving from a module inside the SMS2 PHP application to independently deployable services. Integration with Registrar, SMS2/Core, and Student Portal is planned right after 2026-11-30. The owner asked to put the microservice shift first, so the system is more stable when integration starts.

Three options were considered on 2026-11-16:

1. Payment as one independent service; internal modules are not planned as services.
2. **Hybrid:** Payment is one independent service now; inside it, the modules are future services with their own tables, talking only through APIs or events; extraction happens one service at a time.
3. Split Payment into many services before integration.

Option 3 was rejected for now. Billing, allocation, and receipts commit in one database transaction today. Splitting them before the contracts, workers, and deployment are ready would need distributed transactions, and that brings double-posting and balance risk. The deadline and the current hosting state (HostForge) also do not support it.

## Decision

**Option 2 (Hybrid)**, with these conditions:

1. **Target = microservices-first**, per the Project instructions §3.
2. **Payment is already one independent service** toward SMS2, Registrar, and Student Portal. It talks to them through REST only.
3. **Inside Payment, the modules are future services.** Each has its own tables and talks to the others only through APIs or events.
4. **A temporary modular build is a controlled migration step only, never the target.**
5. **No extraction is promised before 2026-11-30.** The timing of the first extraction is decided after M0, based on the HostForge deployment answers.
6. **Never Billing or Payment/Ledger first.** The first extraction must be a lower-risk service.

## Consequences

- New code must already respect service ownership:
  - no shared tables across future services;
  - no cross-service database writes;
  - one context calls another only through that context's contract (PHP interface now, versioned REST or event later). FS-T11's `PublishedFeeScheduleReader` follows this rule.
- The existing contracts already fit this rule. Examples: `TermActivityReader`, `TermCloseBlockerReader`, `TermDraftArchiver`, and `FeeApplicabilityScopeProvider`. Each must get a versioned API or event form before its service is extracted.
- Before any service is deployed on its own, it must pass the readiness check in `CLAUDE.md` section 3: data ownership, API contracts, failure handling, deployment process, operational ownership, and migration/rollback strategy.
- The audit outbox (`payment_audit_outbox`) is the starting point for events between services. It needs a durable worker that does not depend on a browser request.
- `ROADMAP_CHECKLIST_2026-11.md` section P2 is no longer "after integration". The boundary work runs now. Only the extraction timing waits for M0.

## Open items

- M0 task scope and HostForge deployment answers. These decide when the first extraction happens.
- Which service is extracted first. Candidates named so far: Notifications or OCR. Billing and Payment/Ledger are excluded.
