<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../modules/payment/includes/gateway/ServiceGatewayMiddleware.php';
require_once __DIR__ . '/../../../modules/payment/includes/outbox/ServiceEventOutbox.php';

/**
 * External REST API Controller — Enrollment Integration (`/api/v1/enrollment/*`).
 */
final class EnrollmentRestController
{
    public function __construct(private readonly PDO $pdo) {}

    public function receivePaymentStepEvent(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $body = $request->jsonBody();
        $studentNumber = trim((string) ($body['student_number'] ?? ''));
        $eventType = trim((string) ($body['event_type'] ?? 'enrollment.ready_for_payment'));
        $academicYear = trim((string) ($body['academic_year'] ?? ''));
        $semester = trim((string) ($body['semester'] ?? ''));

        if ($studentNumber === '' || $academicYear === '' || $semester === '') {
            throw new GatewayRouteException('INVALID_ENROLLMENT_EVENT', 'student_number, academic_year, and semester are required.');
        }

        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, $studentNumber);

        $outboxResult = null;
        if ($this->tableExists('service_event_outbox')) {
            $outboxResult = (new ServiceEventOutbox($this->pdo))->publish(
                ServiceEventOutbox::SERVICE_BILLING,
                $eventType,
                'enrollment:' . $caller->idempotencyKey,
                'student_enrollment',
                $studentNumber . ':' . $academicYear . ':' . $semester,
                [
                    'student_number' => $studentNumber,
                    'student_id' => $student['student_id'],
                    'academic_year' => $academicYear,
                    'semester' => $semester,
                    'program_code' => $body['program_code'] ?? $student['course'],
                    'year_level' => $body['year_level'] ?? $student['year_level'],
                    'source_client' => $caller->client,
                ],
                $caller->correlationId
            );
        }

        return new GatewayHttpResponse(
            ($outboxResult && !empty($outboxResult['duplicate'])) ? 200 : 201,
            [
                'ok' => true,
                'correlation_id' => $caller->correlationId,
                'data' => [
                    'accepted' => true,
                    'student_number' => $studentNumber,
                    'academic_year' => $academicYear,
                    'semester' => $semester,
                    'outbox' => $outboxResult,
                ],
            ],
            ['X-Correlation-Id' => $caller->correlationId]
        );
    }

    private function tableExists(string $table): bool
    {
        try {
            $stmt = $this->pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1');
            $stmt->execute([$table]);
            return (bool) $stmt->fetchColumn();
        } catch (Throwable) {
            return false;
        }
    }
}
