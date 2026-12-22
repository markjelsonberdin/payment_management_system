# External Cross-Group REST API (`/api/v1`)

All external integrations (Student Portal, Registrar, Enrollment, SMS2 Core) enter strictly through [`index.php`](index.php) and are authenticated by `ServiceGatewayMiddleware` (HMAC-SHA256 `S0-7` service identity, sliding-window rate limit, UUID v4 `X-Correlation-Id`, and `Idempotency-Key` on writes).

## Directory Layout

| Path | Owning Domain / Consumer | Endpoints |
|---|---|---|
| `index.php` | Strangler Gateway Front Controller | Routes all `/api/v1/*` traffic through `StranglerGatewayRouter` |
| `controllers/StudentPortalRestController.php` | Student Portal (`student:self` + `X-Student-Ref`) | `GET /me/billing`, `GET /me/billing/{termId}/soa`, `GET /me/payments`, `POST /me/payment-intents`, `POST /me/payment-intents/{ref}/cancel`, `POST /me/payment-intents/{ref}/resume`, `GET /me/payment-concerns`, `POST /me/payment-concerns` |
| `controllers/RegistrarRestController.php` | Registrar (`billing:students:read`, `enrollment:events:write`) | `GET /registrar/students/{studentRef}/financial-clearance`, `POST /registrar/students/sync` |
| `controllers/EnrollmentRestController.php` | Enrollment (`enrollment:events:write`) | `POST /enrollment/payment-step-events` |
| `controllers/NotificationsRestController.php` | SMS2 Core (`notifications:read`, closes `V-07`) | `GET /notifications`, `POST /notifications/read` |

See [`docs/api/SMS2_CROSS_GROUP_REST_INTEGRATION_GUIDE.md`](../../docs/api/SMS2_CROSS_GROUP_REST_INTEGRATION_GUIDE.md) for signing examples, curl commands, and response schemas.
