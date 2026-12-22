# Staging Environment Requirements — P0-G

- PHP version must match intended deployment (Docker source currently PHP 8.4 Apache); record CLI and Apache versions separately. Required extensions include PDO/MySQL, mbstring, JSON, OpenSSL, fileinfo, curl, zip; SQLite for isolated tests. Ensure `vendor/autoload.php` and Google Vision SDK are present.
- Apache rewrite/headers modules and `.htaccess` rules must be active; private test hostname with TLS.
- MariaDB version, SQL mode, charset/collation, timezone, engines, constraints, indexes, and trigger behavior must match the approved schema-only restore baseline.
- Disposable Payment database with `_test` name, synthetic-only data, least-privilege test credentials, no production network route. Verify database name before fixture writes.
- Isolated Core/auth test service or controlled mocks; synthetic MIS Admin, Accounting Admin, Accounting Officer, Cashier, student, denied/disabled identities. Keep staff ID, Payment `student_id`, and external `user_id` namespaces distinct.
- Dedicated writable test session storage; preserve strict mode, cookie-only, HttpOnly/SameSite/Secure settings, and verify expiry, rotation, logout.
- Mock SMS2 Core/Registrar APIs and provider responses with timeout, unauthorized, malformed, and unavailable cases. Never use real student data.
- PayMongo signed synthetic webhook fixtures/provider mocks only; no live transactions or provider replay. OCR synthetic non-personal fixtures and mocks by default.
- Scheduler/outbox worker runs only against synthetic stage rows; capture retry, idempotency, failure, and backlog evidence.
- Store sanitized versions, artifact SHA, commands/results, schema comparisons, and approvals. Exclude secrets, cookies, tokens, student data, and financial records.
