# SMS2 Payment Management System

**Architecture:** ADR-001 Hybrid Microservices-First (Strangler API Gateway `/api/v1` & `/internal/v1` + Co-Deployed Financial Core + 3 Container-Ready Low-Risk Extraction Services)  
**Canonical Roles (6):** `mis_admin`, `accounting_admin`, `accounting_manager`, `accounting_officer`, `cashier`, `student`  
**Financial Standard:** Exact integer-centavo (`PaymentMoney` / `DECIMAL`), zero PHP floating-point arithmetic, immutable append-only ledgers & audit logs.

---

## Repository Directory Architecture

```text
SMS2_system/
├── api/
│   ├── v1/                              # External Cross-Group REST API (HMAC-SHA256 S0-7)
│   │   ├── index.php                    # Strangler Gateway front controller
│   │   ├── README.md                    # External REST route map
│   │   └── controllers/                 # Separated REST domain controllers (web-blocked directly)
│   │       ├── StudentPortalRestController.php   (/api/v1/me/*)
│   │       ├── RegistrarRestController.php       (/api/v1/registrar/*)
│   │       ├── EnrollmentRestController.php      (/api/v1/enrollment/*)
│   │       └── NotificationsRestController.php   (/api/v1/notifications/* — closes V-07)
│   └── (captcha, notifications, passkey).php     # Core auth/UI endpoints
│
├── internal/
│   └── v1/                              # Internal Service-to-Service REST API (HMAC-SHA256)
│       ├── index.php                    # Internal Gateway front controller
│       ├── README.md                    # Internal contracts route map
│       └── controllers/
│           └── InternalContractsRestController.php (/internal/v1/*)
│
├── services/                            # Standalone Container-Ready Microservice Packages
│   ├── notification/                    # Notification Service (Dockerfile, /health.php, worker.php)
│   ├── ocr-worker/                      # Manual-Trigger OCR Worker (Dockerfile, /health.php, worker.php)
│   └── fee-catalogue/                   # Fee Catalogue & Policy Service (Dockerfile, /health.php)
│
├── modules/
│   ├── payment/                         # Payment Management System (Financial Core + Staff Portals)
│   │   ├── api/                         # Staff Web Portal AJAX APIs (Session + CSRF + Server RBAC)
│   │   │   ├── accounting/              # Officer, Admin & Manager workflow APIs
│   │   │   ├── cashier/                 # Cashier voids & daily cash closing APIs
│   │   │   ├── mis_admin/               # MIS Admin user, RBAC, PayMongo/OCR config & security APIs
│   │   │   ├── paymongo/                # PayMongo QR Ph checkout & signed webhook intake
│   │   │   └── README.md                # Portal API vs REST API separation map
│   │   ├── includes/                    # Domain Services & Business Functions (see includes/README.md)
│   │   │   ├── bank_recon/              # Bank Reconciliation (AUB CSV, exceptions, 1-to-many concerns)
│   │   │   ├── billing/                 # Canonical Billing Writer + Ready-to-Bill OR-05 engine
│   │   │   ├── gateway/                 # S0-7 HMAC middleware, Strangler router & HTTP adapters
│   │   │   ├── ledger/                  # PaymentLedgerPosting & InProcessPaymentLedger (V-01 closed)
│   │   │   ├── ocr/                     # Manual-Scan-Only Google Vision OCR & quota guard
│   │   │   ├── outbox/                  # Durable service_event_outbox & OutboxDispatcher (S0-5)
│   │   │   ├── paymongo/                # PayMongo client & exact-centavo fee policy
│   │   │   └── *.php                    # Core domain services (Fee Setup, OR-03, School Sales, Concerns, IAM)
│   │   ├── pages/                       # Role-Scoped Portal UI Views (pms-ui, SMS2MoneyFormat, smsPopup)
│   │   │   ├── accounting/              # Accounting Officer workspaces & shared reports
│   │   │   ├── accounting_admin/        # Fee Setup v2, School Sales Catalog/Inventory, Fee Policy
│   │   │   ├── accounting_manager/      # Financial Oversight & OR-03/OR-04/OR-05/SS-BR-11 approval queues
│   │   │   ├── cashier/                 # Walk-in collection, Cash-Only School Sales, Voids & Closing
│   │   │   └── mis_admin/               # Personnel, Role Permissions, PayMongo/OCR & Security Monitoring
│   │   ├── assets/                      # Module CSS & modular ES/IIFE JS workspace controllers
│   │   └── database/migrations/         # Additive Payment DB preflight/migration/validation/rollback SQL
│   └── student-portal/                  # FROZEN transitional student portal (writes routed via Ledger)
│
├── database/migrations/                 # Core DB RBAC, password history, append-only audit & D-4 user split
├── scripts/                             # CLI Workers (outbox-worker.php) — blocked from direct web access
├── includes/ & config/                  # Core authentication, session, security headers (CSP/CSRF) & config
├── docs/                                # Structured Documentation (roadmap/, api/, specs/, or03/, payment-rebuild/)
├── tests/                               # Automated Unit, Security, Static Gate & MariaDB 11.8/10.4 Suites
├── health.php                           # Liveness (`GET /health.php`) & Readiness (`?mode=ready`) probes
├── .htaccess                            # Apache security denies & Strangler Gateway rewrites
└── Dockerfile                           # Primary container build
```

---

## Key Documentation Entry Points

- **Canonical Business Rules Baseline:** [`docs/specs/SMS2_CANONICAL_BUSINESS_RULES_BASELINE.md`](docs/specs/SMS2_CANONICAL_BUSINESS_RULES_BASELINE.md)
- **Master Documentation Index:** [`docs/README.md`](docs/README.md)
- **Pre-January Rebuild Roadmap:** [`docs/roadmap/SMS2_PRE_JANUARY_ROADMAP.md`](docs/roadmap/SMS2_PRE_JANUARY_ROADMAP.md)
- **Production Cutover & Rollback Runbook:** [`docs/roadmap/SMS2_PRODUCTION_CUTOVER_RUNBOOK.md`](docs/roadmap/SMS2_PRODUCTION_CUTOVER_RUNBOOK.md)
- **Cross-Group REST Integration Guide:** [`docs/api/SMS2_CROSS_GROUP_REST_INTEGRATION_GUIDE.md`](docs/api/SMS2_CROSS_GROUP_REST_INTEGRATION_GUIDE.md)
- **Engineering & Security Rules:** [`CLAUDE.md`](CLAUDE.md)
