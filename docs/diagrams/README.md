# SMS2 Payment Management System — Draw.io Architecture & Systems Diagrams

All diagrams below are native, editable **draw.io (`.drawio`)** XML files generated directly from the real SMS2 Payment Management System codebase, `/api/v1` Strangler Gateway contracts, and MariaDB 11.8.8 schemas (`pms_core_db` + `payment_db`).

Each architecture, workflow, ERD, and DFD diagram highlights the **green dashed `PLUG-IN READY (WAITING TO CONNECT)` boundary** showing exact integration sockets for external subsystems (**Student Portal**, **Registrar**, and **Enrollment**).

## How to Open & Export (PNG / SVG / PDF)
1. Open **https://app.diagrams.net** (or **draw.io Desktop** / VS Code **Draw.io Integration**).
2. Click **Open Existing Diagram** and select either:
   - **`SMS2_PMS_ALL_DIAGRAMS_MASTER.drawio`** — all **17 diagram tabs** combined in a single workbook, **OR**
   - Any individual `.drawio` file listed below.
3. To export for capstone docs or slides: **File → Export as → PNG / SVG / PDF**.

## Diagram Inventory

| File | Tabs Included | Scope |
|---|---|---|
| `SMS2_PMS_ALL_DIAGRAMS_MASTER.drawio` | **All 17 Tabs** | Combined master workbook containing every diagram below |
| `01-use-case-diagram.drawio` | 1 Tab | 5 Internal Staff Roles + Waiting-to-Connect External Actors (`Student Portal`, `Registrar / Enrollment`) + Live Providers |
| `02-system-context-diagram.drawio` | 1 Tab | System Context (Level 0) with exact `/api/v1` HMAC-SHA256 & Webhook sockets |
| `03-bpmn-swimlane-diagram.drawio` | 3 Tabs | **3A:** Fee Setup → OR-05 Bulk Billing → Auto Notification · **3B:** Walk-In Cash & Online QR Ph Payment · **3C:** Payment Concern (Phase 3B), OCR, AUB Recon & OR-03 |
| `04-uml-component-diagram.drawio` | 1 Tab | Layered PHP 8.2 Portals, Strangler Gateway (`/api/v1`), Domain Services, Dual MariaDB 11.8.8 & External Plug-In Sockets |
| `05-uml-diagrams-pack.drawio` | 4 Tabs | **5A:** Sequence (QR Ph Checkout) · **5B:** Sequence (OR-05 Bulk Billing & Notifications) · **5C:** State Machines (Payment Concern 3B + Duty Status Toggle + OR-05 Run) · **5D:** UML Class & Domain Service Diagram |
| `06-logical-erd.drawio` | 1 Tab | Crow's-Foot Logical ERD across 7 color-coded domains + External Integration Edge |
| `07-physical-erd-schema.drawio` | 3 Tabs | Real MariaDB 11.8.8 DDL tables, PK/FK keys & data types — **7A:** Core RBAC, Terms, Fees & Billing · **7B:** Payments, OR-03, G-3 Credits, Concerns & AUB Recon · **7C:** School Sales POS, Inventory, Closing & Event Outbox |
| `08-dfd-level-0-1-2.drawio` | 3 Tabs | **8A:** DFD Level 0 (Context) · **8B:** DFD Level 1 (Processes 1.0–8.0 & Data Stores D1–D7) · **8C:** DFD Level 2 (Explosion of Process 4.0 Payment Collection & Process 8.0 Notification/Webhook Delivery) |
