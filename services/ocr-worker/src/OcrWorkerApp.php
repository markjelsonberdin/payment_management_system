<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../modules/payment/includes/outbox/OutboxDispatcher.php';
require_once __DIR__ . '/../../../modules/payment/includes/ServiceSettingsRepository.php';
require_once __DIR__ . '/../../../modules/payment/includes/ocr/ReceiptOcrProcessor.php';

/**
 * Extraction Package 2: SMS2 OCR Worker Microservice.
 *
 * Strict Governance Invariants:
 * - Consumes ONLY explicit manual-trigger `evidence.ocr_requested` events (`manual_trigger === true`).
 * - Refuses any event lacking `manual_trigger === true` or `actor_user_id` (zero auto-scan on student upload!).
 * - Reads configuration exclusively from `ocr_service_config` via `ServiceSettingsRepository(OWNER_OCR_SERVICE)` (S0-6).
 * - Never auto-approves, rejects, resolves, or populates Accounting-verified fields.
 * - Rollback: stop worker and run `ReceiptOcrProcessor::scan()` synchronously in `ocr-scan-concern.php`.
 */
final class OcrWorkerApp
{
    /** @var callable(int,int,bool):array<string,mixed> */
    private $scanInvoker;

    /**
     * @param (callable(int,int,bool):array<string,mixed>)|null $scanInvoker Optional injectable scan callback for tests
     */
    public function __construct(
        private readonly PDO $pdo,
        ?callable $scanInvoker = null
    ) {
        $this->scanInvoker = $scanInvoker ?? function (int $concernId, int $actorId, bool $controlledRetry): array {
            $processor = new ReceiptOcrProcessor(
                $this->pdo,
                new GoogleVisionOcrService(),
                new PrivateReceiptStorageService(null, $this->pdo),
                new OcrUsageGuardService($this->pdo),
                new ReceiptParserService(),
                new ReceiptEvidenceService($this->pdo)
            );
            return $processor->scan($concernId, $actorId, $controlledRetry);
        };
    }

    /**
     * Processes one batch of explicit manual `evidence.ocr_requested` outbox events.
     *
     * @return array{worker_id:string,processed:int,delivered:int,failed:int,dead_lettered:int}
     */
    public function consumeBatch(string $workerId, int $limit = 10, ?string $nowIso = null): array
    {
        $dispatcher = new OutboxDispatcher($this->pdo);
        $settingsRepo = new ServiceSettingsRepository($this->pdo);
        $invoker = $this->scanInvoker;

        $dispatcher->registerHandler(ServiceEventOutbox::EVENT_EVIDENCE_OCR_REQUESTED, static function (array $event) use ($settingsRepo, $invoker): string {
            $p = $event['payload'] ?? [];
            if (($p['manual_trigger'] ?? false) !== true) {
                throw new InvalidArgumentException('OCR_MANUAL_TRIGGER_REQUIRED: Automatic OCR scanning on upload is prohibited.');
            }
            $concernId = (int) ($p['concern_id'] ?? 0);
            $actorId = (int) ($p['actor_user_id'] ?? 0);
            $controlledRetry = ($p['retry'] ?? false) === true;
            if ($concernId <= 0 || $actorId <= 0) {
                throw new InvalidArgumentException('OCR_REQUEST_INVALID: concern_id and actor_user_id are required.');
            }
            $enabled = $settingsRepo->get(ServiceSettingsRepository::OWNER_OCR_SERVICE, 'ocr_enabled', '0');
            if ($enabled !== '1') {
                throw new RuntimeException('OCR_DISABLED: OCR service is currently disabled in ocr_service_config.');
            }

            $res = $invoker($concernId, $actorId, $controlledRetry);
            if (empty($res['success'])) {
                throw new RuntimeException('OCR_SCAN_FAILED: ' . (string) ($res['error'] ?? 'Unknown OCR error'));
            }
            return 'Manual OCR scan completed for Concern #' . $concernId . ' (request=' . (string) ($res['request_id'] ?? 'n/a') . ', supporting evidence only).';
        });

        return $dispatcher->dispatchOnce(
            $workerId,
            $limit,
            ServiceEventOutbox::SERVICE_EVIDENCE_OCR,
            ServiceEventOutbox::EVENT_EVIDENCE_OCR_REQUESTED,
            $nowIso
        );
    }
}
