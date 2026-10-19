# Hostforge Deployment and PMS Cleanup Audit

Date: 2026-10-19  
Audit branch: `codex/hostforge-image-optimization`

## Confirmed deployment baseline

The supplied Hostforge log for `f4ae87be159d25989533f7ff730bd8f3b1092d8d` reports:

| Metric | Before | Evidence |
| --- | ---: | --- |
| Total deployment elapsed | 24m 29s | User-provided Hostforge log |
| Docker build | 4s | User-provided Hostforge log; PHP extension step was cached |
| Build context | 18.54 MB | User-provided Hostforge log |
| Reported image size | 538,638,229 bytes (~514 MiB) | User-provided Hostforge log; whether this is compressed or unpacked size is unspecified |
| Wait for two image copies | 14m 22s | User-provided Hostforge log |
| Image transfer | 8m 50s | User-provided Hostforge log |

The build itself accounts for only a small part of the measured deployment. The reported queue wait and transfer dominate. Repository changes can reduce image payload, but the repository does not control the observed provider queue.

## Docker and runtime findings

- The current base is `php:8.4-apache-bookworm`. The single build stage installs `libzip-dev`, compiles `pdo_mysql` and `zip`, changes Apache to port 8000, enables `headers` and `rewrite`, copies the application, and checks the PHP extensions and Composer autoloader.
- Apache port 8000 and `/health.php` are part of the existing Hostforge runtime contract. No port or health-route change is proposed.
- `composer.json` has one direct library dependency, `google/cloud-vision`; `vendor/` is tracked and totals 10,473,203 bytes across 1,530 files. The Vision SDK depends on the Google API/gRPC PHP libraries. The native `ext-grpc` extension is only suggested by the package metadata and is not installed by the current image.
- `vendor/grpc/grpc/etc/roots.pem` is 264,440 bytes and is explicitly retained. The image validation checks for the Vision client, PHP gRPC class, and readable CA certificates.
- The working tree has 2,092 tracked files totaling 19,189,030 bytes. The source context is small next to the reported image. The Docker base and OS/runtime layers therefore need layer-history evidence before anyone can attribute the image size to an individual layer.
- There is no Docker CLI or daemon in this workspace, so local `docker history`, image inspection, image build, and container health checks are unavailable here. The current layer-by-layer contributions and post-change image size remain unmeasured.

### Production-context exclusions

The production Docker context now excludes vendor documentation and the gRPC-GCP `cloudprober` development program. The tracked files matched by these exclusions total 3,011,045 bytes (2,311,604 bytes for `cloudprober`; 699,441 bytes for Markdown/docs). These are source-tree byte counts, not a claimed image-size or transfer-time reduction. Package license files and the gRPC CA bundle remain included. Runtime upload directories are also excluded from the build context; they remain writable runtime paths created by the image.

The validation workflow records the Docker build duration, unpacked image size from Docker Engine, and `docker history` layer sizes. These are useful structural measurements, but the Docker Engine size must not be compared as if it were Hostforge's transfer byte count unless Hostforge confirms the same measurement basis.

## Hostforge versus repository control

| Stage | Control | Finding |
| --- | --- | --- |
| Docker instructions, files copied, base image, extensions | Repository | Can be changed and measured in the release-image workflow. |
| GitHub Actions BuildKit cache | Repository/GitHub Actions | Applies to that workflow's builder only. It does not configure Hostforge's separate source build. Docker documents external caches as explicit builder import/export settings. |
| 14m 22s wait for two image copies | Hostforge/provider | The supplied log identifies provider-side waiting. No repository setting shown in the log controls its queue or copy concurrency. |
| 8m 50s image transfer | Hostforge/provider and image payload | A smaller image may help if the provider transfers fewer bytes or reuses existing layers. Hostforge's layer-cache, incremental-transfer, and concurrency behavior is unverified. |
| Deployment queue, worker count, regional image distribution | Hostforge/provider | Requires provider dashboard settings or support confirmation. Do not promise repository changes will remove this delay. |

No authoritative provider documentation or account access that matches the Hostforge deployment panel was available during this audit. Provider-side cache reuse, incremental transfers, concurrency controls, and whether copies share a registry layer cache are therefore marked **unverified**. The public results found during research did not establish those capabilities for this specific deployment.

## Cleanup candidates and decisions

| Candidate | Evidence | Dependencies / risk | Action |
| --- | --- | --- | --- |
| Disabled CRAD proposal-board implementation in `dashboard/index.php` | A 319-line legacy view was enclosed in `if (false)` and followed by the live role-aware dashboard. | Removing the unreachable branch does not change runtime behavior; syntax and dashboard regressions are still required. | Removed the dead branch; retained the active dashboard. |
| `vendor/google/grpc-gcp/cloudprober` | The 2,311,604-byte directory is a standalone development probe, outside the package's runtime Composer autoload mapping. | Accidentally removing `google/grpc-gcp`, `grpc/grpc`, generated Vision code, or the CA bundle could break OCR. The runtime image guards preserve/check these pieces. | Excluded only `cloudprober` from the Docker context; no runtime package files were deleted. |
| Vendor Markdown and `docs/` | 80 tracked documentation files total 699,441 bytes. Composer runtime autoload maps PHP code; package license files use `LICENSE`/`LICENSE.txt` and remain. | A package may have an unusual runtime read of a documentation file; no such dependency was found in app code or Composer autoload metadata. | Excluded vendor Markdown, docs, and package `.github` folders from the production context; the image scan checks the exclusions. |
| OCR technical-status regression assertion | The test searched for `nonBillableAuthenticationStatus()` while production calls `nonBillableAuthenticationStatus($correlationId)`. This made the order assertion fail even though the request validates the correlation ID first. | Test-only correction; no OCR service or provider behavior changed. | Updated the assertion to match the actual call. The regression then passed all 88 checks. |
| Duplicate MIS permission API files | `role-permission-update.php` and `role-permissions.php` are byte-identical retired routes returning HTTP 410. Two regression suites reference both paths. | Removing either route could break stale clients or those compatibility checks. | Preserved both pending an API deprecation decision. |
| Duplicate health endpoint files | `health.php` and `welcome/health.php` are byte-identical. Hostforge health validation uses `/health.php`; other callers are not fully known. | Deleting a public URL risks an external health-check or bookmark dependency. | Preserved both. |
| Duplicate school-logo assets | Three PNG paths have identical hashes, but all three names are referenced by active pages, receipts, the login flow, and shared navigation. | Renaming/removing public assets may break cached pages or external links. | Preserved the public paths. |
| Composer dependencies and gRPC/CA runtime | Google Vision and gRPC packages are present in the Composer dependency graph; CA roots are used for TLS. | Removing these would risk Google OCR or TLS verification. | Preserved. No Composer package was removed. |
| Payment, ledger, billing, RBAC, audit, migrations, and financial history | These have active routes, services, permissions, or migration/rollback references and are explicitly protected by the task. | Deletion could affect money movement, auditability, access control, or historical records. | No such code, schema, or data was deleted or modified. |

This cleanup audit used repository references, Composer metadata, hashes, and the existing regression references. It did not run a production database query or alter records. A complete runtime call graph and provider filesystem/volume contract are not available from the repository alone.

## Base-image decision

The base remains `php:8.4-apache-bookworm`. A PHP-FPM/Alpine replacement would change the web server/runtime stack; an alternate Debian tag or multi-stage extension build needs a measured image comparison and checks for PHP 8.4 ABI compatibility, Apache modules/port configuration, `libzip` runtime linkage, Vision/gRPC execution, TLS roots, and Hostforge's port/health contract. Since the local Docker daemon is unavailable and the base layers are the likely dominant image contribution, no unvalidated base switch was made.

## After-change measurements

| Metric | After | Status |
| --- | ---: | --- |
| Docker image size / layer contribution | — | Unmeasured: Docker CLI/daemon unavailable |
| Docker build duration | — | Unmeasured: Docker CLI/daemon unavailable |
| Hostforge queue duration | — | Unmeasured: no deployment was run |
| Hostforge image-transfer duration | — | Unmeasured: no deployment was run |
| Total Hostforge deployment duration | — | Unmeasured: no deployment was run |

Local `php health.php` returns `{"status":"ok","service":"SMS2"}` in CLI mode. No local HTTP listener was available on port 80, and no Docker daemon was available, so the Apache/container health check was not executed locally. The release-image workflow contains that container health check for a Docker-enabled runner.

The measured cleanup only removes approximately 3.01 MB of non-runtime source from the Docker context. Any transfer-time benefit must be measured in Hostforge; a large end-to-end improvement cannot be claimed from these exclusions.

## Rollback

Revert the isolated branch changes to restore the previous sidebar target, dead dashboard block, Docker context, and workflow. No database migration or production data change is part of this branch. Do not release until the release-image build, runtime guards, and applicable regression/health checks pass and the Hostforge queue/transfer behavior is confirmed or explicitly accepted.
