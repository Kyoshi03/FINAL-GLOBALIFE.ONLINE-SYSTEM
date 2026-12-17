<?php

require_once __DIR__ . '/../config/database.php';

$conn = getDBConnection();
$suffix = (string) random_int(100000, 999999);
$username = 'complete_smoke_' . $suffix;
$appointmentId = 0;

try {
    $conn->begin_transaction();

    $user = $conn->prepare("INSERT INTO users (username, password, role, first_name, last_name) VALUES (?, 'test-only', 'patient', 'Complete', 'Smoke')");
    $user->bind_param('s', $username);
    if (!$user->execute()) {
        throw new RuntimeException('Could not create smoke-test patient.');
    }
    $patientId = (int) $conn->insert_id;
    $user->close();

    $appointment = $conn->prepare("INSERT INTO appointments (patient_id, appointment_date, appointment_time, status, booking_type) VALUES (?, '2030-01-02', '10:00:00', 'confirmed', 'individual')");
    $appointment->bind_param('i', $patientId);
    if (!$appointment->execute()) {
        throw new RuntimeException('Could not create smoke-test appointment.');
    }
    $appointmentId = (int) $conn->insert_id;
    $appointment->close();

    $queue = $conn->prepare("INSERT INTO clinic_queue (queue_date, queue_type, queue_number, patient_id, appointment_id, service, status) VALUES ('2030-01-02', 'online', 'O-999', ?, ?, 'Smoke test', 'waiting')");
    $queue->bind_param('ii', $patientId, $appointmentId);
    if (!$queue->execute()) {
        throw new RuntimeException('Could not create smoke-test queue.');
    }
    $queue->close();

    $completeAppointment = $conn->prepare("UPDATE appointments SET status = 'completed' WHERE id = ? AND status = 'confirmed'");
    $completeAppointment->bind_param('i', $appointmentId);
    if (!$completeAppointment->execute() || $completeAppointment->affected_rows !== 1) {
        throw new RuntimeException('Complete did not update the appointment.');
    }
    $completeAppointment->close();

    $completeQueue = $conn->prepare("UPDATE clinic_queue SET status = 'completed', completed_at = COALESCE(completed_at, NOW()) WHERE appointment_id = ? AND status IN ('waiting', 'serving')");
    $completeQueue->bind_param('i', $appointmentId);
    if (!$completeQueue->execute() || $completeQueue->affected_rows !== 1) {
        throw new RuntimeException('Complete did not update the linked queue.');
    }
    $completeQueue->close();

    $check = $conn->prepare("SELECT a.status AS appointment_status, q.status AS queue_status, q.completed_at FROM appointments a INNER JOIN clinic_queue q ON q.appointment_id = a.id WHERE a.id = ?");
    $check->bind_param('i', $appointmentId);
    $check->execute();
    $row = $check->get_result()->fetch_assoc() ?: [];
    $check->close();
    if ($row['appointment_status'] !== 'completed' || $row['queue_status'] !== 'completed' || empty($row['completed_at'])) {
        throw new RuntimeException('Complete did not leave consistent appointment and queue states.');
    }

    $conn->rollback();
    echo "appointment_complete_queue_smoke: PASS\n";
} catch (Throwable $e) {
    try { $conn->rollback(); } catch (Throwable $ignored) {}
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
} finally {
    $conn->close();
}
