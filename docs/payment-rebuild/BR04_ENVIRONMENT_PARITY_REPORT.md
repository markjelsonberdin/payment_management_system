# BR-04 Environment Parity Report

**Evidence date:** 2026-10-27. **Result: local tool versions observed; application runtime isolation not proven. HostForge parity PENDING.**

## Local checkout facts

| Component | Evidence | Status / limit |
|---|---|---|
| PHP CLI | `C:\xampp\php\php.exe -v`: PHP 8.2.12, 64-bit ZTS | LOCAL RUNTIME VERIFIED (CLI only) |
| PHP CLI modules | `php -m`: includes PDO, pdo_mysql, pdo_sqlite, curl, mbstring, openssl, fileinfo, zip, session | LOCAL RUNTIME VERIFIED (CLI only; not Apache SAPI) |
| Apache binary | `C:\xampp\apache\bin\httpd.exe -v`: Apache 2.4.58 Win64 | LOCAL RUNTIME VERIFIED (binary version only) |
| Apache process | Process inventory showed no `httpd` process during inspection | LOCAL RUNTIME VERIFIED (point-in-time only) |
| Apache/PHP SAPI, vhost, rewrite/headers modules | Not queried via live app; config not validated with app requests | PENDING |
| Local override | `config/local.php` absent | LOCAL FILE CHECK |
| Payment env file | `modules/payment/.env` present; values never printed | LOCAL FILE CHECK; sensitive config risk |
| DB endpoint class | Metadata-only parse classified configured DB host as loopback; database name was not explicitly test-named | Local target not proven to be disposable/test; NO REQUEST MADE |
| External provider config | `.env` contains PayMongo test and live secret variable assignments and a Google credential-path assignment; values/path not disclosed | Potential live external capability; provider requests prohibited in this task |
| Registrar endpoint | No process env base URL; local `.env` did not expose a Registrar base URL key | Source can derive endpoint from current host; still no request |
| XAMPP MySQL/MariaDB runtime | No client connection or server process verification performed in this task | PENDING |

The local `.env` is parsed by Payment bootstrap and contains live provider configuration. A loopback DB host does not prove that the database is a disposable test DB. Therefore no local HTTP request was safe to make based on available evidence. No application route, session, DB, or provider was exercised.

## HostForge environment

No authorized deployment metadata was supplied or queried. Deployed SHA/image digest, PHP/Apache versions, extensions, environment-variable presence, DB target, route mapping, health checks, volume/session setup, provider test/live mode, webhook registration, and worker schedules remain **PENDING**. Dockerfile values describe intended build only, not the running HostForge environment.

## Parity actions

Release/Deployment must supply sanitized local/staging/deployed manifests; DBA confirms database target/environment and version; Security validates secrets and network isolation. No secret values, endpoint URLs, hostnames, or credentials should enter this document or general repo.
