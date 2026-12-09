<?php
declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'globallife.online';
require __DIR__ . '/config/database.php';

header('Content-Type: application/json; charset=utf-8');

$token = 'today-demo-20261209-encina-4f72';
if (!hash_equals($token, (string) ($_GET['token'] ?? ''))) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Not found']);
    exit;
}

$mode = (string) ($_GET['mode'] ?? 'dry-run');
$marker = 'TEST_TODAY_VUNELYN_20261209';

$conn = getDBConnection();
$conn->set_charset('utf8mb4');

$doctor = null;
$doctorStmt = $conn->prepare(
    "SELECT id, first_name, middle_name, last_name, suffix
     FROM users
     WHERE role = 'doctor' AND LOWER(TRIM(last_name)) = 'encina'
     ORDER BY id ASC LIMIT 1"
);
if ($doctorStmt) {
    $doctorStmt->execute();
    $doctor = $doctorStmt->get_result()->fetch_assoc() ?: null;
    $doctorStmt->close();
}

$today = date('Y-m-d');
$existing = null;
$existingStmt = $conn->prepare(
    "SELECT a.id, a.patient_id, a.doctor_id, a.appointment_date, a.appointment_time,
            a.status, a.booking_type, p.first_name, p.last_name, p.username
     FROM appointments a
     JOIN users p ON p.id = a.patient_id
     WHERE a.notes LIKE CONCAT('%', ?, '%')
     ORDER BY a.id DESC LIMIT 1"
);
if ($existingStmt) {
    $existingStmt->bind_param('s', $marker);
    $existingStmt->execute();
    $existing = $existingStmt->get_result()->fetch_assoc() ?: null;
    $existingStmt->close();
}

$result = [
    'ok' => true,
    'mode' => $mode === 'execute' ? 'execute' : 'dry-run',
    'today' => $today,
    'target_doctor' => $doctor,
    'existing_test_appointment' => $existing,
    'marker' => $marker,
];

if ($mode !== 'execute' || $existing || !$doctor) {
    echo json_encode($result, JSON_PRETTY_PRINT);
    exit;
}

$conn->begin_transaction();
try {
    $doctorId = (int) $doctor['id'];
    $status = 'confirmed';
    $bookingType = 'consultation';
    $total = 0.00;
    $priceChannel = 'opd';

    $samples = [
        ['Demo Patient 1', 'today_demo_patient_vulenyn_1', 'today.demo.vulenyn.1@example.test', '10:45:00'],
        ['Demo Patient 2', 'today_demo_patient_vulenyn_2', 'today.demo.vulenyn.2@example.test', '11:30:00'],
        ['Demo Patient 3', 'today_demo_patient_vulenyn_3', 'today.demo.vulenyn.3@example.test', '13:30:00'],
    ];
    $created = [];

    foreach ($samples as [$patientName, $patientUsername, $patientEmail, $appointmentTime]) {
        $patientId = 0;
        $patientStmt = $conn->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
        $patientStmt->bind_param('s', $patientUsername);
        $patientStmt->execute();
        $patientRow = $patientStmt->get_result()->fetch_assoc();
        $patientStmt->close();

        if ($patientRow) {
            $patientId = (int) $patientRow['id'];
        } else {
            $password = password_hash('TemporaryDemoOnly-20261209!', PASSWORD_DEFAULT);
            $nameParts = explode(' ', $patientName, 2);
            $firstName = $nameParts[0];
            $lastName = $nameParts[1] ?? 'Patient';
            $role = 'patient';
            $gender = 'Male';
            $dateOfBirth = '2000-01-01';
            $age = 26;
            $patientInsert = $conn->prepare(
                "INSERT INTO users
                    (username, password, first_name, last_name, role, email, gender, date_of_birth, age)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $patientInsert->bind_param(
                'ssssssssi',
                $patientUsername,
                $password,
                $firstName,
                $lastName,
                $role,
                $patientEmail,
                $gender,
                $dateOfBirth,
                $age
            );
            if (!$patientInsert->execute()) {
                throw new RuntimeException($patientInsert->error);
            }
            $patientId = (int) $patientInsert->insert_id;
            $patientInsert->close();
        }

        $notes = 'Services: General Check-up | ' . $marker;
        $appointmentInsert = $conn->prepare(
            "INSERT INTO appointments
                (patient_id, doctor_id, appointment_date, appointment_time, notes, status,
                 booking_type, total_display_price, price_channel)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $appointmentInsert->bind_param(
            'iisssssds',
            $patientId,
            $doctorId,
            $today,
            $appointmentTime,
            $notes,
            $status,
            $bookingType,
            $total,
            $priceChannel
        );
        if (!$appointmentInsert->execute()) {
            throw new RuntimeException($appointmentInsert->error);
        }
        $created[] = [
            'appointment_id' => (int) $appointmentInsert->insert_id,
            'patient_id' => $patientId,
            'patient_name' => $patientName,
            'patient_username' => $patientUsername,
            'appointment_date' => $today,
            'appointment_time' => $appointmentTime,
            'status' => $status,
            'booking_type' => $bookingType,
        ];
        $appointmentInsert->close();
    }

    $conn->commit();
    $result['created'] = $created;
} catch (Throwable $e) {
    $conn->rollback();
    http_response_code(500);
    $result['ok'] = false;
    $result['error'] = $e->getMessage();
}

echo json_encode($result, JSON_PRETTY_PRINT);
