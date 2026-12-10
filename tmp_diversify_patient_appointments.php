<?php
declare(strict_types=1);

if (!hash_equals('gl-diversify-appts-20261210', (string) ($_GET['token'] ?? ''))) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/config/database.php';
header('Content-Type: application/json; charset=utf-8');

$plan = [
    74 => ['patient_id' => 66, 'booking_type' => 'consultation', 'service_id' => null, 'service_name' => 'Doctor consultation', 'price' => 0.00, 'notes' => 'Doctor consultation | Consultation fee confirmed at clinic'],
    75 => ['patient_id' => 67, 'booking_type' => 'package', 'service_id' => 2, 'service_name' => 'ROUTINE', 'price' => 400.00, 'notes' => 'Services: ROUTINE | Laboratory package fee confirmed at clinic'],
    76 => ['patient_id' => 68, 'booking_type' => 'individual', 'service_id' => 18, 'service_name' => 'Complete Blood Count', 'price' => 120.00, 'notes' => 'Services: Complete Blood Count | Laboratory tests fee confirmed at clinic'],
    77 => ['patient_id' => 69, 'booking_type' => 'ultrasound', 'service_id' => null, 'service_name' => 'Ultra sound', 'price' => 0.00, 'notes' => 'Ultra sound | Ultra sound fee confirmed at clinic'],
    78 => ['patient_id' => 70, 'booking_type' => 'individual', 'service_id' => 21, 'service_name' => 'Urinalysis', 'price' => 50.00, 'notes' => 'Services: Urinalysis | Laboratory tests fee confirmed at clinic'],
];

function diverse_rows(mysqli $conn, array $plan, bool $lock = false): array {
    $ids = implode(',', array_map('intval', array_keys($plan)));
    $result = $conn->query("SELECT a.id AS appointment_id, a.patient_id, a.doctor_id, a.appointment_date,
                                   a.appointment_time, a.status, a.booking_type, a.notes,
                                   a.total_display_price, a.price_channel, a.created_at,
                                   q.id AS queue_id, q.service AS queue_service, q.service_total AS queue_total,
                                   q.status AS queue_status, q.completed_at,
                                   COALESCE(GROUP_CONCAT(CONCAT(aps.service_id, ':', ls.name, ':', aps.unit_price) ORDER BY aps.id SEPARATOR ' | '), '') AS service_lines
                            FROM appointments a
                            LEFT JOIN clinic_queue q ON q.appointment_id = a.id
                            LEFT JOIN appointment_services aps ON aps.appointment_id = a.id
                            LEFT JOIN lab_services ls ON ls.id = aps.service_id
                            WHERE a.id IN ({$ids})
                            GROUP BY a.id, q.id");
    return $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
}

try {
    $conn = getDBConnection();
    $mode = strtolower(trim((string) ($_GET['mode'] ?? 'dry-run')));
    $current = diverse_rows($conn, $plan);
    $services = [];
    $serviceStmt = $conn->prepare('SELECT id, name, is_package, opd_price, is_active FROM lab_services WHERE id IN (2, 18, 21) ORDER BY id');
    $serviceStmt->execute();
    foreach ($serviceStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) $services[(int) $row['id']] = $row;
    $serviceStmt->close();

    if ($mode === 'dry-run') {
        $checks = [];
        foreach ($plan as $appointmentId => $item) {
            $service = $item['service_id'] === null ? null : ($services[(int) $item['service_id']] ?? null);
            $checks[] = [
                'appointment_id' => $appointmentId,
                'patient_id' => $item['patient_id'],
                'target_type' => $item['booking_type'],
                'target_service' => $item['service_name'],
                'service_exists' => $item['service_id'] === null || $service !== null,
                'service_is_active' => $item['service_id'] === null || ((int) ($service['is_active'] ?? 0) === 1),
                'package_flag_matches' => $item['service_id'] === null || ($item['booking_type'] === 'package' ? (int) $service['is_package'] === 1 : (int) $service['is_package'] === 0),
            ];
        }
        echo json_encode(['ok' => count($current) === count($plan) && count($services) === 3, 'mode' => 'dry-run', 'current' => $current, 'plan' => $checks, 'services' => $services, 'note' => 'Read-only inspection. No data was changed.'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($mode !== 'execute') throw new RuntimeException('Unsupported mode.');
    if (count($current) !== count($plan) || count($services) !== 3) throw new RuntimeException('Required appointments or services are missing.');
    foreach ($plan as $appointmentId => $item) {
        $service = $item['service_id'] === null ? null : $services[(int) $item['service_id']];
        if ($item['service_id'] !== null && ((int) $service['is_active'] !== 1 || ($item['booking_type'] === 'package' ? (int) $service['is_package'] !== 1 : (int) $service['is_package'] !== 0))) {
            throw new RuntimeException('A selected laboratory service failed validation.');
        }
    }

    $conn->begin_transaction();
    $locked = diverse_rows($conn, $plan, true);
    if (count($locked) !== count($plan)) throw new RuntimeException('The target appointment set changed before update.');
    $before = $locked;
    $consultationUpdate = $conn->prepare("UPDATE appointments
        SET doctor_id = ?, notes = ?, booking_type = 'consultation', total_display_price = 0, price_channel = 'opd'
        WHERE id = ? AND patient_id = ? AND status = 'completed'");
    $serviceUpdate = $conn->prepare("UPDATE appointments
        SET doctor_id = NULL, notes = ?, booking_type = ?, total_display_price = ?, price_channel = 'opd'
        WHERE id = ? AND patient_id = ? AND status = 'completed'");
    $deleteLines = $conn->prepare('DELETE FROM appointment_services WHERE appointment_id = ?');
    $insertLine = $conn->prepare('INSERT INTO appointment_services (appointment_id, service_id, unit_price) VALUES (?, ?, ?)');
    $queueUpdate = $conn->prepare("UPDATE clinic_queue SET service = ?, service_total = ? WHERE id = ? AND appointment_id = ? AND status = 'completed'");
    if (!$consultationUpdate || !$serviceUpdate || !$deleteLines || !$insertLine || !$queueUpdate) throw new RuntimeException('Could not prepare the appointment update statements.');

    foreach ($plan as $appointmentId => $item) {
        $deleteLines->bind_param('i', $appointmentId);
        if (!$deleteLines->execute()) throw new RuntimeException('Could not reset service lines for appointment #' . $appointmentId . '.');
        if ($item['booking_type'] === 'consultation') {
            $doctorId = 27;
            $notes = $item['notes'];
            $consultationUpdate->bind_param('isii', $doctorId, $notes, $appointmentId, $item['patient_id']);
            if (!$consultationUpdate->execute() || $consultationUpdate->affected_rows !== 1) throw new RuntimeException('Could not update consultation appointment #' . $appointmentId . '.');
        } else {
            $notes = $item['notes'];
            $bookingType = $item['booking_type'];
            $price = $item['service_id'] === null ? 0.00 : (float) $services[(int) $item['service_id']]['opd_price'];
            $serviceUpdate->bind_param('ssdii', $notes, $bookingType, $price, $appointmentId, $item['patient_id']);
            if (!$serviceUpdate->execute() || $serviceUpdate->affected_rows !== 1) throw new RuntimeException('Could not update appointment #' . $appointmentId . '.');
            if ($item['service_id'] !== null) {
                $serviceId = (int) $item['service_id'];
                $insertLine->bind_param('iid', $appointmentId, $serviceId, $price);
                if (!$insertLine->execute()) throw new RuntimeException('Could not add the service line for appointment #' . $appointmentId . '.');
            }
        }
        $queueId = 0;
        foreach ($before as $row) if ((int) $row['appointment_id'] === $appointmentId) $queueId = (int) ($row['queue_id'] ?? 0);
        if ($queueId > 0) {
            $queueService = $item['service_name'];
            $queueTotal = (float) $item['price'];
            $queueUpdate->bind_param('sdii', $queueService, $queueTotal, $queueId, $appointmentId);
            if (!$queueUpdate->execute()) throw new RuntimeException('Could not update queue history for appointment #' . $appointmentId . '.');
        }
    }
    $consultationUpdate->close();
    $serviceUpdate->close();
    $deleteLines->close();
    $insertLine->close();
    $queueUpdate->close();
    $conn->commit();
    $after = diverse_rows($conn, $plan);
    echo json_encode(['ok' => true, 'mode' => 'execute', 'before' => $before, 'after' => $after, 'note' => 'Only appointments 74-78 and their related service/queue rows were updated.'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    if (isset($conn) && $conn instanceof mysqli) @$conn->rollback();
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
}
