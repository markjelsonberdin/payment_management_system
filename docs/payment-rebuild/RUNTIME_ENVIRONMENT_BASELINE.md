# Runtime Environment Baseline — P0-F

**Status:** Source configuration inspected; local and HostForge runtime checks not executed. G0 NOT APPROVED.

## Evidence levels

For P0-F, findings are labeled **Verified in source**, **Verified locally at runtime**, **Verified in authorized staging**, **Verified in authorized production**, **Pending**, or **Not applicable**. This checkout review produced source-verified facts only. No HTTP probes, credentials, DB connections, external provider calls, or HostForge actions were made.

## Local XAMPP (source/config expectations)

- Repository root is an Apache document root when served from a local XAMPP htdocs path; direct PHP entry files include `index.php`, `login/login.php`, `dashboard/index.php`, and module pages/API scripts.
- `.htaccess` disables directory indexes, denies sensitive extension/name patterns, blocks `scratch`, `tests`, `docs`, `credentials`, and `private`, and sets several security headers. Whether Apache has `AllowOverride` and mod_rewrite/mod_headers enabled locally was not tested.
- Config auto-detects the application base path or accepts `SMS2_BASE_URL`/`APP_BASE_URL`. Local overrides can be supplied through `config/local.php`; example values in `config/local.example.php` are examples, not active config proof.
- Local source baseline records PHP CLI 8.2.12. XAMPP Apache PHP version and loaded extensions were not queried.
- Composer requires PHP >=8.1, PDO/MySQL, mbstring, JSON, OpenSSL, fileinfo, and Google Cloud Vision. Dockerfile targets PHP 8.4 Apache, installs `pdo_mysql` and `zip`, enables Apache headers/rewrite, listens on port 8000, and checks several extensions/vendor autoload. This is image source evidence, not proof of current deployed image.
- SMS2 Core connection reads `SMS2_DB_*` with generic DB fallbacks; Payment DB connection prefers `PAYMENT_DB_*` and falls back to `DB_*`. Payment sets DB time zone to +08:00. No connection was attempted.

## HostForge

Dockerfile and env-variable references describe intended runtime only. Actual deployment SHA, environment variables/secret mounts, Apache vhost/port mapping, PHP extensions, persistent volumes, cron workers, health-check results, live route reachability, and database endpoints are **Pending**. No deployed app probes were made.

## Entry points, routing, and sessions

- Routing is direct PHP path access; no front-controller rewrite for application routes was established by reviewed `.htaccess`.
- Shared `SMS2SESSID` cookie is root-path, HttpOnly, SameSite=Lax, Secure when HTTPS is detected; strict mode and cookie-only sessions enabled in `config/session.php`.
- Default idle timeout is 30 minutes, optionally set via Core setting; timeout clears/destroys session and redirects to login. Runtime expiry and regeneration behavior need local test. Authentication code and route matrix must be used to establish exact regeneration calls.
- Core DB/session/permission helpers are used in Payment routes. The Payment financial DB is a separate PDO connection. Cross-host session sharing is not proven; current coupling is shared Core session code/cookie in the app deployment.

## Environment variable families (names only)

`SMS2_DB_*`, `PAYMENT_DB_*`, generic `DB_*`, `SMS2_BASE_URL`, `APP_BASE_URL`, `APP_ENV`, `PAYMENT_APP_ENV`, `PAYMENT_SCHOOL_SALES_SELLING_ENABLED`, `PAYMENT_MANAGED_BILLING_DEV_CONTEXT_ENABLED`, `PAYMENT_BULK_BILLING_ENABLED`, `PAYMENT_PRIVATE_RECEIPT_ROOT`, `REGISTRAR_API_BASE_URL`, `REGISTRAR_API_TOKEN`, `REGISTRAR_*_ENDPOINT`, `PAYMONGO_PK_*`, `PAYMONGO_SK_*`, `PAYMONGO_WHSEC_*`, `GOOGLE_APPLICATION_CREDENTIALS`, and `GOOGLE_CLOUD_PROJECT`. No values are recorded.
