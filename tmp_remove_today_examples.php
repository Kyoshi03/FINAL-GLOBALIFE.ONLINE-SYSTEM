<?php
declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'globallife.online';
require __DIR__ . '/config/database.php';

header('Content-Type: application/json; charset=utf-8');

$token = 'remove-today-demo-20261210-encina-7c2a';
if (!hash_equals($token, (string) ($_GET['token'] ?? ''))) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Not found']);
    exit;
}

$mode = (string) ($_GET['mode'] ?? 'dry-run');
$marker = 'TEST_TODAY_VUNELYN_20261209';
$demoUsernames = [
    'today_demo_patient_vulenyn_1',
    'today_demo_patient_vulenyn_2',
    'today_demo_patient_vulenyn_3',
];

$conn = getDBConnection();
$conn->set_charset('utf8mb4');

$appointments = [];
$appointmentStmt = $conn->prepare(
    "SELECT a.id, a.patient_id, a.doctor_id, a.appointment_date, a.appointment_time,
            a.status, p.username, p.first_name, p.last_name
     FROM appointments a
     LEFT JOIN users p ON p.id = a.patient_id
     WHERE a.notes LIKE CONCAT('%', ?, '%')
     ORDER BY a.id ASC"
);
$appointmentStmt->bind_param('s', $marker);
$appointmentStmt->execute();
$appointments = $appointmentStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$appointmentStmt->close();

$userStmt = $conn->prepare(
    'SELECT id, username, first_name, last_name FROM users WHERE username IN (?, ?, ?) ORDER BY id ASC'
);
$userStmt->bind_param('sss', $demoUsernames[0], $demoUsernames[1], $demoUsernames[2]);
$userStmt->execute();
$demoUsers = $userStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$userStmt->close();

$result = [
    'ok' => true,
    'mode' => $mode === 'execute' ? 'execute' : 'dry-run',
    'marker' => $marker,
    'appointments_found' => $appointments,
    'demo_users_found' => $demoUsers,
];

if ($mode !== 'execute') {
    echo json_encode($result, JSON_PRETTY_PRINT);
    exit;
}

$conn->begin_transaction();
try {
    $deleteAppointments = $conn->prepare('DELETE FROM appointments WHERE notes LIKE CONCAT("%", ?, "%")');
    $deleteAppointments->bind_param('s', $marker);
    if (!$deleteAppointments->execute()) {
        throw new RuntimeException($deleteAppointments->error);
    }
    $deletedAppointments = $deleteAppointments->affected_rows;
    $deleteAppointments->close();

    $deleteUsers = $conn->prepare('DELETE FROM users WHERE username IN (?, ?, ?)');
    $deleteUsers->bind_param('sss', $demoUsernames[0], $demoUsernames[1], $demoUsernames[2]);
    if (!$deleteUsers->execute()) {
        throw new RuntimeException($deleteUsers->error);
    }
    $deletedUsers = $deleteUsers->affected_rows;
    $deleteUsers->close();

    $conn->commit();
    $result['deleted_appointments'] = $deletedAppointments;
    $result['deleted_demo_users'] = $deletedUsers;
} catch (Throwable $e) {
    $conn->rollback();
    http_response_code(500);
    $result['ok'] = false;
    $result['error'] = $e->getMessage();
}

echo json_encode($result, JSON_PRETTY_PRINT);
