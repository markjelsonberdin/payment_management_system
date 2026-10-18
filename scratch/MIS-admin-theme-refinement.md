# MIS Admin theme and component refinement

Date: 2026-10-08 (Asia/Singapore)

## Root causes

- `assets/css/app-redesign.css` applied fixed dark foregrounds to the shared navbar in both themes. The same stylesheet supplied outline-button hover backgrounds without changing their foreground, producing dark-on-dark labels.
- MIS component styles contained fixed light backgrounds, dark foregrounds, pale borders, and fixed status colors. The compatibility stylesheet covered parent headings/cards but missed nested metric values, personnel names, credential metadata, filters, and snapshot tiles.
- OCR maintained a second collection of hardcoded dark tile overrides. These duplicated the existing SMS2 theme contract and left some foregrounds unchanged.
- The shared paragraph compatibility rule overrode the white-on-brand PayMongo readiness description.

## Corrections

- Existing `data-theme` / `data-bs-theme` and `SMS2Theme` handling remain unchanged. Components now resolve the shared SMS2 surface, text, heading, primary, border, input, and status tokens directly, so theme changes need no JavaScript repaint or reload.
- Local `--security-*`, `--dash-*`, `--pm-*`, and `--ocr-*` aliases resolve shared tokens. Status foregrounds blend shared accents with `--sms-text-strong` for improved contrast; tinted surfaces resolve against `--sms-surface-solid`.
- Corrected `.security-summary-value`, `.security-snapshot-row`, `.security-recent-copy`, `.security-filter-grid`, `.security-personnel`, `.security-modal-detail`, `.mis-dashboard-kpi-value`, `.mis-integration-card`, `.paymongo-detail strong`, `.paymongo-credential-header`, `.paymongo-credential-row`, `.paymongo-mask`, OCR metric/diagnostic tiles, and personnel modal fields.
- Scoped Bootstrap `--bs-btn-*` state variables and foreground/background rules to MIS containers in `payment-mis-admin.css`. Hover, focus-visible, active, disabled, and loading keep stable sizing and inherited icon colors.
- Removed Security Monitoring's Refresh markup, listener, disabled/spinner updates, and header button-only styling. Initial load, filter submit/reset, pagination, event dialogs, and unlock reload remain.
- Locked Accounts uses Tabler `ti-lock`; Failed Attempts uses `ti-login`; PayMongo provider connection uses `ti-plug-connected`, webhook uses `ti-webhook`, and readiness uses `ti-shield-check`. Shared icon alignment retains existing container dimensions.
- PayMongo buttons expose `aria-busy`; Test Connection spins its existing icon during its request. No endpoint or payload changes.
- Removed redundant fixed dark OCR tile overrides. Kept the existing brand gradient, layout, breakpoints, and restored dashboard content.

## Files modified for this request

Shared files:
- `assets/css/app-redesign.css`: two navbar foreground declarations use shared tokens; layout unchanged.
- `includes/header.php`: cache revisions only.
- `modules/payment/assets/css/payment-theme-compat.css`: exclude readiness-banner description from muted paragraph rule.
- `modules/payment/assets/css/payment-mis-admin.css`: shared MIS tokens, modal surfaces, scoped button states and icon alignment.

MIS styles:
- `modules/payment/assets/css/mis/mis-admin-dashboard.css`
- `modules/payment/assets/css/mis/security-monitoring.css`
- `modules/payment/assets/css/mis/paymongo-config.css`
- `modules/payment/assets/css/mis/google-ocr-config.css`
- `modules/payment/assets/css/mis/google-ocr-colors.css`

UI behavior and asset references:
- `modules/payment/assets/js/payment-security-monitoring.js`
- `modules/payment/pages/mis_admin/security-monitoring.php`
- `modules/payment/pages/mis_admin/online-payment-integration.php`
- `modules/payment/pages/mis_admin/dashboard.php` (cache revisions; previous restored content preserved)
- `modules/payment/pages/mis_admin/google-ocr-integration.php` (cache revisions)
- `modules/payment/pages/mis_admin/payment-user-management.php` (cache revision)
- `modules/payment/pages/mis_admin/roles-permissions.php` (cache revision)

The pre-existing dashboard JavaScript restoration and Hostforge audit SQL were retained. No backend service, API contract, role policy, database, audit event, financial rule, or deployment was changed.

## Validation

Isolated headless Chrome fixtures use the actual page markup, stylesheet order, theme manager, dashboard/security scripts, PayMongo inline script, and Tabler font. PHP-generated sections are partial fixtures; API responses are synthetic. No deployed credentials or provider requests are used.

- Dashboard, Security Monitoring, PayMongo, Google OCR, and Payment Users: light/dark at 1440, 768, and 390 px; 30 page/theme/width combinations passed without document overflow.
- Live theme switches changed computed colors without reload.
- Security initial loading and filter submission worked with mocked responses; Refresh is absent. Metric icon glyphs are available from the project's Tabler font.
- PayMongo Test Connection and Refresh: actual event handlers exercised with delayed mocked requests; busy/disabled states entered and cleared. Hover/focus/disabled text and icons remained visible and inherited matching colors; button widths stayed stable.
- Representative Accounting/Cashier cards, headings, text, inputs, buttons, and tables: baseline/current computed style comparison unchanged in both themes. Shared navbar foreground changes are intentional.
- Changed PHP templates and header passed PHP syntax checks; dashboard/security scripts passed JavaScript syntax checks; whitespace validation passed.
- Existing MIS Overview regression passed 15 checks.
- MIS-6's old `Failed Sign-ins` assertion was stale; the canonical production label is `Failed Attempts`. The test-only assertion now matches it and all 63 MIS-6 checks pass.
- Roles & Permissions was rendered in headless Chrome with its actual page markup, stylesheets, `SMS2Theme` manager, and `payment-role-permissions.js`; the API response was synthetic and read-only. Light/Dark at 1440, 768, and 390 px passed, with no horizontal overflow or browser errors. The fixture populated 5 role tabs, 10 module rows, filters, and permission controls, including disabled protected controls. Theme switching updated computed text colors without reload. Screenshots and computed styles are in `mis-roles-permissions-*.png` and `mis-roles-permissions-validation.json`.
- Core regressions passed: MIS Overview (15), MIS-6 Security Monitoring (63), MIS Roles & Permissions (18), configurable permission management (20), and canonical PMS RBAC (208). `git diff --check` passed.
- The broader MIS-8 and MIS-9 navigation suites remain blocked by a stale assertion expecting `Payment Administration`. Current checked-in configuration uses `MIS ADMIN`, and the MIS route list uses `['MIS ADMIN', 'Integrations', 'Security']`. No production navigation was changed to satisfy those assertions.

## Remaining verification

Authenticated Hostforge rendering, real provider connectivity, and populated production records were not tested. The Roles & Permissions fixture uses synthetic data and does not connect to Hostforge. The suite checks representative other-portal components, not every Accounting/Cashier page. Tabler remains the project's existing CDN dependency.

Screenshots and computed-style results are saved in the chat visualization directory as `mis-*-light.png`, `mis-*-dark.png`, `mis-theme-validation.json`, and `mis-roles-permissions-validation.json`. Nothing was pushed, committed, or deployed.
