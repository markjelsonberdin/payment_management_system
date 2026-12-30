<?php
declare(strict_types=1);

/**
 * Single source of truth for the Per-Portal Hybrid User Guide.
 *
 * Supplies plain-English, role-scoped workflows, field rules, button/status
 * explanations, troubleshooting tips, and cross-portal handoff notes for both
 * the in-page Slide-Over Help Drawer and the Full Printable Portal Manual.
 */
final class PaymentUserGuideRegistry
{
    /** @return list<string> */
    public static function portalKeys(): array
    {
        return ['accounting_admin', 'accounting_manager', 'accounting_officer', 'cashier'];
    }

    /** @return array<string, mixed>|null */
    public static function getPortal(string $portalKey): ?array
    {
        $all = self::allPortals();
        return $all[$portalKey] ?? null;
    }

    /** @return array<string, mixed>|null */
    public static function getPage(string $portalKey, string $pageKey): ?array
    {
        $portal = self::getPortal($portalKey);
        if ($portal === null) {
            return null;
        }
        return $portal['pages'][$pageKey] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    public static function allPortals(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }

        $cache = [
            'accounting_admin' => self::accountingAdminPortal(),
            'accounting_manager' => self::accountingManagerPortal(),
            'accounting_officer' => self::accountingOfficerPortal(),
            'cashier' => self::cashierPortal(),
        ];

        return $cache;
    }

    /** @return array<string, mixed> */
    private static function accountingAdminPortal(): array
    {
        return [
            'portal_key' => 'accounting_admin',
            'portal_name' => 'Accounting Admin Portal',
            'role_badge' => 'Accounting Admin',
            'tagline' => 'Set up academic terms, tuition and fee schedules, online payment fee rules, and school store items before billing begins.',
            'required_permission' => 'report.admin_dashboard.view',
            'home_url' => '/modules/payment/pages/accounting_admin/dashboard.php',
            'workflow_order' => [
                [
                    'step' => 1,
                    'title' => 'Create & Open Academic Term',
                    'summary' => 'Add the Academic Year and Semester first in Fee Setup before setting any fee rates.',
                    'page_key' => 'fee_setup',
                ],
                [
                    'step' => 2,
                    'title' => 'Organize Fee Catalogue Groups',
                    'summary' => 'Group your Academic (Tuition & Misc) and Non-Academic fees into clear categories.',
                    'page_key' => 'fee_setup',
                ],
                [
                    'step' => 3,
                    'title' => 'Publish Term Fee Schedule',
                    'summary' => 'Enter exact peso rates per fee group and activate the schedule so Officers can bill students.',
                    'page_key' => 'fee_setup',
                ],
                [
                    'step' => 4,
                    'title' => 'Set Online Payment Fee Policy',
                    'summary' => 'Decide whether online gateway convenience fees are passed to students or absorbed by the school.',
                    'page_key' => 'fee_policy',
                ],
                [
                    'step' => 5,
                    'title' => 'Configure School Items & Opening Stock',
                    'summary' => 'Create categories, items/variants with official prices, and post opening stock deliveries.',
                    'page_key' => 'school_sales_catalog',
                ],
                [
                    'step' => 6,
                    'title' => 'Verify Term Readiness',
                    'summary' => 'Check the Readiness Dashboard to confirm zero active groups are missing a published schedule.',
                    'page_key' => 'dashboard',
                ],
            ],
            'pages' => [
                'dashboard' => [
                    'title' => 'Fee Setup & Term Readiness',
                    'subtitle' => 'Monitor whether academic terms, tuition rates, fee policies, and school item stock are ready for operations.',
                    'url' => '/modules/payment/pages/accounting_admin/dashboard.php',
                    'access_mode' => 'Setup Overview',
                    'purpose' => 'Gives you a single checklist view of your selected academic term so you can spot missing fee schedules, draft rates, or low-stock school items before enrollment starts.',
                    'when_to_use' => 'Open this page at the start of every semester and whenever you update fee schedules or school store stock.',
                    'steps' => [
                        [
                            'title' => 'Select the Academic Term',
                            'detail' => 'Use the Academic Term dropdown at the top bar to switch between Open, Upcoming, or Closed terms.',
                            'required_fields' => ['Academic Term'],
                            'optional_fields' => [],
                        ],
                        [
                            'title' => 'Review the 4 Readiness Cards',
                            'detail' => 'Confirm Academic Terms count, Active Fee Groups, Groups Missing Active Schedule (target is 0), and Draft Schedules waiting for activation.',
                            'required_fields' => [],
                            'optional_fields' => [],
                        ],
                        [
                            'title' => 'Check Selected-Term Readiness & Catalogue Checks',
                            'detail' => 'Inspect every listed fee group to see which ones still need breakdown amounts or activation, and review low-stock alerts on the right card.',
                            'required_fields' => [],
                            'optional_fields' => [],
                        ],
                        [
                            'title' => 'Jump Straight to Setup',
                            'detail' => 'Click Go to Fee Setup or Configure Fee Setup to fix any missing schedule or draft immediately.',
                            'required_fields' => [],
                            'optional_fields' => [],
                        ],
                    ],
                    'statuses_and_buttons' => [
                        ['label' => 'Open', 'meaning' => 'The academic term is active; Accounting Officers can bill students and Cashiers/Students can pay.'],
                        ['label' => 'Upcoming', 'meaning' => 'Safe preparation mode; you can build and review schedules before students are billed.'],
                        ['label' => 'Closed', 'meaning' => 'Historical term; no new fee schedules or billings can be created for it.'],
                        ['label' => 'Missing Active Schedule', 'meaning' => 'An active fee group does not yet have a published rate for the chosen term.'],
                    ],
                    'common_mistakes' => [
                        [
                            'issue' => 'Readiness table shows "No Academic Terms Configured".',
                            'fix' => 'Click Go to Fee Setup, open Tab 1 (Academic Terms), and create an Academic Year and Semester first.',
                        ],
                        [
                            'issue' => 'Officers say they cannot see a fee group when billing students.',
                            'fix' => 'Check Draft Schedules — a schedule must be Active (not Draft) for the Open term before Officers can use it.',
                        ],
                    ],
                    'handoff' => 'Once all active fee groups show Ready/Active for the Open term, Accounting Officers can immediately prepare individual and bulk student billings.',
                ],
                'fee_setup' => [
                    'title' => 'Fee Setup (Terms, Catalogue & Schedule)',
                    'subtitle' => 'Follow the strict 1 → 2 → 3 tab order to create terms, organize fee groups, and publish official rates.',
                    'url' => '/modules/payment/pages/accounting/fee-setup.php',
                    'access_mode' => 'Setup & Configuration',
                    'purpose' => 'Controls the entire tuition and fee foundation of the school. Follow the numbered tabs in order so every rate links to a valid academic term and fee group.',
                    'when_to_use' => 'Use before each new academic year or semester, or whenever a new fee category or revised rate must be published.',
                    'steps' => [
                        [
                            'title' => 'Tab 1 — Create Academic Year & Term First',
                            'detail' => 'Add the Academic Year (for example, 2026–2027), then add its terms (1st Semester, 2nd Semester, Summer) with start and end dates. Set a term to Open when ready for billing.',
                            'required_fields' => ['Academic Year', 'Semester Type', 'Start Date', 'End Date'],
                            'optional_fields' => ['Term Notes'],
                        ],
                        [
                            'title' => 'Tab 2 — Build the Fee Catalogue',
                            'detail' => 'Click Add Group to create Academic Groups (Tuition, Laboratory, Miscellaneous) or Non-Academic Groups. Keep group names clear and easy for students to recognize on their Statement of Account.',
                            'required_fields' => ['Group Name', 'Group Category (Academic or Non-Academic)'],
                            'optional_fields' => ['Description', 'Program Code Filter'],
                        ],
                        [
                            'title' => 'Tab 3 — Create & Activate the Fee Schedule',
                            'detail' => 'Pick the target Academic Term, add line-item fee breakdowns with exact peso amounts, review totals carefully, and click Activate Schedule. You can also use Copy Schedule to reuse last term\'s rates.',
                            'required_fields' => ['Academic Term', 'Fee Group', 'Line Item Name', 'Amount (PHP)'],
                            'optional_fields' => ['Copy From Previous Term'],
                        ],
                    ],
                    'statuses_and_buttons' => [
                        ['label' => 'Copy Schedule', 'meaning' => 'Copies fee items and rates from a previous term into a new draft so you only adjust changed amounts.'],
                        ['label' => 'Draft', 'meaning' => 'Work-in-progress rate schedule; editable and not yet visible to student billing.'],
                        ['label' => 'Active / Published', 'meaning' => 'Official locked rate used by Accounting Officers to generate student assessments.'],
                        ['label' => 'Show Archived', 'meaning' => 'Toggle to view retired fee groups kept for historical audit records.'],
                    ],
                    'common_mistakes' => [
                        [
                            'issue' => 'Cannot select a term in the Fee Schedule tab.',
                            'fix' => 'Go to Tab 1 (Academic Terms) first and create at least one Upcoming or Open term.',
                        ],
                        [
                            'issue' => 'Active schedule cannot be edited directly after students were billed.',
                            'fix' => 'This protects billed students from silent rate changes. Create a new revision or schedule version for future billings.',
                        ],
                    ],
                    'handoff' => 'Published Fee Schedules automatically appear inside the Accounting Officer\'s Student Billing & Invoicing page for the selected term.',
                ],
                'fee_policy' => [
                    'title' => 'Online Payment Fee Policy',
                    'subtitle' => 'Define who pays online payment gateway convenience fees (QR Ph, GCash, Maya, Card).',
                    'url' => '/modules/payment/pages/accounting_admin/payment-fee-policy.php',
                    'access_mode' => 'Policy Configuration',
                    'purpose' => 'Sets the school-wide rule for how third-party online payment processing fees are handled during student portal checkout.',
                    'when_to_use' => 'Configure once before enabling online payments, and update only when school finance policy changes.',
                    'steps' => [
                        [
                            'title' => 'Review the Active Policy',
                            'detail' => 'Check whether the school is currently set to Pass to Student (student pays gateway convenience fee on top of tuition) or Absorb by School (school covers the gateway fee).',
                            'required_fields' => ['Fee Responsibility Mode'],
                            'optional_fields' => [],
                        ],
                        [
                            'title' => 'Save & Confirm Policy Change',
                            'detail' => 'Select the approved institutional setting, enter a brief reason if prompted, and save. Every change is automatically recorded in the audit log.',
                            'required_fields' => ['Selected Policy Option'],
                            'optional_fields' => ['Change Remarks'],
                        ],
                    ],
                    'statuses_and_buttons' => [
                        ['label' => 'Pass to Student', 'meaning' => 'Student sees the exact gateway convenience fee clearly itemized before paying online.'],
                        ['label' => 'Absorb by School', 'meaning' => 'Student pays only the exact tuition/fee amount; the school absorbs the gateway charge.'],
                    ],
                    'common_mistakes' => [
                        [
                            'issue' => 'Expecting a policy change to recalculate old paid transactions.',
                            'fix' => 'Policy changes apply only to new online checkouts going forward; past receipts stay unchanged for audit accuracy.',
                        ],
                    ],
                    'handoff' => 'The Student Portal checkout screen reads this policy automatically when students pay online via PayMongo.',
                ],
                'school_sales_catalog' => [
                    'title' => 'School Item Configuration',
                    'subtitle' => 'Follow Step 1 (Categories) → Step 2 (Items & Variants) → Step 3 (Stock Ledger) to prepare walk-in merchandise.',
                    'url' => '/modules/payment/pages/accounting_admin/school-sales-catalog.php',
                    'access_mode' => 'Catalog & Inventory Setup',
                    'purpose' => 'Manages all non-academic school items sold at the Cashier counter (uniforms, PE shirts, ID laces, textbooks, manuals) including official prices and live stock tracking.',
                    'when_to_use' => 'Use whenever adding new school merchandise, updating official prices, or recording new supplier stock deliveries.',
                    'steps' => [
                        [
                            'title' => 'Step 1 — Create Item Categories',
                            'detail' => 'Add clear product categories first (for example, Uniforms, Textbooks, ID & Lanyards) so items are easy for Cashiers to filter.',
                            'required_fields' => ['Category Name'],
                            'optional_fields' => ['Category Description'],
                        ],
                        [
                            'title' => 'Step 2 — Add School Items & Variants',
                            'detail' => 'Create each item under its category, add variants (such as Small, Medium, Large, or Standard), enter the official peso price, and activate the item for selling.',
                            'required_fields' => ['Category', 'Item Name', 'Variant Label', 'Official Price (PHP)'],
                            'optional_fields' => ['SKU / Item Code', 'Item Notes'],
                        ],
                        [
                            'title' => 'Step 3 — Post Stock Movements',
                            'detail' => 'Select a variant from the Inventory & Stock Movement Ledger table, choose Action (Stock-In, Adjustment, or Threshold Update), enter Quantity and a Mandatory Reason (such as Supplier Delivery DR #), and click Post Movement.',
                            'required_fields' => ['Selected Variant', 'Action', 'Qty / Delta', 'Reason'],
                            'optional_fields' => ['Low Stock Threshold'],
                        ],
                    ],
                    'statuses_and_buttons' => [
                        ['label' => 'Post Movement', 'meaning' => 'Records a permanent stock delivery or adjustment entry in the inventory ledger.'],
                        ['label' => 'Low Stock Only', 'meaning' => 'Filters the table to show only variants at or below their warning threshold.'],
                        ['label' => 'Ledger', 'meaning' => 'Opens the full history of every stock delivery, sale deduction, void restock, and adjustment for that variant.'],
                    ],
                    'common_mistakes' => [
                        [
                            'issue' => 'Cashier cannot sell a newly created item because stock shows 0.',
                            'fix' => 'Creating a variant starts stock at 0. Complete Step 3 by posting a Stock-In (+Qty) delivery before Cashiers can sell it.',
                        ],
                        [
                            'issue' => 'Post Movement button rejects submission.',
                            'fix' => 'Make sure you clicked a variant row below first and filled in all three Required fields: Action, Qty / Delta, and Reason.',
                        ],
                    ],
                    'handoff' => 'Active items with positive stock immediately appear in the Cashier\'s School Sales POS screen, and every completed sale automatically deducts stock.',
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function accountingManagerPortal(): array
    {
        return [
            'portal_key' => 'accounting_manager',
            'portal_name' => 'Accounting Manager Portal',
            'role_badge' => 'Accounting Manager',
            'tagline' => 'Review financial performance, approve or return bulk billing and refund requests, and export official Excel and PDF reports.',
            'required_permission' => 'billing.bulk.approve',
            'home_url' => '/modules/payment/pages/accounting_manager/dashboard.php',
            'workflow_order' => [
                [
                    'step' => 1,
                    'title' => 'Monitor Financial Oversight Dashboard',
                    'summary' => 'Track cash, online QR Ph, bank transfers, outstanding receivables, and pending approval counts.',
                    'page_key' => 'dashboard',
                ],
                [
                    'step' => 2,
                    'title' => 'Review & Decide Bulk Billing & Corrections',
                    'summary' => 'Inspect student fee breakdowns and Approve or Return Officer billing runs and bill corrections.',
                    'page_key' => 'bulk_billing_approvals',
                ],
                [
                    'step' => 3,
                    'title' => 'Approve or Reject Cashier Void/Refund Requests',
                    'summary' => 'Review Cashier School Sales refund requests from the Oversight approval queue before cash payout.',
                    'page_key' => 'dashboard',
                ],
                [
                    'step' => 4,
                    'title' => 'Audit Payment History & Concerns (Read-Only)',
                    'summary' => 'Check official payment records and monitor student payment concern resolution times.',
                    'page_key' => 'payment_concerns',
                ],
                [
                    'step' => 5,
                    'title' => 'Oversee Bank Reconciliation',
                    'summary' => 'Review matched AUB bank transfers and resolve escalated statement exceptions.',
                    'page_key' => 'bank_reconciliation',
                ],
                [
                    'step' => 6,
                    'title' => 'Generate Official Excel & PDF Reports',
                    'summary' => 'Export accurate Academic Collection and separated School Sales reports for management review.',
                    'page_key' => 'collection_reporting',
                ],
            ],
            'pages' => [
                'dashboard' => [
                    'title' => 'Financial Oversight Dashboard',
                    'subtitle' => 'Live academic collection summary, collection efficiency, and pending Manager approval queues.',
                    'url' => '/modules/payment/pages/accounting_manager/dashboard.php',
                    'access_mode' => 'Oversight & Approvals',
                    'purpose' => 'Gives the Accounting Manager an immediate executive snapshot of collections across all channels plus direct access to pending Bulk Billing, Correction, and School Sales Void approvals.',
                    'when_to_use' => 'Check daily at the start and end of business to clear pending approvals and monitor collection targets.',
                    'steps' => [
                        [
                            'title' => 'Pick the Academic Term & Reporting Period',
                            'detail' => 'Use the Academic Term dropdown and period pills (Today, This Week, This Month, This Year, or Custom Range) to filter collection KPIs.',
                            'required_fields' => [],
                            'optional_fields' => ['Academic Term', 'Reporting Period'],
                        ],
                        [
                            'title' => 'Review the 6 Financial Summary Cards',
                            'detail' => 'Compare Cash Collections (Walk-In Cashier), Live QR Ph (Online Gateway), Gross Academic Collections, Matched Bank Transfers (AUB), Current Outstanding Balance, and Collection Efficiency.',
                            'required_fields' => [],
                            'optional_fields' => [],
                        ],
                        [
                            'title' => 'Process Pending Approval Queues',
                            'detail' => 'Open pending Bulk Billing runs, Billing Correction requests, and Cashier School Sale Void/Refund requests directly from the approval panels to Approve or Reject with remarks.',
                            'required_fields' => ['Decision Remarks (when returning or rejecting)'],
                            'optional_fields' => ['Approval Notes'],
                        ],
                    ],
                    'statuses_and_buttons' => [
                        ['label' => 'Gross Academic Collections', 'meaning' => 'Total verified tuition and academic fee payments collected in the chosen period (excludes non-academic School Sales).'],
                        ['label' => 'Collection Efficiency', 'meaning' => 'Percentage of total billed academic charges already collected for the selected term.'],
                        ['label' => 'Approve / Reject Void', 'meaning' => 'Authorizes or denies a Cashier\'s cash refund request; Cashiers cannot release refund cash until you approve.'],
                    ],
                    'common_mistakes' => [
                        [
                            'issue' => 'Totals show ₱0.00 even though students paid earlier this week.',
                            'fix' => 'Check the Reporting Period pill at the top — it defaults to Today. Switch to This Week, This Month, or This Year.',
                        ],
                        [
                            'issue' => 'School Sales totals do not appear inside Academic Collections.',
                            'fix' => 'School Sales (uniforms, books, merchandise) are kept strictly separate from Tuition & Academic Fees. View them in Collection Reports → School Sales section.',
                        ],
                    ],
                    'handoff' => 'Approved Bulk Runs unlock Officer processing; approved Void Requests return to the Cashier to execute the cash refund payout and restock inventory.',
                ],
                'bulk_billing_approvals' => [
                    'title' => 'Bulk Billing & Correction Approvals',
                    'subtitle' => 'Inspect frozen assessment previews and student counts before approving or returning Officer submissions.',
                    'url' => '/modules/payment/pages/accounting_manager/bulk-billing-approvals.php',
                    'access_mode' => 'Approver (Checker)',
                    'purpose' => 'Enforces Maker-Checker control over mass student billing and invoice corrections so no student is double-billed or charged the wrong fee rate.',
                    'when_to_use' => 'Open whenever an Accounting Officer submits a Bulk Billing Run or a Billing Correction request for review.',
                    'steps' => [
                        [
                            'title' => 'Select a Pending Submission',
                            'detail' => 'Click a run in the Pending Approval queue to inspect the frozen student list, course/year scope, fee breakdown, excluded students, and duplicate checks.',
                            'required_fields' => [],
                            'optional_fields' => ['Status Filter'],
                        ],
                        [
                            'title' => 'Verify Student Counts & Total Assessment',
                            'detail' => 'Confirm the target term, number of billable students, and exact total peso amount match the approved fee schedule.',
                            'required_fields' => [],
                            'optional_fields' => [],
                        ],
                        [
                            'title' => 'Approve or Return for Revision',
                            'detail' => 'Click Approve to authorize the run for posting, or click Return / Reject and provide a clear reason so the Accounting Officer knows what to fix.',
                            'required_fields' => ['Return / Rejection Reason (required when declining)'],
                            'optional_fields' => ['Approval Note'],
                        ],
                    ],
                    'statuses_and_buttons' => [
                        ['label' => 'Pending Approval', 'meaning' => 'Submitted by an Accounting Officer and waiting for your decision.'],
                        ['label' => 'Approved', 'meaning' => 'Cleared by you; the Officer can now execute posting to student accounts.'],
                        ['label' => 'Returned / Rejected', 'meaning' => 'Sent back to the Officer with your comments so they can revise and resubmit.'],
                    ],
                    'common_mistakes' => [
                        [
                            'issue' => 'Attempting to approve a run you created yourself.',
                            'fix' => 'Segregation of Duties prevents the same account from both creating and approving a bulk billing run.',
                        ],
                    ],
                    'handoff' => 'Once you click Approve, the Accounting Officer receives a notification and can execute the run to post official student billings and trigger student notifications.',
                ],
                'collection_reporting' => [
                    'title' => 'Collection Reports (Academic & School Sales)',
                    'subtitle' => 'Analyze verified collections by channel and export official multi-sheet Excel and PDF reports.',
                    'url' => '/modules/payment/pages/accounting/collection-reporting-integrated.php',
                    'access_mode' => 'Reporting & Exports',
                    'purpose' => 'Produces accurate, audit-ready Academic Collection reports and separated Non-Academic School Sales cash reconciliation reports in both Excel (.xlsx) and PDF (.pdf) formats.',
                    'when_to_use' => 'Use for daily cash reconciliation review, weekly finance meetings, monthly closing, and external audits.',
                    'steps' => [
                        [
                            'title' => 'Filter Academic Collections',
                            'detail' => 'Choose the Academic Term and Reporting Period (or Custom From/To dates) at the top of the report.',
                            'required_fields' => [],
                            'optional_fields' => ['Academic Term', 'Date Range'],
                        ],
                        [
                            'title' => 'Export Official Academic Reports',
                            'detail' => 'Click Export Excel for a styled multi-sheet workbook (Executive Summary + Detailed Transactions with exact totals) or Export PDF for a printable management report.',
                            'required_fields' => [],
                            'optional_fields' => [],
                        ],
                        [
                            'title' => 'Review & Export Separated School Sales Report',
                            'detail' => 'Scroll to the School Sales & Daily Cash Reconciliation section, set the From and To date pickers, click Refresh, and use Export Excel or Export PDF for non-academic store sales and daily closings.',
                            'required_fields' => [],
                            'optional_fields' => ['School Sales From Date', 'School Sales To Date'],
                        ],
                    ],
                    'statuses_and_buttons' => [
                        ['label' => 'Export Excel', 'meaning' => 'Downloads a formatted multi-sheet .xlsx workbook with real currency columns and grand totals.'],
                        ['label' => 'Export PDF', 'meaning' => 'Downloads an official A4 PDF report with summary KPIs, itemized rows, totals, and signatory lines.'],
                        ['label' => 'School Sales Only', 'meaning' => 'Confirms the lower report excludes student tuition and academic fees.'],
                    ],
                    'common_mistakes' => [
                        [
                            'issue' => 'Exported file does not match the dates shown on screen.',
                            'fix' => 'Click Apply / Refresh after changing the From or To date pickers before clicking Export Excel or Export PDF.',
                        ],
                    ],
                    'handoff' => 'Downloaded Excel and PDF files are ready for School Administration review, accounting filing, and external audit submission.',
                ],
                'payment_history' => [
                    'title' => 'Payment History Ledger (Read-Only Oversight)',
                    'subtitle' => 'Search official verified payments across all students, inspect receipts, and export audit ledgers.',
                    'url' => '/modules/payment/pages/accounting/payment-history-ledger-system.php',
                    'access_mode' => 'Read-Only Oversight',
                    'purpose' => 'Lets you audit every verified tuition and fee payment across Cash, Online Gateway, and Bank Transfer channels without risk of accidental edits.',
                    'when_to_use' => 'Use when auditing specific student payments, verifying receipt numbers, or downloading a full transaction history ledger.',
                    'steps' => [
                        [
                            'title' => 'Search or Filter Transactions',
                            'detail' => 'Search by Student ID, Student Name, Receipt/OR Number, or Reference Number, and narrow by payment method, status, or date range.',
                            'required_fields' => [],
                            'optional_fields' => ['Search Keyword', 'Payment Method', 'Status', 'Date Range'],
                        ],
                        [
                            'title' => 'Inspect Payment Details & Allocations',
                            'detail' => 'Open any row to verify how the payment was applied to specific fee items, who verified it, and when it was posted.',
                            'required_fields' => [],
                            'optional_fields' => [],
                        ],
                        [
                            'title' => 'Export Filtered Ledger',
                            'detail' => 'Click Export Excel or Export PDF in the top action bar to download the exact filtered ledger.',
                            'required_fields' => [],
                            'optional_fields' => [],
                        ],
                    ],
                    'statuses_and_buttons' => [
                        ['label' => 'Verified', 'meaning' => 'Official posted payment credited to the student\'s Statement of Account.'],
                        ['label' => 'Pending / Under Review', 'meaning' => 'Submitted proof awaiting Bank Reconciliation or Officer verification.'],
                        ['label' => 'Export Excel / PDF', 'meaning' => 'Downloads the active filtered list of official payments (excludes sandbox test records).'],
                    ],
                    'common_mistakes' => [
                        [
                            'issue' => 'Cannot find an edit or delete button on a payment row.',
                            'fix' => 'Official payment records are immutable for financial audit integrity. Any adjustment must go through an approved Billing Correction or Void workflow.',
                        ],
                    ],
                    'handoff' => 'If you spot an unresolved discrepancy on a student record, coordinate with the assigned Accounting Officer via Payment Concerns or Billing Corrections.',
                ],
                'payment_concerns' => [
                    'title' => 'Payment Concerns (Read-Only Oversight)',
                    'subtitle' => 'Monitor student payment investigations, response timers, and Officer assignments.',
                    'url' => '/modules/payment/pages/accounting/payment-concern-portal.php',
                    'access_mode' => 'Read-Only Oversight',
                    'purpose' => 'Provides read-only visibility into all student payment inquiries and disputes so Managers can track turnaround times and workload without interfering with Officer decisions.',
                    'when_to_use' => 'Check regularly to spot overdue tickets, unassigned concerns, or recurring payment gateway issues.',
                    'steps' => [
                        [
                            'title' => 'Filter by Status or Search Ticket',
                            'detail' => 'Use the status pills (click an active pill again to unselect it) or search by Student Name, Ticket ID, or Reference Number, then click Search or Refresh.',
                            'required_fields' => [],
                            'optional_fields' => ['Search Keyword', 'Status Filter'],
                        ],
                        [
                            'title' => 'Review Ticket Timeline & Officer Notes',
                            'detail' => 'Open a concern to view the student\'s uploaded proof, current SLA timer, assigned Accounting Officer, and resolution history.',
                            'required_fields' => [],
                            'optional_fields' => [],
                        ],
                    ],
                    'statuses_and_buttons' => [
                        ['label' => 'Read-Only Oversight', 'meaning' => 'Managers monitor progress and SLA compliance; Accounting Officers perform ticket verification and replies.'],
                        ['label' => 'Open / In Review', 'meaning' => 'Ticket is active and currently being investigated by an Accounting Officer.'],
                        ['label' => 'Resolved / Closed', 'meaning' => 'Investigation is complete and the student has been notified of the outcome.'],
                    ],
                    'common_mistakes' => [
                        [
                            'issue' => 'No "Approve" or "Reply" button appears inside the ticket.',
                            'fix' => 'This is intentional Segregation of Duties — Accounting Officers own concern investigation while Managers monitor overall compliance.',
                        ],
                    ],
                    'handoff' => 'For overdue or complex tickets, follow up directly with the assigned Accounting Officer shown on the ticket card.',
                ],
                'bank_reconciliation' => [
                    'title' => 'Bank Reconciliation Oversight',
                    'subtitle' => 'Review imported AUB bank statements, matched student transfers, and reconciliation exceptions.',
                    'url' => '/modules/payment/pages/accounting/bank-reconciliation.php',
                    'access_mode' => 'Oversight',
                    'purpose' => 'Lets you audit bank statement imports against recorded student bank transfers and inspect any unmatched bank deposits or exceptions.',
                    'when_to_use' => 'Review after Accounting Officers upload daily or weekly AUB CSV statements to verify zero unexplained variances.',
                    'steps' => [
                        [
                            'title' => 'Select a Bank Statement Batch',
                            'detail' => 'Open an imported AUB statement from the batch list to see total rows, matched deposits, and remaining exceptions.',
                            'required_fields' => [],
                            'optional_fields' => ['Statement Batch'],
                        ],
                        [
                            'title' => 'Review Matched Items & Exceptions',
                            'detail' => 'Verify that each matched deposit corresponds to the right student reference and amount, and review any flagged exception remarks.',
                            'required_fields' => [],
                            'optional_fields' => [],
                        ],
                    ],
                    'statuses_and_buttons' => [
                        ['label' => 'Matched', 'meaning' => 'Bank deposit amount and reference confirmed against a student payment record.'],
                        ['label' => 'Exception / Unmatched', 'meaning' => 'Deposit requires Officer investigation before the statement can be marked completed.'],
                        ['label' => 'Completed', 'meaning' => 'All statement lines are accounted for and reconciled.'],
                    ],
                    'common_mistakes' => [
                        [
                            'issue' => 'Bank Transfer KPI on the dashboard is lower than total bank deposits.',
                            'fix' => 'Only verified and matched bank transfers count toward official collections until unmatched rows are resolved.',
                        ],
                    ],
                    'handoff' => 'Completed reconciliation batches flow directly into the Matched Bank Transfers figure on your Financial Oversight Dashboard and Collection Reports.',
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function accountingOfficerPortal(): array
    {
        return [
            'portal_key' => 'accounting_officer',
            'portal_name' => 'Accounting Officer Portal',
            'role_badge' => 'Accounting Officer',
            'tagline' => 'Assess student accounts, prepare bulk billing runs, resolve payment concerns, and reconcile AUB bank transfers.',
            'required_permission' => 'billing.individual.process',
            'home_url' => '/modules/payment/pages/accounting/dashboard-integrated.php',
            'workflow_order' => [
                [
                    'step' => 1,
                    'title' => 'Check Daily Operations Dashboard',
                    'summary' => 'Filter by Academic Year and Semester to see billing backlog, pending concerns, and unmatched bank rows.',
                    'page_key' => 'dashboard',
                ],
                [
                    'step' => 2,
                    'title' => 'Prepare Bulk or Individual Student Billings',
                    'summary' => 'Assess individual students or submit Bulk Billing runs for Manager approval, then execute approved runs.',
                    'page_key' => 'student_billing',
                ],
                [
                    'step' => 3,
                    'title' => 'Inspect Student Statements of Account (SOA)',
                    'summary' => 'Verify itemized tuition charges, payments applied, and exact remaining balance for any student.',
                    'page_key' => 'view_soa',
                ],
                [
                    'step' => 4,
                    'title' => 'Import & Match AUB Bank Statements',
                    'summary' => 'Upload bank CSV statements and match student bank transfer proofs to official deposits.',
                    'page_key' => 'bank_reconciliation',
                ],
                [
                    'step' => 5,
                    'title' => 'Investigate & Resolve Payment Concerns',
                    'summary' => 'Review student-submitted payment tickets, verify evidence, and post official resolution updates.',
                    'page_key' => 'payment_concerns',
                ],
                [
                    'step' => 6,
                    'title' => 'Verify Payment History Ledger',
                    'summary' => 'Cross-check verified receipts, student fee allocations, and payment reference trails.',
                    'page_key' => 'payment_history',
                ],
            ],
            'pages' => [
                'dashboard' => [
                    'title' => 'Billing & Payment Operations Dashboard',
                    'subtitle' => 'Your daily command center for student assessments, bulk billing runs, concerns, and bank matching.',
                    'url' => '/modules/payment/pages/accounting/dashboard-integrated.php',
                    'access_mode' => 'Operations Overview',
                    'purpose' => 'Summarizes your current term billing progress, returned bulk runs needing revision, open student payment concerns, and pending AUB bank statement rows.',
                    'when_to_use' => 'Open at the start of every shift to prioritize billing runs, urgent concerns, and bank matching tasks.',
                    'steps' => [
                        [
                            'title' => 'Choose Academic Year & Semester',
                            'detail' => 'Use the aligned Academic Year and Semester selectors to view the active term or inspect a prior semester.',
                            'required_fields' => [],
                            'optional_fields' => ['Academic Year', 'Semester'],
                        ],
                        [
                            'title' => 'Check Action Cards & Alerts',
                            'detail' => 'Prioritize any Returned Bulk Runs (sent back by the Manager), open Student Payment Concerns approaching deadline, and uncompleted AUB bank batches.',
                            'required_fields' => [],
                            'optional_fields' => [],
                        ],
                        [
                            'title' => 'Click Refresh Anytime',
                            'detail' => 'Use the Refresh button in the header to pull live counts after completing a task.',
                            'required_fields' => [],
                            'optional_fields' => [],
                        ],
                    ],
                    'statuses_and_buttons' => [
                        ['label' => 'Active Term (Auto)', 'meaning' => 'Automatically selects the currently open semester set by the Accounting Admin.'],
                        ['label' => 'Refresh', 'meaning' => 'Reloads live counters and task lists without leaving the dashboard.'],
                    ],
                    'common_mistakes' => [
                        [
                            'issue' => 'Dashboard shows zero students billed for the new semester.',
                            'fix' => 'Confirm the correct Academic Year and Semester are selected, and check if your Bulk Billing run is still awaiting Manager approval.',
                        ],
                    ],
                    'handoff' => 'Click any work card to jump straight into Student Billing, Payment Concerns, or Bank Reconciliation.',
                ],
                'student_billing' => [
                    'title' => 'Student Billing & Invoicing',
                    'subtitle' => 'Generate Bulk Billing runs for Manager approval, bill individual students, or request bill corrections.',
                    'url' => '/modules/payment/pages/accounting/student-billing-invoicing.php',
                    'access_mode' => 'Billing Operations (Maker)',
                    'purpose' => 'Assesses tuition and required fees onto student accounts using the official Active Fee Schedules published by the Accounting Admin.',
                    'when_to_use' => 'Use at enrollment periods for batch billing, for late enrollees/transferees (individual billing), or when a posted bill needs a Manager-approved correction.',
                    'steps' => [
                        [
                            'title' => 'For Bulk Billing — Preview Before Submitting',
                            'detail' => 'Select the Open Academic Term, target Program/Course, Year Level, and Fee Schedule, then click Preview to check the exact student list, totals, and any duplicates before submitting.',
                            'required_fields' => ['Academic Term', 'Fee Schedule / Group', 'Target Scope'],
                            'optional_fields' => ['Program / Year Filter', 'Submission Notes'],
                        ],
                        [
                            'title' => 'Submit Bulk Run & Execute After Approval',
                            'detail' => 'Submit the previewed batch to the Accounting Manager. Once the Manager approves it, return here and click Process / Execute Run to post the official bills.',
                            'required_fields' => ['Manager Approval (before execution)'],
                            'optional_fields' => [],
                        ],
                        [
                            'title' => 'For Individual Billing or Corrections',
                            'detail' => 'Search a specific student to assess an individual fee schedule directly, or submit a Billing Correction Request (with a clear reason) if an existing bill must be adjusted.',
                            'required_fields' => ['Student', 'Fee Schedule or Correction Amount', 'Reason (for corrections)'],
                            'optional_fields' => ['Remarks'],
                        ],
                    ],
                    'statuses_and_buttons' => [
                        ['label' => 'Pending Approval', 'meaning' => 'Bulk run or correction has been sent to the Accounting Manager for checking.'],
                        ['label' => 'Approved — Ready to Process', 'meaning' => 'Manager approved the run; click Process/Execute to post charges to students.'],
                        ['label' => 'Returned', 'meaning' => 'Manager requested changes; read the Manager\'s note, revise, and resubmit.'],
                        ['label' => 'Completed', 'meaning' => 'Student accounts are officially billed and billing notifications are queued.'],
                    ],
                    'common_mistakes' => [
                        [
                            'issue' => 'No active fee schedule appears in the dropdown.',
                            'fix' => 'Ask the Accounting Admin to activate a Fee Schedule for the currently Open Academic Term.',
                        ],
                        [
                            'issue' => 'Bulk run stayed in "Approved" status and students still see ₱0 balance.',
                            'fix' => 'Manager approval only clears the run — you must still click Process / Execute Run to post the bills to student accounts.',
                        ],
                    ],
                    'handoff' => 'Once processed, charges appear immediately on the Student Statement of Account (SOA), Student Portal balance, Cashier Collection counter, and trigger automatic new-billing notifications.',
                ],
                'payment_concerns' => [
                    'title' => 'Student Payment Concerns (Resolution Mode)',
                    'subtitle' => 'Investigate student payment inquiries, verify uploaded receipts, and post official resolutions.',
                    'url' => '/modules/payment/pages/accounting/payment-concern-portal.php',
                    'access_mode' => 'Investigation & Resolution',
                    'purpose' => 'Manages all student-submitted payment issues (missing online posting, wrong amount, bank deposit verification, receipt questions) with full audit trails.',
                    'when_to_use' => 'Check throughout the day to respond to newly filed student concerns within school SLA deadlines.',
                    'steps' => [
                        [
                            'title' => 'Filter & Pick a Concern Ticket',
                            'detail' => 'Filter by status pill (click an active pill again to unselect it) or search by Student ID, Name, or Ticket Number, then open the ticket.',
                            'required_fields' => [],
                            'optional_fields' => ['Search Keyword', 'Status Pill'],
                        ],
                        [
                            'title' => 'Review Uploaded Proof & Ledger Evidence',
                            'detail' => 'Inspect the student\'s message, attached receipt image, and cross-check against Payment History or AUB Bank Reconciliation. If OCR scanning is available, treat scanned text as a reading aid only — always verify with your own eyes.',
                            'required_fields' => [],
                            'optional_fields' => ['Manual OCR Scan'],
                        ],
                        [
                            'title' => 'Update Status & Send Clear Resolution Note',
                            'detail' => 'Record your official findings, pick the proper outcome status (Needs More Info, Resolved, or Rejected), and submit your response so the student sees the update.',
                            'required_fields' => ['Resolution Status', 'Official Response / Note'],
                            'optional_fields' => [],
                        ],
                    ],
                    'statuses_and_buttons' => [
                        ['label' => 'Pending / Open', 'meaning' => 'New student concern waiting for an Officer to review.'],
                        ['label' => 'Under Review / In Progress', 'meaning' => 'You are actively checking the payment record or bank statement.'],
                        ['label' => 'Resolved', 'meaning' => 'Issue confirmed and settled; final note is visible to the student.'],
                    ],
                    'common_mistakes' => [
                        [
                            'issue' => 'Status filter looks stuck showing only one status.',
                            'fix' => 'Click the currently highlighted status pill again to unselect it and show all tickets.',
                        ],
                        [
                            'issue' => 'Relying solely on a screenshot without checking official payment records.',
                            'fix' => 'Always verify the reference number against Payment History or the imported AUB bank statement before marking a payment concern resolved.',
                        ],
                    ],
                    'handoff' => 'Your status update and resolution message immediately reflect in the Student Portal under Payment Concerns and are visible to the Accounting Manager for SLA oversight.',
                ],
                'bank_reconciliation' => [
                    'title' => 'Bank Reconciliation (AUB Statements)',
                    'subtitle' => 'Upload AUB CSV bank statements, match student bank transfers, resolve exceptions, and complete batches.',
                    'url' => '/modules/payment/pages/accounting/bank-reconciliation.php',
                    'access_mode' => 'Reconciliation Operations',
                    'purpose' => 'Verifies that student bank transfer submissions actually arrived in the school\'s AUB bank account before crediting their balance.',
                    'when_to_use' => 'Run daily or whenever a fresh AUB transaction CSV export is received from treasury/banking.',
                    'steps' => [
                        [
                            'title' => 'Import the Official AUB CSV Statement',
                            'detail' => 'Choose the CSV file exported from AUB, enter the statement period details, and click Import Statement.',
                            'required_fields' => ['AUB CSV File'],
                            'optional_fields' => ['Batch Label / Notes'],
                        ],
                        [
                            'title' => 'Review & Confirm Match Candidates',
                            'detail' => 'Inspect suggested matches comparing bank deposit reference, date, and exact peso amount against pending student transfer proofs, then confirm verified matches.',
                            'required_fields' => ['Verified Match Selection'],
                            'optional_fields' => [],
                        ],
                        [
                            'title' => 'Handle Exceptions & Complete Statement',
                            'detail' => 'Document any unmatched deposits or discrepancies with clear notes. Once every row is resolved, mark the statement batch Completed.',
                            'required_fields' => ['Exception Reason (for unmatched lines)'],
                            'optional_fields' => [],
                        ],
                    ],
                    'statuses_and_buttons' => [
                        ['label' => 'Import Statement', 'meaning' => 'Uploads a new AUB CSV file and automatically scans for matching student references.'],
                        ['label' => 'Match / Confirm', 'meaning' => 'Links a verified bank deposit to a student payment record.'],
                        ['label' => 'Complete Statement', 'meaning' => 'Closes the batch after all rows are matched or accounted for.'],
                    ],
                    'common_mistakes' => [
                        [
                            'issue' => 'CSV upload fails with a column format error.',
                            'fix' => 'Upload the raw CSV exported directly from AUB without reformatting date or amount columns in Excel.',
                        ],
                    ],
                    'handoff' => 'Confirmed bank matches credit the student\'s Statement of Account and update the Accounting Manager\'s Matched Bank Transfers report.',
                ],
                'payment_history' => [
                    'title' => 'Payment History & Ledger',
                    'subtitle' => 'Search official student payments across all channels and inspect fee allocation breakdowns.',
                    'url' => '/modules/payment/pages/accounting/payment-history-ledger-system.php',
                    'access_mode' => 'Ledger Inspection',
                    'purpose' => 'Lets you look up any student\'s complete payment trail (Cashier walk-in, Online QR Ph/GCash/Maya, and Verified Bank Transfers) to answer inquiries or verify balances.',
                    'when_to_use' => 'Use when answering student balance questions, investigating payment concerns, or confirming a receipt number.',
                    'steps' => [
                        [
                            'title' => 'Search by Student or Receipt Reference',
                            'detail' => 'Enter a Student ID, full name, OR/Invoice number, or gateway reference number and click Search.',
                            'required_fields' => [],
                            'optional_fields' => ['Search Keyword', 'Payment Method', 'Status', 'Date Range'],
                        ],
                        [
                            'title' => 'Inspect Allocation & Open SOA',
                            'detail' => 'Expand or open a transaction to view exactly which tuition/fee items were paid and jump directly to the student\'s Statement of Account if needed.',
                            'required_fields' => [],
                            'optional_fields' => [],
                        ],
                    ],
                    'statuses_and_buttons' => [
                        ['label' => 'Verified', 'meaning' => 'Official confirmed payment already deducted from the student\'s balance.'],
                        ['label' => 'Clear / Reset', 'meaning' => 'Clears active search filters to display the default recent list.'],
                    ],
                    'common_mistakes' => [
                        [
                            'issue' => 'A student insists they paid online 2 minutes ago but it is not listed yet.',
                            'fix' => 'Wait a moment and click Refresh; online gateway webhooks post automatically once the bank/e-wallet confirms settlement.',
                        ],
                    ],
                    'handoff' => 'Need to inspect total unpaid fees alongside payments? Click the student\'s View SOA link to see their complete running balance.',
                ],
                'view_soa' => [
                    'title' => 'Student Statement of Account (SOA)',
                    'subtitle' => 'Inspect a student\'s itemized tuition charges, verified payments, credits, and exact balance due.',
                    'url' => '/modules/payment/pages/accounting/view-soa.php',
                    'access_mode' => 'Account Review',
                    'purpose' => 'Displays the complete financial ledger for a single student for the selected academic term — every assessed fee, payment applied, credit adjustment, and remaining balance.',
                    'when_to_use' => 'Use before advising a student on how much to pay, when auditing a billing correction, or when printing an official account summary.',
                    'steps' => [
                        [
                            'title' => 'Verify Student & Academic Term Header',
                            'detail' => 'Confirm the Student ID, Full Name, Course/Year, and selected Academic Term at the top of the SOA.',
                            'required_fields' => [],
                            'optional_fields' => ['Term Selector'],
                        ],
                        [
                            'title' => 'Review Assessed Fees vs. Payments Applied',
                            'detail' => 'Check each fee line item, total charges, verified payments, any applied credits/adjustments, and the exact Remaining Balance.',
                            'required_fields' => [],
                            'optional_fields' => [],
                        ],
                    ],
                    'statuses_and_buttons' => [
                        ['label' => 'Paid / Settled', 'meaning' => 'Zero remaining balance for this academic term.'],
                        ['label' => 'Partial / Balance Due', 'meaning' => 'Student still has an unpaid balance that can be settled online or at the Cashier counter.'],
                    ],
                    'common_mistakes' => [
                        [
                            'issue' => 'Student says their SOA looks different from last semester.',
                            'fix' => 'Verify the Academic Term selector at the top — each semester maintains its own itemized assessment breakdown.',
                        ],
                    ],
                    'handoff' => 'This exact balance is what Cashiers see at the walk-in counter and what students see in their Student Portal.',
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function cashierPortal(): array
    {
        return [
            'portal_key' => 'cashier',
            'portal_name' => 'Cashier Portal',
            'role_badge' => 'Cashier',
            'tagline' => 'Collect walk-in tuition payments, process school item sales, print official BCP invoices, and close daily cash drawers.',
            'required_permission' => 'payment.cashier_dashboard',
            'home_url' => '/modules/payment/pages/cashier/dashboard.php',
            'workflow_order' => [
                [
                    'step' => 1,
                    'title' => 'Start Shift on Cashier Dashboard',
                    'summary' => 'Review today\'s personal walk-in totals and jump to Academic Collection or School Sales.',
                    'page_key' => 'dashboard',
                ],
                [
                    'step' => 2,
                    'title' => 'Collect Walk-In Tuition & Fees',
                    'summary' => 'Look up the student, allocate exact cash tendered, post payment, and print the BCP Invoice (Student\'s Copy).',
                    'page_key' => 'cashier_counter',
                ],
                [
                    'step' => 3,
                    'title' => 'Process School Item Sales (POS)',
                    'summary' => 'Sell uniforms, books, and merchandise separately from tuition and issue an itemized School Sales invoice.',
                    'page_key' => 'school_items_pos',
                ],
                [
                    'step' => 4,
                    'title' => 'Reprint Receipts & Export Shift History',
                    'summary' => 'Look up your own completed transactions to reprint a receipt or export your shift summary to Excel/PDF.',
                    'page_key' => 'walkin_history',
                ],
                [
                    'step' => 5,
                    'title' => 'Request & Execute Approved Refunds (If Needed)',
                    'summary' => 'Submit a School Sale Void/Refund request for Manager approval before releasing refund cash.',
                    'page_key' => 'void_requests',
                ],
                [
                    'step' => 6,
                    'title' => 'Submit End-of-Day Cash Closing',
                    'summary' => 'Count physical School Sales drawer cash, enter opening and actual cash, and post your daily closing.',
                    'page_key' => 'school_items_pos',
                ],
            ],
            'pages' => [
                'dashboard' => [
                    'title' => 'Cashier Dashboard',
                    'subtitle' => 'Your personal shift summary for walk-in academic payments, school sales, and quick counter shortcuts.',
                    'url' => '/modules/payment/pages/cashier/dashboard.php',
                    'access_mode' => 'Shift Overview',
                    'purpose' => 'Shows only your own processed transactions and net cash collected so you can track your personal drawer totals throughout your shift.',
                    'when_to_use' => 'Check when opening your window, during shift handovers, and before end-of-day cash balancing.',
                    'steps' => [
                        [
                            'title' => 'Switch Reporting Period If Needed',
                            'detail' => 'Use Today (default) for your active shift, or click This Week, This Month, or This Year to inspect past performance.',
                            'required_fields' => [],
                            'optional_fields' => ['Reporting Period'],
                        ],
                        [
                            'title' => 'Use Quick Actions to Open Your Counter',
                            'detail' => 'Click Collect Academic Payment for tuition/fees, School Sales POS for uniforms/books, Transactions for your history, or Void Requests for returns.',
                            'required_fields' => [],
                            'optional_fields' => [],
                        ],
                    ],
                    'statuses_and_buttons' => [
                        ['label' => 'Collect Academic Payment', 'meaning' => 'Opens the student tuition and fee walk-in payment counter.'],
                        ['label' => 'School Sales POS', 'meaning' => 'Opens the non-academic school merchandise counter and daily cash closing workspace.'],
                        ['label' => 'Personal Scope', 'meaning' => 'For cash accountability, your dashboard shows only transactions processed by your own account.'],
                    ],
                    'common_mistakes' => [
                        [
                            'issue' => 'Cannot see another cashier\'s transactions on your dashboard.',
                            'fix' => 'Each cashier account is strictly isolated for cash-drawer accountability. Always log in with your own credentials.',
                        ],
                    ],
                    'handoff' => 'Every payment posted at your counter immediately updates the student\'s balance and appears in Accounting reports.',
                ],
                'cashier_counter' => [
                    'title' => 'Walk-In Academic Payment Collection',
                    'subtitle' => 'Search a student, enter cash tendered, post verified tuition payment, and print the official BCP Invoice.',
                    'url' => '/modules/payment/pages/cashier/payment-collection-portal.php',
                    'access_mode' => 'Counter Collection',
                    'purpose' => 'Records walk-in cash payments for student tuition and academic fees, calculates exact change, and generates the printable BCP Invoice (Exempt) — Student\'s Copy.',
                    'when_to_use' => 'Use whenever a student or parent pays tuition, miscellaneous, or exam fees in person at the Cashier window.',
                    'steps' => [
                        [
                            'title' => 'Search & Select the Student',
                            'detail' => 'Enter the Student ID or Full Name to load the student\'s current open term balance and unpaid fee items.',
                            'required_fields' => ['Student Search'],
                            'optional_fields' => [],
                        ],
                        [
                            'title' => 'Enter Payment Amount & Cash Tendered',
                            'detail' => 'Select or confirm the fee items being paid, enter the exact Amount to Apply and Cash Received from the student, and double-check the calculated Change.',
                            'required_fields' => ['Payment Amount', 'Cash Received'],
                            'optional_fields' => ['Payer Remarks'],
                        ],
                        [
                            'title' => 'Confirm, Post & Print Student\'s Copy',
                            'detail' => 'Click Post Payment and confirm the summary popup. The official BCP Invoice (Exempt) opens immediately — print and counter-sign the Student\'s Copy before handing over change.',
                            'required_fields' => ['Confirmation'],
                            'optional_fields' => [],
                        ],
                    ],
                    'statuses_and_buttons' => [
                        ['label' => 'Post Payment', 'meaning' => 'Permanently records the cash payment, updates the student\'s SOA, and issues a unique Invoice/OR number.'],
                        ['label' => 'Print Student Copy', 'meaning' => 'Prints the 1-page BCP Invoice (Exempt) formatted for A4 portrait paper.'],
                        ['label' => 'Switch to School Sales', 'meaning' => 'Switches your workspace to non-academic uniforms, books, and supplies.'],
                    ],
                    'common_mistakes' => [
                        [
                            'issue' => 'Student has no unpaid fees listed.',
                            'fix' => 'The student has either fully paid their balance or has not been billed yet by the Accounting Officer. Direct them to the Accounting window for assessment.',
                        ],
                        [
                            'issue' => 'Trying to collect payment for a uniform or ID lace on the Academic Counter.',
                            'fix' => 'Never mix school merchandise with tuition. Switch to School Sales Portal so inventory deducts properly and accounting totals stay separated.',
                        ],
                    ],
                    'handoff' => 'The student\'s balance updates in real time on their Student Portal and inside Accounting Officer/Manager ledgers.',
                ],
                'school_items_pos' => [
                    'title' => 'School Sales POS & Daily Cash Closing',
                    'subtitle' => 'Sell non-academic uniforms, books, and supplies, print itemized invoices, and reconcile end-of-day cash.',
                    'url' => '/modules/payment/pages/cashier/payment-collection-portal.php?view=school-items',
                    'access_mode' => 'POS & Shift Closing',
                    'purpose' => 'Handles all non-academic walk-in store sales separately from tuition, deducts live stock automatically, and records your daily School Sales cash drawer closing.',
                    'when_to_use' => 'Use for every uniform, PE shirt, ID lace, or textbook purchase, and again at end-of-day to submit your Daily Cash Closing.',
                    'steps' => [
                        [
                            'title' => 'Select Buyer & Add Items to Cart',
                            'detail' => 'Search the student (or enter buyer details), pick the item and size/variant, set quantity (within available stock), and add to the sale cart.',
                            'required_fields' => ['Buyer / Student', 'Item & Variant', 'Quantity'],
                            'optional_fields' => ['Sale Remarks'],
                        ],
                        [
                            'title' => 'Collect Cash & Print Itemized Invoice',
                            'detail' => 'Enter Cash Received, verify exact Change, post the School Sale, and print the official BCP Invoice showing each item, quantity, unit price, and total.',
                            'required_fields' => ['Cash Received'],
                            'optional_fields' => [],
                        ],
                        [
                            'title' => 'Submit Daily Cash Closing at End of Shift',
                            'detail' => 'Open the Daily Cash Closing panel below, enter your Opening Float and Actual Counted Cash, review Expected Net Cash (Gross Sales minus Approved Refunds) and any Variance, then submit your closing.',
                            'required_fields' => ['Opening Cash Float', 'Actual Counted Cash', 'Variance Explanation (if non-zero)'],
                            'optional_fields' => ['Shift Notes'],
                        ],
                    ],
                    'statuses_and_buttons' => [
                        ['label' => 'Available Stock Badge', 'meaning' => 'Shows live units on hand; items with 0 stock cannot be sold until Accounting Admin posts a stock delivery.'],
                        ['label' => 'Expected Net Cash', 'meaning' => 'Opening Float + Gross School Sales Cash − Completed Cash Refunds for your shift.'],
                        ['label' => 'Variance', 'meaning' => 'Difference between Actual Counted Cash and Expected Net Cash (₱0.00 means balanced).'],
                    ],
                    'common_mistakes' => [
                        [
                            'issue' => 'Item cannot be added to cart because stock is insufficient.',
                            'fix' => 'Check the live stock count shown on the variant. Ask the Accounting Admin to post a Stock-In delivery if physical shelves were restocked.',
                        ],
                        [
                            'issue' => 'Closing shows a variance after giving a customer a cash refund.',
                            'fix' => 'Make sure the approved Void/Refund request was marked Executed in Void Requests so it deducts from Expected Net Cash.',
                        ],
                    ],
                    'handoff' => 'Completed sales and daily closings automatically populate the Accounting Manager\'s separated School Sales & Daily Cash Reconciliation Report.',
                ],
                'walkin_history' => [
                    'title' => 'Walk-In Transaction History',
                    'subtitle' => 'Review your own completed academic payments and school sales, reprint receipts, and export shift reports.',
                    'url' => '/modules/payment/pages/cashier/walk-in-transaction-history.php',
                    'access_mode' => 'Personal History & Exports',
                    'purpose' => 'Gives you a clean, searchable log of every walk-in transaction you processed, with one-click receipt reprints and Excel/PDF shift exports.',
                    'when_to_use' => 'Use when a student asks for a reprinted receipt, when double-checking a recent sale, or when downloading your daily shift report.',
                    'steps' => [
                        [
                            'title' => 'Filter Your Transactions',
                            'detail' => 'Filter by Date Range, Record Type (Academic Payment vs. School Sale), or search by Student Name or Invoice/Receipt Number.',
                            'required_fields' => [],
                            'optional_fields' => ['Search Keyword', 'Date Range', 'Transaction Type'],
                        ],
                        [
                            'title' => 'Reprint Official Invoice',
                            'detail' => 'Click Print Receipt on any completed row to reopen the BCP Invoice. Reprinted receipts automatically show a clear REPRINT indicator and log an audit event.',
                            'required_fields' => [],
                            'optional_fields' => [],
                        ],
                        [
                            'title' => 'Export Your Shift Summary',
                            'detail' => 'Click Export Excel or Export PDF in the top action bar to download your personal shift summary (showing Gross Sales, Approved Refunds, and Net Cash).',
                            'required_fields' => [],
                            'optional_fields' => [],
                        ],
                    ],
                    'statuses_and_buttons' => [
                        ['label' => 'Print Receipt', 'meaning' => 'Opens the official BCP Invoice for printing or reprinting.'],
                        ['label' => 'Export Excel / PDF', 'meaning' => 'Downloads your exact personal walk-in collections and net cash summary.'],
                    ],
                    'common_mistakes' => [
                        [
                            'issue' => 'Trying to cancel a wrong school sale directly from Transaction History.',
                            'fix' => 'Completed sales cannot be deleted. Open School Sale Void Requests to submit an official Manager-approved refund request.',
                        ],
                    ],
                    'handoff' => 'Exported shift reports can be attached to your physical cash remittance envelope for Accounting verification.',
                ],
                'void_requests' => [
                    'title' => 'School Sale Void & Refund Requests',
                    'subtitle' => 'Request Manager approval for eligible School Sale returns, then execute cash payout and restock.',
                    'url' => '/modules/payment/pages/cashier/school-sale-void-requests.php',
                    'access_mode' => 'Refund Workflow',
                    'purpose' => 'Enforces two-step control for School Sales cash refunds so no money leaves the drawer without Accounting Manager approval and automatic inventory restocking.',
                    'when_to_use' => 'Use when a student returns an eligible purchased school item (such as wrong uniform size) or when a School Sale line was rung up in error.',
                    'steps' => [
                        [
                            'title' => 'Step 1 — Submit a Void / Refund Request',
                            'detail' => 'Select the eligible completed School Sale, pick the line item(s) to refund, enter a clear mandatory reason, and click Submit Request.',
                            'required_fields' => ['Original School Sale', 'Line Item(s)', 'Refund Reason'],
                            'optional_fields' => [],
                        ],
                        [
                            'title' => 'Step 2 — Wait for Accounting Manager Approval',
                            'detail' => 'Do not release cash yet while the request is Pending Approval. The Accounting Manager reviews and approves or rejects the request.',
                            'required_fields' => [],
                            'optional_fields' => [],
                        ],
                        [
                            'title' => 'Step 3 — Execute Cash Payout & Restock',
                            'detail' => 'Once the status changes to Approved, click Execute Refund Payout, hand the exact refund amount to the student, and reprint the updated invoice showing the approved refund deduction.',
                            'required_fields' => ['Execution Confirmation'],
                            'optional_fields' => [],
                        ],
                    ],
                    'statuses_and_buttons' => [
                        ['label' => 'Pending Approval', 'meaning' => 'Submitted to the Accounting Manager; cash must NOT be handed out yet.'],
                        ['label' => 'Approved', 'meaning' => 'Manager cleared the refund; ready for you to click Execute Payout.'],
                        ['label' => 'Completed', 'meaning' => 'Refund cash recorded, item stock automatically returned to inventory, and net cash updated.'],
                        ['label' => 'Rejected', 'meaning' => 'Manager denied the request; review the rejection note.'],
                    ],
                    'common_mistakes' => [
                        [
                            'issue' => 'Giving refund cash to the student before clicking Execute Payout.',
                            'fix' => 'Always wait for Manager Approval AND click Execute Payout so your Daily Cash Closing expected cash stays balanced and inventory restocks.',
                        ],
                    ],
                    'handoff' => 'Completed refunds automatically deduct from your School Sales Daily Cash Closing and appear on the Accounting Manager\'s School Sales Report.',
                ],
            ],
        ];
    }
}
