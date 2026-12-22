# BR-04 API Contract Validation

**Evidence level:** SOURCE VERIFIED for contracts visible in local source; remote availability and owner approval are PENDING. No external API calls were made.

## SMS2 Core

- Browser staff authentication/authorization uses Core PHP session, `users.id`, and Core-backed permissions; not a REST call for the main session path.
- Payment obtains Core PDO through Core config for some audit/config operations. Exact cross-module API boundaries and any Core HTTP endpoints must be confirmed from the integration matrix and owner docs.
- Current permission failure is fail closed according to source review. No deployed Core contract or production grants were queried.

## Registrar / Student Portal

- `RegistrarStudentClient` checks Payment-side student cache first, then GETs the configured or derived student-search endpoint with `student_number`; timeout 5 seconds, no retry, no bearer auth visible in that client; missing/malformed/unsuccessful results return null. A resolved student is synced into Payment reference cache.
- `RegistrarCohortClient` calls configured active-context/cohorts/cohort-students GET endpoints; optional Bearer token from environment; timeout 8 seconds; no retry visible; missing config/unavailable/malformed JSON produces classified exceptions.
- Registrar/Core owns identity/cohort source; Payment owns local billing reference/snapshots. A fallback setting `user_id` from returned `student_id` exists in legacy search normalization and must be owner-reviewed before identity migration; do not infer numeric equivalence.
- Endpoint availability, actual response schema/version, TLS/auth policy, and production/local URL parity remain PENDING.

## PayMongo

- `PayMongoService` targets `https://api.paymongo.com/v1`; Basic auth; cURL connect timeout 10 seconds and total timeout 30 seconds.
- Source methods include GET `/webhooks`, POST `/checkout_sessions` with optional `Idempotency-Key`, GET checkout session/payment intent, and other payment creation/attach operations. This audit did not call any provider method.
- PayMongo webhook is a separate inbound POST contract authenticated by HMAC signature/timestamp checks, not browser session/CSRF. Deployed registration, secrets, reachability, retry and duplicate delivery remain PENDING.
- No provider availability, credential correctness, channel availability, or live transaction was tested.

## Google Cloud Vision OCR

- Source uses Google Cloud Vision client/service for `DOCUMENT_TEXT_DETECTION`, with Application Default Credentials path and project settings from environment. Private receipt storage/quota/cache/audit are Payment responsibilities.
- No image was submitted and no token/provider call was made. SDK timeout/retry and current credential/API enablement are not validated. Runtime/provider status remains PENDING.

## Validation conclusion

Source contracts are documented, but no mock server or isolated integration harness was verified safe/available during this task. Remote contract acceptance by Core, Registrar, Payment, and Security owners is still outstanding. Use deterministic mocks for schema, auth, timeout, malformed response, retry/idempotency, and unavailable-service cases before authorized staging tests.
