# SMS2 Payment Management System — End-User & Integration Operations Manual

**Institution:** Bestlink College of the Philippines (BCP) — SMS2  
**Production URL:** `https://payment.bestlinksms2portal.com`  
**Document Version:** 1.0 (Aligned with Live Production Release `0547892d` — Staff UI/UX Polish + Student Portal Phase 1 API & Auto Notifications)  
**Target Audience:** MIS Administrators, Accounting Admins, Accounting Officers, Accounting Managers, Cashiers, and Cross-Group System Integrators (Student Portal, Registrar, Enrollment)

---

## Table of Contents

1. [System Overview & Core Concepts](#1-system-overview--core-concepts)
2. [Getting Started: Login, Navigation & Interface Standards](#2-getting-started-login-navigation--interface-standards)
3. [Portal 1 — MIS Admin Manual](#3-portal-1--mis-admin-manual)
4. [Portal 2 — Accounting Admin Manual](#4-portal-2--accounting-admin-manual)
5. [Portal 3 — Accounting Officer Manual](#5-portal-3--accounting-officer-manual)
6. [Portal 4 — Accounting Manager Manual](#6-portal-4--accounting-manager-manual)
7. [Portal 5 — Cashier Manual](#7-portal-5--cashier-manual)
8. [Connected External Providers & Services](#8-connected-external-providers--services)
9. [Ready-to-Connect External Integrations (Cross-Group Systems)](#9-ready-to-connect-external-integrations-cross-group-systems)
10. [End-to-End Operational Lifecycle Flows](#10-end-to-end-operational-lifecycle-flows)
11. [Troubleshooting, Guardrails & FAQ](#11-troubleshooting-guardrails--faq)

---

## 1. System Overview & Core Concepts

The **SMS2 Payment Management System (PMS)** is the authoritative financial platform for Bestlink College of the Philippines. It governs academic term lifecycles, tuition and fee schedules, bulk and individual student billing, walk-in cash and online QR Ph collections, payment concern investigations, AUB bank statement reconciliation, financial adjustments, student overpayment credits, and cash-only school item sales.

### 1.1 Five Staff Roles & Segregation of Duties (Maker-Checker)

| Role | Primary Responsibility | Key Authority Boundary |
|---|---|---|
| **MIS Admin** | User accounts, RBAC permissions, PayMongo & Google OCR integration keys, security & audit monitoring | Cannot process financial transactions or approve billing/refunds |
| **Accounting Admin** | Academic Terms, Fee Catalogue & Schedules, School Item Catalog & Stock Ledger, Online Fee Policy | Configures rules and rates; cannot bill students or collect cash |
| **Accounting Officer** | Bulk Ready-to-Bill (OR-05) preparation & posting, Individual Billing, Payment Concern Review (Phase 3B), AUB Bank Reconciliation, OR-03 & G-3 requests | Cannot self-approve their own bulk runs, OR-03 corrections, or G-3 credit requests |
| **Accounting Manager** | Financial Oversight KPIs, Independent Approvals (OR-05 Bulk Runs, OR-03 Corrections, OR-04 Cash Voids, G-3 Credits, Escalated Cash Discrepancies), Collection Reports, Read-Only Payment Concerns | Cannot directly encode walk-in cash or modify Officer availability/OCR |
| **Cashier** | Walk-In Academic Cash Collection, Cash-Only School Sales POS, Official Receipt (OR) printing, Daily Cash Closing (SS-BR-11), Damage/Return Inspection, Sale Void & Credit Refund Requests/Payouts | Scoped strictly to own transactions; requires Manager approval before refunding cash |

### 1.2 Core Financial Controls Built Into Every Portal
- **Exact-Centavo Accounting:** Every peso amount is calculated in exact integer centavos (zero floating-point rounding drift).
- **Immutable Ledger & Snapshot Preservation:** Once a fee schedule is activated or a student billing/payment is posted, historical amounts are never overwritten. Corrections are recorded as compensating **OR-03** debit/credit adjustments.
- **Strict Academic vs. Non-Academic Separation:** Cash-Only School Sales (uniforms, books, ID laces, merchandise) are strictly isolated from Student Tuition & Academic Assessment balances and reports.
- **Canonical Reference Codes Used Across Portals:**
  - `OR-03` — Financial Correction / Compensating Billing Adjustment
  - `OR-04` — School Sale Full-Line Cash Refund / Void
  - `OR-05` — Bulk Ready-to-Bill Run (Maker-Checker Approval Workflow)
  - `G-3` — Student Credit Pool (Overpayment Credit Application & Cash Refund)
  - `SS-BR-06 / 10 / 11 / 12` — School Sales Inventory, Return Inspection, Daily Cash Closing, and Separated Reporting

---

## 2. Getting Started: Login, Navigation & Interface Standards

### 2.1 Signing In
1. Navigate to `https://payment.bestlinksms2portal.com`.
2. Enter your assigned **Username / Email** and **Password**.
3. If Two-Factor Authentication (OTP / Authenticator / Passkey) or a mandatory first-time password change is active, complete the verification prompt.
4. You are redirected automatically to your role's **Dashboard**.

### 2.2 Common Interface Controls
- **Sidebar Navigation:** Grouped by role-authorized modules. Only modules permitted by your MIS Admin RBAC profile appear.
- **Global Search (`Ctrl + K`):** Quickly jump to permitted modules and pages.
- **Light / Dark Theme Toggle (Top Right):** All cards, tables, modals, charts, and buttons adapt seamlessly to Light and Dark mode.
- **Notification Bell (Top Right):** Displays real-time workflow notifications (e.g., pending Manager approvals, returned bulk runs, new billing alerts) with direct deep-links into the exact target modal or tab.
- **Validation Indicators:** Forms display **Required** and **Optional** badges with inline validation messages before submission.
- **Confirmation Popups:** Irreversible financial actions always prompt an explicit confirmation dialog before posting.

---

## 3. Portal 1 — MIS Admin Manual

**Purpose:** Maintain system security, user access, role permissions, external API keys (PayMongo & Google Cloud Vision OCR), and audit trails.

### 3.1 Process 1 — Managing Staff Accounts (`Payment User Management`)
1. Open **MIS Admin → Payment User Management** (`payment-user-management.php`).
2. Click **Add User** to provision a new staff account:
   - Fill in **Full Name**, **Username**, **Email**, **Temporary Password**, and assign the exact **Role** (`accounting_admin`, `accounting_officer`, `accounting_manager`, `cashier`, or `mis_admin`).
3. To update an existing account, locate the user and use row actions to **Edit Details**, **Change Status** (`active`, `inactive`, `locked`, `suspended`), or **Process Password Reset Requests**.
4. **Best Practice:** Assign one account per individual staff member so Maker-Checker segregation (`Officer ≠ Manager`) and Cashier cash-drawer accountability work accurately.

### 3.2 Process 2 — Managing Role Permissions (`Roles & Permissions`)
1. Open **MIS Admin → Roles & Permissions** (`roles-permissions.php`).
2. Select a role to inspect its granular permission matrix (e.g., `fee.manage`, `billing.bulk.process`, `billing.bulk.approve`, `payment.collection`, `cashier.void.request`, `payment.reconciliation.process`).
3. Toggle permissions only in accordance with institutional Segregation of Duties policy and click **Save Permissions**.

### 3.3 Process 3 — Configuring PayMongo Integration (`Online Payment Integration`)
1. Open **MIS Admin → Online Payment Integration** (`online-payment-integration.php`).
2. Choose the active **Environment** (`Live` for production student payments, `Test` for staging/QA).
3. Enter your **PayMongo Public Key**, **Secret Key**, and **Webhook Signing Secret**.
4. Enable or disable supported student payment channels (**QR Ph**, **GCash**, **Maya**, **Card**).
5. Save settings — all secret credentials are stored securely and configuration changes are recorded in `payment_settings_audit`.

### 3.4 Process 4 — Configuring Google Cloud Vision OCR (`Google OCR Integration`)
1. Open **MIS Admin → Google OCR Integration** (`google-ocr-integration.php`).
2. Configure the Google Cloud Vision REST API credentials, enable/disable OCR scanning, and monitor monthly scan usage against quota limits.
3. **Important Policy:** Google OCR is strictly **Manual-Trigger Only** and **Read-Only Evidence**. It never auto-approves payments or auto-fills Accounting-verified inputs.

### 3.5 Process 5 — Monitoring Security & Audit Trails (`Security Monitoring` & `Overview`)
1. Open **MIS Admin → Security Monitoring** (`security-monitoring.php`) to inspect failed login attempts, locked accounts, API rate limits, and immutable `activity_logs`.
2. Open **MIS Admin → Overview** (`overview.php`) for high-level system health without exposing restricted financial mutation actions.

---

## 4. Portal 2 — Accounting Admin Manual

**Purpose:** Set up foundational academic calendars, tuition/fee structures, school merchandise catalog/inventory, and online convenience fee policies **before** Officers can bill students or Cashiers can sell items.

### 4.1 Dashboard — Term Readiness Overview (`dashboard.php`)
1. Upon login, review the **Fee Setup & Term Readiness** dashboard.
2. Select an **Academic Term** from the top selector to check:
   - Total **Academic Terms** (Open / Upcoming)
   - **Active Fee Groups** in the catalogue
   - **Groups Missing Active Schedule** (groups that still need published rates for the selected term)
   - **Draft Schedules** pending activation
   - **Catalogue Checks** (Active Program Codes, Online Fee Policy, School Sales Low-Stock Alerts)
3. Click **Go to Fee Setup** to jump directly into configuration.

---

### 4.2 Process 1 — Fee Setup (`Fee Setup` — Strict Process-First Order: 1 → 2 → 3)

> **Workflow Rule:** Always follow the numbered tab sequence: **1. Academic Terms → 2. Fee Catalogue → 3. Fee Schedule**. You cannot publish a term fee schedule until an Academic Term and Fee Groups exist.

#### Step 1 — Academic Terms (`Tab 1: 1. Academic Terms`)
1. Click **Add Academic Year** (e.g., `2026-2027`) and save.
2. Under the academic year card, click **Add Term** to create **1st Semester**, **2nd Semester**, or **Summer** with start and end dates.
3. Transition the term status through its controlled lifecycle:
   - `UPCOMING` → Prepare fee schedules safely before enrollment starts.
   - `OPEN` → Active term; Officers can now generate student billings and Cashiers/Students can pay.
   - `CLOSED` → Term billing locked; prevents accidental new charges.
   - `ARCHIVED` → Historical read-only archive.

#### Step 2 — Fee Catalogue (`Tab 2: 2. Fee Catalogue`)
1. Click **Add Group** to create fee categories organized visually into two dedicated cards:
   - **Academic Groups** (e.g., Tuition Fee, Laboratory Fee, Miscellaneous Fee)
   - **Non-Academic Groups** (e.g., RFID / Student ID, Library / Cultural / Other Fixed Institutional Fees)
2. Specify each group's **Required** fields (Group Name, Category Type, Billing Basis: `Fixed` vs. `Per-Unit`, Allocation Priority, One-Time vs. Per-Term behavior) and **Optional** notes.
3. Inside each group card, click **Add Breakdown Line** to define line items (e.g., Registration Fee, Medical/Dental Fee, Computer Lab Fee).
4. Use **More → Program Codes** to register valid academic course/program codes (e.g., `BSIT`, `BSCS`, `BSHM`) and **More → Set Payment Priority** to verify the allocation waterfall order (e.g., `RFID → Misc → Lab → Tuition`).

#### Step 3 — Fee Schedule (`Tab 3: 3. Fee Schedule`)
1. Select the target **Academic Term** from the sticky Term Bar.
2. For each Fee Group, click **Create Draft** (or click **Copy Schedule** in the header to clone rates from a previous term).
3. Configure **Applicability Scope**:
   - **Programs:** All Programs or specific Program Codes.
   - **Year Levels:** All Year Levels or specific levels (1st–4th Year).
   - **Line-Item Narrowing (Optional):** Restrict individual breakdown lines to narrower subsets if needed.
4. Enter exact peso amounts for every breakdown line (validated strictly against non-negative centavo format).
5. Review totals and click **Activate Schedule**. Once active, rates become **immutable** and immediately available to Accounting Officers in **Ready-to-Bill** and **Individual Billing**.

---

### 4.3 Process 2 — School Item Configuration (`School Item Configuration` — Process-First Order: 1 → 2 → 3)

> **Workflow Rule:** Configure Non-Academic School Sales items strictly in order: **1. Product Categories → 2. Items & Pricing → 3. Inventory & Stock**.

#### Step 1 — Product Categories (`Tab 1: 1. Product Categories`)
1. Fill out **Category Code** (`Required`), **Category Name** (`Required`), and **Sort Order** (`Optional`).
2. Click **Create Category** (e.g., *Uniforms*, *Books*, *ID & Lanyards*, *Merchandise*).

#### Step 2 — Items & Pricing (`Tab 2: 2. Items & Pricing`)
1. Click **New Draft Item** in the header.
2. Complete **Required** fields: Category, Item Type, Item Code, Item Name, Applicability (`All Students` or filtered by Course/Year).
3. Add **Variants** (e.g., *Small*, *Medium*, *Large*, *Standard*) with optional **SKU / Barcode** for fast Cashier scanning.
4. Set an **Official Effective Price (₱)** for each variant.
5. Verify readiness checks (Active Category + Active Variant + Active Price + Applicability) and click **Activate Item** so it appears in the Cashier School Sales POS.

#### Step 3 — Inventory & Stock (`Tab 3: 3. Inventory & Stock`)
1. Review the **Inventory & Stock Movement Ledger** table showing all item variants, current **On Hand** stock, and **Low Threshold** alert levels.
   - *Note:* If the table shows *"No school item variants found"*, create at least one item and variant in **Step 2** first.
2. Click a variant row to select it into the **Stock Movement Action** form.
3. Choose **Action** (`Required`, e.g., `Stock-In (+Qty)` for supplier deliveries or `Adjustment`), enter **Qty / Delta** (`Required`), optionally set a **Low Threshold** (`Optional`), enter a **Reason** (`Required`, e.g., `Supplier delivery DR #4092`), and click **Post Movement**.
4. Click **Ledger** on any variant to audit its complete append-only stock movement history. Toggle **Low Stock Only** to filter items needing replenishment.

---

### 4.4 Process 3 — Online Fee Policy (`Fee Policies`)
1. Open **Accounting Admin → Fee Policies** (`payment-fee-policy.php`).
2. Select institutional responsibility for online PayMongo gateway processing fees:
   - **Absorb by School:** Student pays only assessed tuition/fees; school absorbs gateway fee.
   - **Pass to Student:** Gateway processing fee is transparently added to the student's online checkout total.
3. Click **Save Policy**. Every change is permanently logged in the Policy Audit History table.

---

## 5. Portal 3 — Accounting Officer Manual

**Purpose:** Run day-to-day billing operations, investigate and verify student payment concerns, reconcile AUB bank statements, issue Statements of Account (SOA), and submit financial adjustment / student credit requests for Manager approval.

### 5.1 Officer Dashboard (`dashboard-integrated.php`)
1. Select the **Academic Year** and **Semester** in the top **Term Bar** and click **Refresh** to update operational metrics.
2. Monitor the unified 2-column operational workspace:
   - **Left Column:** Active **Work Queue** (concerns, unbilled students, pending tasks) and **Recent Activity**.
   - **Right Column:** **Quick Actions**, **Attention Required** alerts, and **My Bulk Generation Summary** (OR-05 runs).

---

### 5.2 Process 1 — Student Billing & Invoicing (`student-billing-invoicing.php`)

#### Tab 1: Bulk Billing (Ready-to-Bill · `OR-05`)
1. Verify the active **Open Academic Term** pill in the header.
2. Filter eligible students by Student Type (`New`, `Transferee`, `Returning`, `Continuing`, `All`) or use **View Needs attention** / **Supplemental / Add new fees** (for mid-term fee additions).
3. Select target course/year groups and click **Preview selected** or **Preview all** (read-only — writes zero financial records).
4. In the Preview dialog:
   - Verify total student count and total assessed centavos.
   - Optionally place specific students on **Hold** with a reason.
   - Click **Submit for Manager Approval**. The run transitions to `SUBMITTED` and notifies the Accounting Manager.
5. **If Returned by Manager (`RETURNED`):** Inspect the Manager's remarks in the Bulk Runs table, click **Resubmit** after adjustments, or **Cancel**.
6. **Once Approved (`APPROVED_PENDING_POSTING`):** Click **Post** on the approved run to commit canonical billings and immutable fee snapshots.
   - **Automatic Student Notification:** Immediately upon posting (both initial enrollment billing and mid-term supplemental fees), the system automatically sends an **in-portal bell notification**, an **SMTP billing email**, and a **signed Student Portal webhook (`payment.billing_posted`)**.

#### Tab 2: Individual Student Billing
1. Search a student by **Student Number** or **Full Name**.
2. Click **Preview Published Schedule** to inspect applicable active fees for the open term.
3. Click **Generate / Append Billing** and confirm. Once posted, click **View SOA** to open the student's printable Statement of Account.

#### Tab 3: Student Credit Applications (`G-3`)
1. Search for a student with an available **Overpayment Credit Balance**.
2. Select the target unpaid billing/fee item, enter the exact credit amount to apply, provide supporting remarks, and click **Submit to Accounting Manager**.
3. Once approved by the Manager, the credit is automatically applied to the student's billing and emits `payment.credit_updated`.

---

### 5.3 Process 2 — Payment Concern Review (`payment-concern-portal.php` — Phase 3B)

#### Step A — Managing Your On-Duty Status (With Unselect -> Offline)
- At the top-right header, your live duty status pill displays `Available`, `Busy`, or `Offline`.
- Click **Available** to enter the automatic FIFO assignment queue (unassigned concerns will auto-assign to you).
- Click **Busy** when actively investigating and pausing new auto-assignments.
- **Unselect to go Offline:** Click whichever duty button is currently highlighted (**Available** or **Busy**) **a second time** to unselect it and return to **Offline**. Existing concerns assigned to you remain safely in your queue, while new incoming concerns will not auto-assign to you.

#### Step B — Filtering & Reviewing a Concern
1. Use the unified **Search & Queue Filter Toolbar** (`All Queue`, `Assigned to Me`, `Unassigned Queue`, `SLA At-Risk`).
2. Click **Review** on any concern row to open the split-screen Phase 3B Workspace:
   - **Left Panel — Receipt Image & Manual OCR:**
     - Use **Zoom In / Zoom Out / 100%** and **Download** to inspect the student's uploaded proof of payment.
     - Optionally click **Run Google Vision OCR Scan** to extract read-only reference/amount suggestions. *(OCR never auto-fills verified fields.)*
   - **Right Panel — Verification & Workflow Controls:**
     1. **Accounting-Verified Details (Manual Entry Only):** Type the exact **Verified Amount**, **Authoritative AUB Reference No.**, **Payment Channel**, **Verified Payment Date**, and **Bank Verification Notes**, then click **Save Verified Details**.
     2. **AUB Bank Transaction Search & Link:** Search unmatched imported AUB CSV rows by reference/amount and click **Link Row**, OR click **Confirm No Match (Needs Manual Verification)** if the statement was checked with no match.
     3. **Apply Unposted Bank-Verified Payment to Billing:** Select the student's billing record, check the review confirmation box, and click **Apply to Billing** to post the verified payment cleanly to the ledger.
     4. **Workflow Actions:**
        - **Request Info** → Transitions to `Waiting for Student` (pauses SLA clock; notifies student to reply/re-upload receipt).
        - **Wait Bank** → Transitions to `Waiting for Bank Verification` (pauses SLA clock pending next AUB CSV upload).
        - **Record Financial Correction (`OR-03`)** → Opens the dedicated OR-03 modal when an already-posted financial record requires a compensating adjustment (routes to Accounting Manager for independent approval).
        - **Reassign / Escalate** → Transfers ownership or escalates complex cases.
        - **Resolve / Reject / Reopen** → Closes the investigation with mandatory audit notes and automatically pushes `payment.concern_updated` to the Student Portal.

---

### 5.4 Process 3 — AUB Bank Reconciliation (`bank-reconciliation.php`)
1. Click **Import AUB CSV Statement** and upload the authoritative bank deposit CSV file.
2. Select the imported statement from the list and filter rows by reconciliation status (`Unmatched`, `Matched`, `Exception`, `Not Applicable`).
3. Click **Review** on an unmatched bank row:
   - Evaluate candidate system payments/concerns (exact centavo discrepancy check).
   - Click **Confirm Match** to link the bank credit row, or log an investigation exception / mark as `Not Applicable` (for non-student deposits).
4. Click **Export Exceptions CSV** if an offline audit report is needed, or **Complete Statement** once all rows are reconciled.

---

### 5.5 Process 4 — Payment History Ledger & View SOA
- **Payment History** (`payment-history-ledger-system.php`): Filter institutional payment history by Student, Date Range, Payment Channel, or Status; sort columns; inspect applied allocation breakdowns; or click **Export Excel**.
- **View Statement of Account** (`view-soa.php`): Inspect original assessments, OR-03 debit/credit adjustments, G-3 credits, payment allocations, and click **Print SOA** for a clean formatted hardcopy.

---

## 6. Portal 4 — Accounting Manager Manual

**Purpose:** Provide institutional financial oversight, execute independent Maker-Checker approvals across all high-impact workflows, audit separated Academic vs. Non-Academic cash reports, and monitor payment concern SLAs in read-only mode.

### 6.1 Financial Oversight Dashboard (`accounting_manager/dashboard.php`)
1. Select an **Academic Term** and **Reporting Period** (`Today`, `This Week`, `This Month`, `This Year`, or `Custom Range`).
2. Review the 6 plain-English KPI cards:
   - **Walk-In Cash Payments** (Cashier Desk collections)
   - **Online QR Ph Payments** (Verified PayMongo PayMongo QR Ph / online collections)
   - **Total Tuition & Fee Collections** (Combined verified academic collections)
   - **Bank Transfer Payments (AUB)** (Verified & matched AUB bank transfers)
   - **Unpaid Student Balances** (Remaining tuition & fees due for the selected term)
   - **Collection Rate** (Collected ÷ Net Assessed %)
3. Review **Assessment vs. Collections Progress**, **Collection by Fee Category**, **Payment Methods Distribution**, **Collection Movement** chart, **School Sales Summary** (strictly separated), and **Recent Verified Collections** (click **Full History** for complete ledger).

### 6.2 Process 1 — Maker-Checker Approval Queues (`Pending Approvals & Task Reminders`)
Click the top-right **Pending ↓** jump pill or scroll to the **Pending Approvals** cards at the bottom of the dashboard:

| Approval Queue | Code | Action Workflow |
|---|---|---|
| **Bulk Billing Approvals** | `OR-05` | Opens `bulk-billing-approvals.php`. Inspect submitted Officer runs, review cohort student totals, and click **Approve** (`APPROVED_PENDING_POSTING`) or **Return with Remarks** (`RETURNED`). |
| **Billing Corrections** | `OR-03` | Opens modal showing requested effective amount, supporting AUB/voucher reference, and Officer reason. Click **Approve** (posts compensating `billing_adjustments` entry) or **Reject**. |
| **School Sale Voids** | `OR-04` | Opens modal showing Cashier's full-line void request and reason. Click **Approve** (unlocks Cashier cash refund execution) or **Reject**. |
| **Student Credit Requests** | `G-3` | Opens modal for Officer credit-application requests and Cashier cash-refund requests. Click **Approve** or **Reject** with documented remarks. |
| **Escalated Cash Discrepancies** | `SS-BR-11` | Opens modal for School Sales daily closings escalated by Officers due to cash overage/shortage. Enter mandatory **Resolution Remarks** and click **Resolve & Log**. |

> **Security Rule:** Every approval modal enforces strict Maker-Checker separation (`approver_id ≠ requester_id`) and logs an immutable audit record.

### 6.3 Process 2 — Collection Reporting & School Sales Cash Reconciliation (`collection-reporting-integrated.php`)
1. Filter **Academic Collections** by Date From/To, Academic Year, Semester, Channel, Status, Fee Category, or Student Search, and click **Export Excel** or run quick report templates.
2. Scroll to **School Sales & Daily Cash Reconciliation Report (Non-Academic)**:
   - Use the compact side-by-side **From** and **To** date pickers and click **Refresh**.
   - Review **Gross Cash Sales**, **Approved Cash Refunds**, **Net School Sales Cash**, and the **Daily Closings** verification table.

### 6.4 Process 3 — Read-Only Payment Concerns Oversight (`payment-concern-portal.php`)
1. Monitor the **SLA At-Risk / Breached (> 3 days)** and **On-Duty Officers Available** oversight chips plus the 4 SLA KPI cards.
2. Filter concerns via the single-row **Search**, **Status Filter**, and **Refresh** bar.
3. Click **Inspect Read-Only** on any concern to open the structured slide-over **Concern Investigation Summary** drawer (showing student metadata, SLA status, OCR/verification status, and audit timeline with zero mutation risk).

---

## 7. Portal 5 — Cashier Manual

**Purpose:** Collect walk-in academic cash payments, process cash-only school item sales, issue printable Official Receipts (OR), submit Daily Cash Closings, handle damaged/returned stock inspections, and execute Manager-approved refunds.

### 7.1 Cashier Dashboard (`cashier/dashboard.php`)
1. Switch the **Reporting Period** (`Today`, `This week`, `This month`, `This year`) to track your personal walk-in collections.
2. Use the **Quick Actions** panel for 1-click navigation to:
   - **Collect Academic Payment**
   - **School Sales POS**
   - **Daily Cash Closing**
   - **Voids & Credit Refunds**
   - **Transaction History**
3. Use **Student Quick Lookup** to check a student's outstanding balance and unpaid categories before starting a transaction.

---

### 7.2 Process 1 — Walk-In Academic Cash Collection (`payment-collection-portal.php`)
1. Ensure the **Academic Payments** tab is active.
2. **Step 1 — Search Student Record:** Type the Student Number or Full Name and click **Find** (or select from live suggestions).
   - If the student has multiple unpaid terms, choose the correct term from **Select Unpaid Term Billing**.
   - Review **Current Balance Due**, **Authoritative Adjustments & Credits (OR-03 / G-3)**, and **Unpaid Fees by Category**.
3. **Step 2 — Receive Payment & Issue OR:**
   - Select **Payment Context**:
     - `General / Full Payment` (covers all fees in priority order including Tuition)
     - `Enrollment Priority` (`RFID → Misc → Lab`)
     - `Designated Category` (allocates strictly to one chosen category)
   - Enter **Amount Applied to Balance (₱)** or click **Quick Amount** buttons (`Exact`, `Enrollment Min`, `+₱100..+₱1,000`, `Clear`).
   - Review the **Live Allocation Waterfall Preview** showing exactly which fee items receive centavos.
   - Enter **Cash Received (₱)** (or click `Exact Cash` / denomination buttons) and check the **Change / Excess Calculation** bar.
   - Click **Complete Payment & Print OR**, double-check all figures in the **Review Cash Payment** modal, and click **Confirm & Process Payment**.
4. The printable **Cashier Payment Receipt (`print-receipt.php`)** opens automatically with server-generated sequential OR #, **Print Student Copy**, and **Return to Counter** buttons. *(Reprints are automatically watermarked `REPRINT — NOT VALID AS ORIGINAL`.)*

---

### 7.3 Process 2 — Cash-Only School Sales POS (`payment-collection-portal.php?view=school-items`)
1. Switch to the **School Items** tab.
2. **Step 1 — Student:** Enter Student Number and click **Find**. Only school items approved and eligible for that student's course/year will load.
3. **Step 2 — Approved School Items:**
   - Search by name or scan an item's **SKU / Variant Code + Enter** to auto-increment cart quantity.
   - Stock badges (`In Stock`, `Low Stock`, `Out of Stock`) automatically prevent overselling tracked items.
   - Enter **Cash Received (₱)** (or use **Quick Tender** `Exact` / `+₱100..+₱1,000` / `Clear`), verify **Change**, and click **Complete Sale & Issue OR**.

---

### 7.4 Process 3 — Daily Cash Closing, Damage & Return Inspection (Below School Sales POS)

#### A. Daily Cash Closing (`SS-BR-11`)
1. At start of shift, verify **Business Date**, enter **Opening Cash (₱)**, and click **Open Daily Shift**.
2. At end of shift, select your open shift row (**Select to Close**) to view the **Live Closing Preview** (`Expected Cash = Opening Cash + Live Cash Sales − Approved Voids`).
3. Expand the **Cash Drawer Denomination Counter (PHP Bills & Coins)** to count physical bills/coins (auto-calculates **Actual Counted Cash** and live **Balanced / Short / Over Variance**).
4. Enter **Remarks** *(mandatory if any variance is detected)* and click **Submit Daily Closing**. An Accounting Officer independently verifies the closing (or escalates discrepancies to the Accounting Manager).

#### B. Report Damaged / Discrepant Stock (`SS-BR-06`)
1. Enter **Variant ID**, **Qty**, and **Reason**, then click **Log Damage**. Stock is deducted immediately on the append-only inventory movement ledger.

#### C. Physical Return Inspection (`SS-BR-10` — After Manager-Approved Void)
1. Select an executed void from **Executed Void Picker (Auto-Fill)** (automatically fills Void ID, Variant ID, and Qty).
2. Choose **Inspection Result**:
   - `RESELLABLE (Restock)` → Automatically restores inventory stock.
   - `Damaged / Non-Resellable (No Restock)` → Logs condition without restocking.
3. Enter mandatory **Inspection Notes** and click **Record Inspection**.

---

### 7.5 Process 4 — School Sale Voids (`OR-04`) & Student Credit Cash Refunds (`G-3`) (`school-sale-void-requests.php`)
- **Tab 1 — School Sale Voids (`OR-04`):**
  1. Locate the completed School Sale line under **Eligible School Sale Lines**, enter a mandatory reason, and click **Request void**.
  2. Wait for Accounting Manager approval (`Approved`).
  3. Under **My Void Requests**, click **Execute cash refund** to physically disburse cash and generate an immutable Refund Slip & line reversal.
- **Tab 2 — Student Credit Refunds (`G-3`):**
  1. Search for a student with refundable Student Credit, select them, enter **Refund Amount**, **Supporting Ref / OR #**, and **Reason**, then click **Submit Refund Request to Manager**.
  2. Once **Approved**, enter the physical cash voucher / slip number and click **Execute Cash Refund**.

### 7.6 Process 5 — Walk-In Transaction History (`walk-in-transaction-history.php`)
- Filter your personal completed walk-in academic payments and school sales by keyword, period, status, or page size; click **Apply filters** / **Reset**, reprint receipts, or click **Export Excel**.

---

## 8. Connected External Providers & Services

These external providers are already integrated into the PMS backend:

| Provider | Direction | Trigger & Purpose | Security / Operational Rule |
|---|---|---|---|
| **PayMongo Gateway** | Bi-directional (REST + Webhook) | Student online checkout (`QR Ph`, `GCash`, `Maya`, `Card`) and live `payment.paid` webhook settlement | HMAC webhook signature verification; strict `test` vs. `live` isolation (test payments never enter official reports) |
| **Google Cloud Vision OCR** | Outbound REST | Officer clicks **Run Google Vision OCR Scan** inside Payment Concern modal | Strictly manual trigger; read-only evidence; never overwrites or pre-fills verified fields |
| **AUB Bank Statement CSV** | File Upload (Officer) | Officer uploads bank CSV in **Bank Reconciliation** | Authoritative proof for bank transfer matching and concern verification |
| **SMTP Email Relay** | Outbound SMTP (`includes/mail.php`) | Automatic billing notifications (new & mid-term fees) and account security/OTP emails | Cleanly no-ops if SMTP env/settings are unconfigured; bulk runs (>3 students) spill asynchronously to outbox |

---

## 9. Ready-to-Connect External Integrations (Cross-Group Systems)

All cross-group subsystems connect strictly through the **Strangler REST API Gateway (`/api/v1/index.php`)** and **Outbound Signed Webhooks**. **Direct cross-group database queries are strictly prohibited.**

### 9.1 Authentication Contract (`S0-7` HMAC-SHA256)
Every external API request must send:
- `X-Client-Id`: Assigned service key ID (configured in `PAYMENT_SERVICE_KEYS`)
- `X-Timestamp`: Current Unix timestamp (valid within ±300 seconds)
- `X-Correlation-Id`: Lowercase UUID v4 trace ID
- `Idempotency-Key`: Unique key required on all `POST` write requests
- `X-Student-Ref`: Canonical `student_number` (required for `student:self` endpoints; path/body student IDs are never trusted)
- `X-Signature`: `v1=<hex_hmac_sha256>` over:
  ```text
  PMS-HMAC-v1\nMETHOD\nPATH_WITH_QUERY\nTIMESTAMP\nSHA256(RAW_BODY)\nIDEMPOTENCY_KEY\nSTUDENT_REF
  ```

---

### 9.2 Integration 1 — Student Portal (`khnny/sms2-student-portal`) *[Ready to Connect]*

#### Inbound Student Portal APIs (`/api/v1/me/payments/*`)
| Module | Endpoint | End-User Capability on Student Portal |
|---|---|---|
| **Account Balance & SOA** | `GET /api/v1/me/payments/summary` | Multi-term authoritative balance, separate Student Credit pool, enabled payment channels, active environment, unexpired pending intents |
| **Account Balance & SOA** | `GET /api/v1/me/payments/soa/{billingId}` | Full Statement of Account including OR-03 adjustments, G-3 credits, and verified payments |
| **Payment History** | `GET /api/v1/me/payments/history` | Official verified payments (zero sandbox leak), pending/expired online attempts, and completed school sales net of OR-04 voids |
| **Payment History** | `GET /api/v1/me/payments/receipt/{type}/{id}` | Structured digital receipt for `payment` or `cash_sale` with allocation/refund disclosures |
| **Online Payment** | `POST /api/v1/me/payments/checkout` | Creates PayMongo checkout (`qrph`, `gcash`, `maya`, `card`) with exact OR-03/G-3 balance validation and two-phase reservation |
| **Online Payment** | `GET /api/v1/me/payments/checkout/{ref}/status` | Live checkout status polling with automatic expiry sweep |
| **Online Payment** | `POST /api/v1/me/payments/checkout/{ref}/cancel` | Cancels an unpaid `Pending` checkout attempt |
| **Payment Concerns** | `GET /api/v1/me/payments/concerns` | Lists student's Phase 3B payment concerns, SLA status, and `can_reply` flag |
| **Payment Concerns** | `GET /api/v1/me/payments/concerns/{concernId}` | Student-safe concern detail, latest Officer request, safe receipt metadata, and timeline |
| **Payment Concerns** | `POST /api/v1/me/payments/concerns` | Submits new concern + optional base64 receipt image (`JPEG`/`PNG`/`WebP`, ≤ 5 MB, stored in private DB storage) |
| **Payment Concerns** | `POST /api/v1/me/payments/concerns/{concernId}/reply` | Sends student response + optional replacement receipt when concern status is `Waiting for Student` |

#### Outbound Student Portal Webhooks (`POST /webhook.php`)
Configure `STUDENT_PORTAL_WEBHOOK_URL` and `STUDENT_PORTAL_WEBHOOK_SECRET` in PMS environment settings. PMS pushes signed JSON events (`X-SMS2-Timestamp` + `X-SMS2-Signature: sha256=HMAC(timestamp + "." + rawBody, secret)`):
- **`payment.billing_posted`** — Triggered when initial enrollment billing or a **new mid-term fee** is billed to the student (updates student's in-portal notifications immediately).
- **`payment.verified`** — Triggered when a walk-in cash, QR Ph, or bank-verified payment is officially posted.
- **`payment.concern_updated`** — Triggered when an Accounting Officer requests info, resolves, rejects, or reopens a concern.
- **`payment.credit_updated`** — Triggered when an approved Student Credit application or refund is posted.

---

### 9.3 Integration 2 — Registrar System *[Ready to Connect]*
| Endpoint | Scope | Process Flow |
|---|---|---|
| `POST /api/v1/registrar/students/sync` | `enrollment:events:write` | Syncs authoritative student master profile (`student_number`, full name, course, year level, enrollment status) into PMS `students` table. |
| `GET /api/v1/registrar/students/{studentRef}/financial-clearance` | `billing:students:read` | Returns real-time authoritative financial clearance status (`cleared`, remaining balance, unpaid terms) so Registrar can release grades, TOR, or enrollment clearance. |

---

### 9.4 Integration 3 — Enrollment System *[Ready to Connect]*
| Endpoint | Scope | Process Flow |
|---|---|---|
| `POST /api/v1/enrollment/payment-step-events` | `enrollment:events:write` | Notifies PMS of enrollment progression steps and verifies Enrollment Priority / minimum downpayment settlement to unlock official enrollment confirmation. |

---

## 10. End-to-End Operational Lifecycle Flows

### Lifecycle A — New Semester Setup → Bulk Billing → Student Auto-Notification
```mermaid
flowchart LR
    A["1. Accounting Admin\nOpen Academic Term\n& Activate Fee Schedule"] --> B["2. Accounting Officer\nPreview & Submit\nBulk Run (OR-05)"]
    B --> C{"3. Accounting Manager\nApprove Run?"}
    C -- "Return w/ Remarks" --> B
    C -- "Approved" --> D["4. Accounting Officer\nPost Approved Run\n(Immutable Snapshots)"]
    D --> E["5. PMS Notifier & Outbox\nIn-App Bell + SMTP Email\n+ Signed Webhook"]
    E --> F["6. Student Portal\n(Ready to Connect)\nShows New Billing & SOA"]
```

### Lifecycle B — Disputed Bank Transfer (Payment Concern Phase 3B)
```mermaid
flowchart LR
    S["1. Student Portal\nSubmit Concern +\nReceipt Image (<=5MB)"] --> O["2. Accounting Officer\n(On-Duty FIFO Queue)\nReview Image & Optional OCR"]
    O --> R["3. AUB Bank Recon\nSearch & Link AUB Row"]
    R -- "Matched" --> P["4. Apply Verified Payment\nto Student Billing"]
    R -- "Already Posted Error" --> M["4b. Submit OR-03 Correction\n-> Manager Approves"]
    P --> C["5. Resolve Concern\n-> Webhook payment.concern_updated"]
    M --> C
```

### Lifecycle C — School Item Sale → Return Void (`OR-04`) → Inspection → Daily Closing
```mermaid
flowchart LR
    A["1. Accounting Admin\nCreate Category, Item,\nPrice & Stock-In"] --> B["2. Cashier POS\nSell Item (Cash-Only)\n& Print Sales Invoice"]
    B --> C["3. Optional Return:\nCashier Requests Void (OR-04)\n-> Manager Approves"]
    C --> D["4. Cashier Executes\nCash Refund & Records\nReturn Inspection (SS-BR-10)"]
    B --> E["5. End-of-Shift:\nCashier Submits Daily Closing\n(Denomination Counter)"]
    D --> E
    E --> F["6. Officer Verifies Closing\n(Or Escalates Discrepancy\nto Manager)"]
```

---

## 11. Troubleshooting, Guardrails & FAQ

| Issue / Question | Cause & Resolution |
|---|---|
| **"No school item variants found" in Step 3 Inventory & Stock** | No school items or variants have been created yet in **Step 2 (`Items & Pricing`)**. Create a Category (Step 1) and an Item + Variant (Step 2) first, then return to Step 3 to Stock-In. |
| **Cannot create a Fee Schedule in Fee Setup** | No Academic Term exists yet, or no Active Fee Groups exist. Complete **Step 1 (Academic Terms)** and **Step 2 (Fee Catalogue)** before Step 3 (Fee Schedule). |
| **Officer wants to turn off Available / Busy status** | Click the currently active status button (**Available** or **Busy**) a second time. Your duty status resets cleanly to **Offline** without removing your already-assigned concerns. |
| **Manager cannot approve a Bulk Run / Correction / Void** | Segregation of Duties (`Maker ≠ Checker`) blocks self-approval. Ensure the approving Accounting Manager account is different from the requesting Officer/Cashier account. |
| **Cashier cannot submit Daily Cash Closing** | When counted actual cash differs from expected cash (variance ≠ ₱0.00), **Remarks** become mandatory. Enter an explanation of the shortage/overage before clicking **Submit Daily Closing**. |
| **Student receipt upload rejected via `/api/v1/me/payments/concerns`** | Only valid image files (`JPEG`, `PNG`, `WebP`) verified by magic bytes up to **5 MB** are accepted. PDFs or oversized images return `422`. |
| **Updated UI styles or buttons don't show right after deployment** | Perform a hard browser refresh (`Ctrl + Shift + R`) to clear cached CSS/JS assets. |
| **Where are the architecture & system diagrams?** | See `docs/diagrams/SMS2_PMS_ALL_DIAGRAMS_MASTER.drawio` (all 17 tabs in one draw.io file) and individual `.drawio` files in `docs/diagrams/`. |
