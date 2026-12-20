<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../modules/payment/includes/gateway/ServiceGatewayMiddleware.php';
require_once __DIR__ . '/../../../modules/payment/includes/StudentBalanceReadModelService.php';

/**
 * External REST API Controller — Registrar Integration (`/api/v1/registrar/*`).
 */
final class RegistrarRestController
{
    public function __construct(private readonly PDO $pdo) {}

    public function getFinancialClearance(VerifiedServiceCaller $caller, string $studentRef): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, $studentRef);
        $summary = (new StudentBalanceReadModelService($this->pdo))->studentAccountSummary($student['student_id']);
        $totalOutstandingCentavos = (int) ($summary['consolidated_outstanding_centavos'] ?? 0);

        return new GatewayHttpResponse(
            200,
            [
                'ok' => true,
                'correlation_id' => $caller->correlationId,
                'data' => [
                    'student_number' => $student['student_number'],
                    'full_name' => $student['full_name'],
                    'financially_cleared' => $totalOutstandingCentavos === 0,
                    'consolidated_outstanding' => $summary['consolidated_outstanding'] ?? '0.00',
                    'consolidated_outstanding_centavos' => $totalOutstandingCentavos,
                    'available_student_credit' => $summary['student_credit']['available_credit'] ?? '0.00',
                    'terms_count' => count($summary['terms'] ?? []),
                ],
            ],
            ['X-Correlation-Id' => $caller->correlationId]
        );
    }

    public function syncStudent(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $body = $request->jsonBody();
        $studentNumber = trim((string) ($body['student_number'] ?? ''));
        $fullName = trim((string) ($body['full_name'] ?? ''));
        $program = trim((string) ($body['program_code'] ?? $body['course'] ?? ''));
        $yearLevel = trim((string) ($body['year_level'] ?? ''));
        $status = trim((string) ($body['enrollment_status'] ?? 'Enrolled'));

        if ($studentNumber === '' || $fullName === '' || $program === '' || $yearLevel === '') {
            throw new GatewayRouteException('INVALID_STUDENT_PAYLOAD', 'student_number, full_name, program_code, and year_level are required.');
        }

        $stmt = $this->pdo->prepare('SELECT student_id FROM students WHERE student_number = ? LIMIT 1');
        $stmt->execute([$studentNumber]);
        $existingId = $stmt->fetchColumn();

        if ($existingId !== false) {
            $this->pdo->prepare(
                'UPDATE students SET full_name = ?, course = ?, year_level = ?, status = ? WHERE student_id = ?'
            )->execute([$fullName, $program, $yearLevel, $status, (int) $existingId]);
            $action = 'updated';
            $studentId = (int) $existingId;
        } else {
            $userId = (int) ($body['user_id'] ?? 0);
            $this->pdo->prepare(
                'INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([$userId > 0 ? $userId : 0, $studentNumber, $fullName, $program, $yearLevel, $status]);
            $action = 'created';
            $studentId = (int) $this->pdo->lastInsertId();
        }

        return new GatewayHttpResponse(
            $action === 'created' ? 201 : 200,
            [
                'ok' => true,
                'correlation_id' => $caller->correlationId,
                'data' => [
                    'action' => $action,
                    'student_number' => $studentNumber,
                    'student_id' => $studentId,
                    'synced_at_utc' => gmdate('c'),
                ],
            ],
            ['X-Correlation-Id' => $caller->correlationId]
        );
    }
}
