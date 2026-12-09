<?php
declare(strict_types=1);

// Temporary, token-protected maintenance endpoint. Remove after the one-time test-data update.
if (!hash_equals('gl-demo-history-20261210', (string) ($_GET['token'] ?? ''))) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/doctor_schedule.php';
require_once __DIR__ . '/includes/appointment_booking.php';

header('Content-Type: application/json; charset=utf-8');

$assignments = [
    ['registration_date' => '2026-11-11', 'appointment_date' => '2026-11-12'],
    ['registration_date' => '2026-11-17', 'appointment_date' => '2026-11-18'],
    ['registration_date' => '2026-11-23', 'appointment_date' => '2026-11-24'],
    ['registration_date' => '2026-11-27', 'appointment_date' => '2026-11-28'],
    ['registration_date' => '2026-12-07', 'appointment_date' => '2026-12-08'],
];

function test_history_name(array $row): string {
    return trim(implode(' ', array_filter([
        trim((string) ($row['first_name'] ?? '')),
        trim((string) ($row['middle_name'] ?? '')),
        trim((string) ($row['last_name'] ?? '')),
        trim((string) ($row['suffix'] ?? '')),
    ], static fn($value): bool => $value !== '')));
}

function test_history_email_part(string $value): string {
    $value = strtolower(trim($value));
    $value = preg_replace('/[^a-z0-9]+/', '.', $value) ?? '';
    return trim($value, '.') ?: 'patient';
}

function test_history_candidates(mysqli $conn): array {
    $nameSql = "TRIM(CONCAT_WS(' ', NULLIF(u.first_name, ''), NULLIF(u.middle_name, ''), NULLIF(u.last_name, ''), NULLIF(u.suffix, '')))";
    $sql = "SELECT u.id, u.username, u.first_name, u.middle_name, u.last_name, u.suffix,
                   u.email, u.phone, u.created_at,
                   COUNT(a.id) AS appointment_count
            FROM users u
            LEFT JOIN appointments a ON a.patient_id = u.id
            WHERE u.role = 'patient'
              AND DATE(u.created_at) = '2026-12-09'
            GROUP BY u.id, u.username, u.first_name, u.middle_name, u.last_name, u.suffix,
                     u.email, u.phone, u.created_at
            HAVING COUNT(a.id) = 0
            ORDER BY CASE
                WHEN LOWER(CONCAT_WS(' ', u.username, u.email, {$nameSql})) REGEXP 'test|demo|sample|example|qwerty'
                    THEN 0 ELSE 1 END,
                u.id ASC
            LIMIT 25";
    $result = $conn->query($sql);
    return $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
}

function test_history_schema(mysqli $conn, string $table): array {
    $allowed = ['users', 'appointments', 'clinic_queue'];
    if (!in_array($table, $allowed, true)) return [];
    $result = $conn->query("SHOW COLUMNS FROM `{$table}`");
    return $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
}

function test_history_pick_slot(mysqli $conn, string $date): ?array {
    $day = (int) date('N', strtotime($date));
    $result = $conn->query(
        "SELECT u.id AS doctor_id,
                TRIM(CONCAT_WS(' ', NULLIF(u.first_name, ''), NULLIF(u.middle_name, ''), NULLIF(u.last_name, ''), NULLIF(u.suffix, ''))) AS doctor_name,
                u.specialty, da.time_start, da.time_end
         FROM users u
         INNER JOIN doctor_availability da ON da.user_id = u.id AND da.day_of_week = {$day}
         WHERE u.role = 'doctor' AND COALESCE(u.is_active, 1) = 1
         ORDER BY u.id ASC, da.time_start ASC
         LIMIT 1"
    );
    $row = $result ? $result->fetch_assoc() : null;
    if (!$row) return null;

    $start = substr((string) $row['time_start'], 0, 5);
    $end = substr((string) $row['time_end'], 0, 5);
    $time = '10:00';
    if ($time < $start) $time = $start;
    if ($time > $end) $time = $start;
    return [
        'doctor_id' => (int) $row['doctor_id'],
        'doctor_name' => (string) $row['doctor_name'],
        'specialty' => (string) ($row['specialty'] ?? ''),
        'appointment_time' => $time . ':00',
        'availability' => $start . '-' . $end,
    ];
}

function test_history_sample_email(mysqli $conn, array $patient, array $used): string {
    $base = test_history_email_part((string) ($patient['first_name'] ?? '')) . '.'
        . test_history_email_part((string) ($patient['last_name'] ?? '')) . '.test2026';
    $candidate = $base . '@gmail.com';
    $suffix = 2;
    while (in_array(strtolower($candidate), $used, true)) {
        $candidate = $base . $suffix . '@gmail.com';
        $suffix++;
    }
    $stmt = $conn->prepare('SELECT id FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1');
    while ($stmt) {
        $stmt->bind_param('s', $candidate);
        $stmt->execute();
        $existing = $stmt->get_result()->fetch_assoc();
        if (!$existing || (int) $existing['id'] === (int) $patient['id']) break;
        $candidate = $base . $suffix . '@gmail.com';
        $suffix++;
    }
    if ($stmt) $stmt->close();
    return $candidate;
}

function test_history_select_patient(mysqli $conn, int $id): ?array {
    $stmt = $conn->prepare("SELECT u.*,
                                   (SELECT COUNT(*) FROM appointments a WHERE a.patient_id = u.id) AS appointment_count
                            FROM users u
                            WHERE u.id = ? AND u.role = 'patient'");
    if (!$stmt) return null;
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

function test_history_appointments(mysqli $conn, int $patientId): array {
    $stmt = $conn->prepare('SELECT * FROM appointments WHERE patient_id = ? ORDER BY id');
    if (!$stmt) return [];
    $stmt->bind_param('i', $patientId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

try {
    $conn = getDBConnection();
    init_doctor_schema_and_accounts($conn);
    appointment_init_queue_schema($conn);
    $mode = strtolower(trim((string) ($_GET['mode'] ?? 'dry-run')));
    $candidates = test_history_candidates($conn);

    if ($mode === 'dry-run') {
        $plan = [];
        foreach (array_slice($candidates, 0, 5) as $index => $patient) {
            $slot = test_history_pick_slot($conn, $assignments[$index]['appointment_date']);
            $plan[] = [
                'patient_id' => (int) $patient['id'],
                'name' => test_history_name($patient),
                'username' => (string) $patient['username'],
                'current_email' => (string) ($patient['email'] ?? ''),
                'current_registration' => (string) $patient['created_at'],
                'appointment_count' => (int) $patient['appointment_count'],
                'registration_date' => $assignments[$index]['registration_date'],
                'appointment_date' => $assignments[$index]['appointment_date'],
                'slot' => $slot,
            ];
        }
        echo json_encode([
            'ok' => count($candidates) >= 5 && count($plan) === 5,
            'mode' => 'dry-run',
            'eligible_count' => count($candidates),
            'selected' => $plan,
            'schema' => [
                'users' => test_history_schema($conn, 'users'),
                'appointments' => test_history_schema($conn, 'appointments'),
                'clinic_queue' => test_history_schema($conn, 'clinic_queue'),
            ],
            'note' => 'Read-only inspection. No email/SMS was sent and no data was changed.',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($mode === 'verify') {
        $result = $conn->query("SELECT u.id AS patient_id,
                                       TRIM(CONCAT_WS(' ', NULLIF(u.first_name, ''), NULLIF(u.middle_name, ''), NULLIF(u.last_name, ''), NULLIF(u.suffix, ''))) AS patient_name,
                                       u.username, u.email, u.created_at AS registration_timestamp,
                                       a.id AS appointment_id, a.appointment_date, a.appointment_time,
                                       a.status, a.booking_type, a.created_at AS appointment_created_at,
                                       TRIM(CONCAT_WS(' ', NULLIF(d.first_name, ''), NULLIF(d.middle_name, ''), NULLIF(d.last_name, ''), NULLIF(d.suffix, ''))) AS doctor_name,
                                       q.queue_number, q.status AS queue_status, q.completed_at,
                                       (SELECT COUNT(*) FROM appointments ax WHERE ax.patient_id = u.id) AS appointment_count
                                FROM users u
                                LEFT JOIN appointments a ON a.patient_id = u.id
                                LEFT JOIN users d ON d.id = a.doctor_id
                                LEFT JOIN clinic_queue q ON q.appointment_id = a.id
                                WHERE u.id IN (66, 67, 68, 69, 70)
                                ORDER BY u.id, a.id");
        echo json_encode([
            'ok' => $result !== false,
            'mode' => 'verify',
            'records' => $result ? $result->fetch_all(MYSQLI_ASSOC) : [],
            'note' => 'Read-only verification. No data was changed.',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($mode !== 'execute') {
        throw new RuntimeException('Unsupported mode.');
    }
    if (count($candidates) < 5) {
        throw new RuntimeException('Fewer than five eligible patients were found; nothing was changed.');
    }

    $conn->begin_transaction();
    $transactionStarted = true;
    $selected = [];
    foreach (array_slice($candidates, 0, 5) as $patient) {
        $locked = test_history_select_patient($conn, (int) $patient['id']);
        if (!$locked || substr((string) $locked['created_at'], 0, 10) !== '2026-12-09' || (int) $locked['appointment_count'] !== 0) {
            throw new RuntimeException('An eligible patient changed before the transaction started.');
        }
        $selected[] = $locked;
    }

    $before = [];
    foreach ($selected as $patient) {
        $before[] = [
            'patient' => $patient,
            'appointments' => test_history_appointments($conn, (int) $patient['id']),
        ];
    }

    $usedEmails = [];
    $results = [];
    $updateUser = $conn->prepare("UPDATE users
        SET email = ?, email_verified_at = NULL, created_at = ?
        WHERE id = ? AND role = 'patient'");
    $insertAppointment = $conn->prepare("INSERT INTO appointments
        (patient_id, doctor_id, appointment_date, appointment_time, notes, status, booking_type, total_display_price, price_channel, created_at)
        VALUES (?, ?, ?, ?, ?, 'completed', 'consultation', 0, 'opd', ?)");
    $insertQueue = $conn->prepare("INSERT INTO clinic_queue
        (queue_date, queue_type, queue_number, patient_id, appointment_id, service, priority_type, status, time_added, time_called, completed_at)
        VALUES (?, 'online', ?, ?, ?, 'General Consultation', '', 'completed', ?, ?, ?)");
    if (!$updateUser || !$insertAppointment || !$insertQueue) {
        throw new RuntimeException('Could not prepare the transaction statements.');
    }

    foreach ($selected as $index => $patient) {
        $assignment = $assignments[$index];
        $slot = test_history_pick_slot($conn, $assignment['appointment_date']);
        if (!$slot) {
            throw new RuntimeException('No active doctor availability exists for ' . $assignment['appointment_date'] . '.');
        }
        $sampleEmail = test_history_sample_email($conn, $patient, $usedEmails);
        $usedEmails[] = strtolower($sampleEmail);
        $registrationDateTime = $assignment['registration_date'] . ' 09:00:00';
        $appointmentDateTime = $assignment['appointment_date'] . ' ' . $slot['appointment_time'];
        $completionDateTime = $assignment['appointment_date'] . ' 11:00:00';
        $notes = 'Services: Doctor consultation | Channel: OPD | Test data only';

        $updateUser->bind_param('ssi', $sampleEmail, $registrationDateTime, $patient['id']);
        if (!$updateUser->execute() || $updateUser->affected_rows !== 1) {
            throw new RuntimeException('Could not update patient #' . (int) $patient['id'] . '.');
        }
        $doctorId = (int) $slot['doctor_id'];
        $appointmentDate = $assignment['appointment_date'];
        $appointmentTime = $slot['appointment_time'];
        $createdAt = $registrationDateTime;
        $insertAppointment->bind_param('iissss', $patient['id'], $doctorId, $appointmentDate, $appointmentTime, $notes, $createdAt);
        if (!$insertAppointment->execute()) {
            throw new RuntimeException('Could not create the completed appointment for patient #' . (int) $patient['id'] . '.');
        }
        $appointmentId = (int) $conn->insert_id;
        $queueNumber = appointment_next_online_queue_number($conn, $appointmentDate);
        $queueDate = $appointmentDate;
        $timeAdded = $createdAt;
        $timeCalled = $appointmentDateTime;
        $completedAt = $completionDateTime;
        $insertQueue->bind_param('ssiisss', $queueDate, $queueNumber, $patient['id'], $appointmentId, $timeAdded, $timeCalled, $completedAt);
        if (!$insertQueue->execute()) {
            throw new RuntimeException('Could not create the completion history for appointment #' . $appointmentId . '.');
        }
        $results[] = [
            'patient_id' => (int) $patient['id'],
            'name' => test_history_name($patient),
            'username' => (string) $patient['username'],
            'email' => $sampleEmail,
            'registration_date' => $assignment['registration_date'],
            'appointment_id' => $appointmentId,
            'appointment_date' => $appointmentDate,
            'appointment_time' => $appointmentTime,
            'service' => 'Doctor consultation',
            'doctor_id' => $doctorId,
            'doctor_name' => (string) $slot['doctor_name'],
            'status' => 'completed',
            'completed_at' => $completedAt,
        ];
    }
    $updateUser->close();
    $insertAppointment->close();
    $insertQueue->close();
    $conn->commit();
    $transactionStarted = false;
    echo json_encode([
        'ok' => true,
        'mode' => 'execute',
        'before' => $before,
        'updated' => $results,
        'note' => 'Transaction committed. No email or SMS was sent by this maintenance endpoint.',
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    if (!empty($transactionStarted) && isset($conn) && $conn instanceof mysqli) {
        @$conn->rollback();
    }
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
}
