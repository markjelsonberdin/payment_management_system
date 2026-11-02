<?php
/**
 * RegistrarStudentClient
 * Handles communication with the External SMS2 Registrar API.
 * Keeps the Payment Module decoupled from external database structures.
 */

class RegistrarStudentClient {
    private $apiUrl;
    private $pdo;

    public function __construct($pdo) {
        // Read from REGISTRAR_API_BASE_URL (defined in config or .env)
        $this->apiUrl = defined('REGISTRAR_API_BASE_URL') ? REGISTRAR_API_BASE_URL . "/students/search" : null;
        
        $this->pdo = $pdo;
    }

    /**
     * Retrieves student info from Registrar API and syncs it to the local cache.
     * @param string $student_number
     * @return array|null
     */
    public function getAndSyncStudent($student_number) {
        $student_number = trim($student_number);
        if (empty($student_number)) return null;

        try {
            // The payment database cache is authoritative for payment modules.
                // students.student_number is the external-facing identifier while
            // students.student_id is the numeric key used by billing.
            $stmt = $this->pdo->prepare("
                SELECT 
                    student_id,
                    user_id,
                    student_number,
                    full_name,
                    course AS course_id,
                    year_level,
                    status
                FROM students
                WHERE LOWER(student_number) = LOWER(:student_number)
                   OR CAST(student_id AS CHAR) = :student_id
                LIMIT 1
            ");
            $stmt->execute([
                ':student_number' => $student_number,
                ':student_id' => $student_number,
            ]);
            $student = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('Payment student cache lookup failed: ' . get_class($e));
            return null;
        }

        // The Payment reference may lag behind SMS2 Core. Resolve a missing
        // student through the Core API rather than querying its users table.
        if (!$student) {
            $student = $this->fetchFromRegistrar($student_number);
        }

        if (!$student) {
            return null;
        }
        
        // 2. Sync to Local Reference Cache (students)
        $this->syncLocalReference($student);

        return $student;
    }

    private function fetchFromCore($studentNumber) {
        require_once ROOT_PATH . '/config/database.php';
        $core = db();
        if (!$core) {
            return null;
        }
        $stmt = $core->prepare(
            "SELECT id, student_id, full_name, status FROM users
             WHERE role_key = 'student' AND student_id = ? LIMIT 1"
        );
        $stmt->execute([$studentNumber]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        return [
            'student_id' => $row['id'],
            'user_id' => $row['id'],
            'student_number' => $row['student_id'],
            'full_name' => trim((string) $row['full_name']),
            'course_id' => 'Unknown',
            'year_level' => '1',
            'status' => 'Enrolled',
        ];
    }

    private function fetchFromRegistrar($studentNumber) {
        if ($this->apiUrl === null) {
            return $this->fetchFromCore($studentNumber);
        }

        $separator = strpos($this->apiUrl, '?') === false ? '?' : '&';
        $url = $this->apiUrl . $separator . 'student_number=' . rawurlencode($studentNumber);

        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 5,
                'ignore_errors' => true,
                'header' => "Accept: application/json\r\n",
            ],
        ]);

        $response = @file_get_contents($url, false, $context);
        if ($response === false || $response === '') {
            return null;
        }

        $payload = json_decode($response, true);
        if (!is_array($payload) || empty($payload['success'])) {
            return null;
        }

        $data = $payload['data'] ?? $payload['student'] ?? null;
        if (!is_array($data)) {
            return null;
        }

        $fullName = trim((string) ($data['full_name'] ?? ''));
        if ($fullName === '') {
            $fullName = trim(
                (string) ($data['first_name'] ?? '') . ' ' .
                (string) ($data['last_name'] ?? '')
            );
        }

        $studentId = $data['student_id'] ?? $data['id'] ?? null;
        $studentNumber = $data['student_number'] ?? $studentNumber;
        if ($studentId === null || $studentNumber === '') {
            return null;
        }

        return [
            'student_id' => $studentId,
            'user_id' => $data['user_id'] ?? $studentId,
            'student_number' => $studentNumber,
            'full_name' => $fullName,
            'course_id' => $data['course_id'] ?? $data['course'] ?? null,
            'year_level' => $data['year_level'] ?? null,
            'status' => $data['status'] ?? 'Enrolled',
        ];
    }

    private function syncLocalReference($student) {
        try {
            // Support both old API format (first_name/last_name) and new format (full_name)
            $fullName = isset($student['full_name']) 
                ? $student['full_name'] 
                : trim(($student['first_name'] ?? '') . ' ' . ($student['last_name'] ?? ''));

            if (empty(trim($fullName))) {
                $fullName = 'Unknown Student';
            }

            $stmt = $this->pdo->prepare("
                INSERT INTO students (student_id, user_id, student_number, full_name, course, year_level, status)
                VALUES (:id, :uid, :sn, :name, :course, :yr, :status)
                ON DUPLICATE KEY UPDATE 
                    full_name = VALUES(full_name),
                    course = VALUES(course),
                    year_level = VALUES(year_level),
                    status = VALUES(status),
                    last_sync_at = CURRENT_TIMESTAMP
            ");
            $stmt->execute([
                ':id' => $student['student_id'],
                ':uid' => $student['user_id'] ?? $student['student_id'],
                ':sn' => $student['student_number'],
                ':name' => $fullName,
                ':course' => $student['course_id'] ?? 'Unknown',
                ':yr' => $student['year_level'] ?? '1',
                ':status' => $student['status'] ?? 'Enrolled'
            ]);
        } catch (Exception $e) {
            error_log('Payment student synchronization failed: ' . get_class($e));
        }
    }
}
