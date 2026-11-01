# Phase 2G — Receipt Audit Decision Register

**Status:** Source review complete; institutional decisions pending. This register records current behavior and questions for Accounting and Security. It does not approve a receipt policy or change historical events.

## What the current implementation records

`modules/payment/pages/cashier/print-receipt.php` serves an authorized GET, loads the receipt, and inserts a row into `cashier_receipt_print_events` with `rendered_by` and a render timestamp. It then labels the receipt `REPRINT` when an earlier event exists, writes a `render_cashier_receipt` activity event, and returns the HTML. A cashier may request `autoprint=1`, which invokes `window.print()` after load. Student-owned receipt viewing uses the same handler and event table.

The database migration comment says “first rendered copy and later reprints”; the stored event proves a render request, not a physical print, delivered copy, or formal issuance. A normal browser refresh creates another render event. Recognized prefetch/prerender requests return 204 after access checks and do not create receipt or audit events (Phase 2F behavior). If the event insert fails, the current handler still renders. A disconnected response can leave a row even when the viewer did not receive the page. Concurrent first loads can each create events; source ordering uses `rendered_at` then the event ID, but the UI request has no idempotency key. The cashier dashboard counts distinct receipt records by their first recorded render in the period; this is a rendered-record count, not a print count.

## Decisions required

| Question | Current behavior / ambiguity | Proposed question for decision | Owner / status |
|---|---|---|---|
| Original classification | First recorded render is labeled original. | Is “original” the first authorized render, successful physical print, or formally issued receipt? | Accounting + Security — **PENDING** |
| Reprint classification | Later render event is labeled reprint. | Should refresh, a second tab, student view, or another device count as a reprint? | Accounting + Security — **PENDING** |
| Student view | Student-owned receipt view creates an event and can be first. | Should a student view ever establish or consume the cashier “original” classification? | Accounting + Security — **PENDING** |
| Browser refresh / repeated load | Each normal GET creates an event; recognized prefetch is excluded. | Which request types count, and should ordinary refreshes be deduplicated within a defined interval? | Accounting + Security — **PENDING** |
| Concurrent requests | Multiple events may be inserted; earliest timestamp/ID wins the current label. | Is deterministic ordering sufficient, or is an explicit issue/reprint transition required? | Accounting + Security — **PENDING** |
| Event write failure | Rendering continues without a tracking row. | Should receipt viewing fail closed, show an audit warning, or use a durable retry/outbox? | Accounting + Security — **PENDING** |
| Interrupted response | Event can persist although the user may not receive the rendered receipt. | Should the audit event mean “render requested”, “render completed”, or “copy issued”? | Accounting + Security — **PENDING** |
| Multiple physical copies | One response can produce zero, one, or multiple physical copies; browser print API exposes no reliable completion/copy count here. | What issuance/reprint evidence is required for multiple copies? | Accounting + Security — **PENDING** |
| Dashboard metric | Counts distinct records with first render in the selected period. | Should this be renamed “receipts rendered” or replaced with an approved issuance metric? | Accounting — **PENDING** |

## Safe handling until decision

- Preserve current receipt behavior and all historical rows; do not relabel or delete events.
- Keep the prefetch 204 guard and existing ownership checks.
- Do not claim that a render event proves physical printing or delivery.
- Any future explicit issuance/reprint endpoint requires approved semantics and a reviewed POST + CSRF + authorization + idempotency + audit design.

## Evidence references

- `modules/payment/pages/cashier/print-receipt.php`
- `modules/payment/database/migrations/add_cashier_receipt_print_tracking.sql`
- `modules/payment/api/cashier-dashboard-data.php`
- `tests/payment-receipt-handler-synthetic.php` (synthetic CLI handler scenarios; not real browser/print acceptance)
- `docs/payment-rebuild/PAYMENT_SECURITY_PHASE2_FINDINGS.md` (Phase 2F and 2G notes)
