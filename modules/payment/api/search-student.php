<?php
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/authentication.php';
require_once __DIR__ . '/../database/db_connect.php';
require_once __DIR__ . '/../includes/RegistrarStudentClient.php';

header('Content-Type: application/json');
if (!isAuthenticated() || !userCanAccessModule('billing.individual.process')) {
    smsLogAccessDenied('Student search');
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'FORBIDDEN']);
    exit;
}
$student_number = $_GET['student_number'] ?? '';

// Do not run a lookup for partial input. The deployed payment records use
// the canonical S + 9 digits student-number format.
if (!preg_match('/^S\d{9}$/i', $student_number)) {
    echo json_encode(['success' => false]);
    exit;
}

try {
    $client = new RegistrarStudentClient($pdo);
    $student = $client->getAndSyncStudent($student_number);
    
    if ($student) {
        $studentId = (int) ($student['student_id'] ?? 0);
        $existingBillingId = null;
        if ($studentId > 0) {
            try {
                $openTermId = $pdo->query("SELECT academic_term_id FROM academic_terms WHERE status = 'OPEN' LIMIT 1")->fetchColumn();
                if ($openTermId !== false && (int) $openTermId > 0) {
                    $bStmt = $pdo->prepare("SELECT billing_id FROM billing WHERE student_id = ? AND academic_term_id = ? ORDER BY billing_id DESC LIMIT 1");
                    $bStmt->execute([$studentId, (int) $openTermId]);
                    $bId = $bStmt->fetchColumn();
                    if ($bId !== false && (int) $bId > 0) {
                        $existingBillingId = (int) $bId;
                    }
                }
            } catch (Throwable) {
                $existingBillingId = null;
            }
        }
        $rawYear = $student['year_level'] ?? null;
        $yearInt = null;
        if ($rawYear !== null && preg_match('/\d+/', (string) $rawYear, $ym)) {
            $yearInt = (int) $ym[0];
        }
        echo json_encode([
            'success' => true,
            'name' => trim((string) ($student['full_name'] ?? 'Unknown Student')),
            'student_id' => $studentId,
            'student_number' => (string) ($student['student_number'] ?? $student_number),
            'program_code' => strtoupper(trim((string) ($student['course'] ?? $student['program_code'] ?? ''))),
            'year_level' => $yearInt,
            'year_level_label' => (string) ($rawYear ?? ''),
            'student_type' => (string) ($student['student_type'] ?? 'Continuing'),
            'enrollment_status' => (string) ($student['enrollment_status'] ?? $student['status'] ?? 'Enrolled'),
            'existing_billing_id' => $existingBillingId,
        ]);
        exit;
    }
    
    echo json_encode(['success' => false]);
} catch (Exception $e) {
    error_log('Student search failed: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Student lookup failed.']);
}
?>
