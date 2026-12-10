<?php
declare(strict_types=1);

if (!hash_equals('gl-diverse-appts-20261210', (string) ($_GET['token'] ?? ''))) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/config/database.php';
header('Content-Type: application/json; charset=utf-8');

try {
    $conn = getDBConnection();
    $appointments = $conn->query("SELECT a.id AS appointment_id, a.patient_id, a.doctor_id, a.appointment_date,
                                         a.appointment_time, a.status, a.booking_type, a.notes,
                                         a.total_display_price, a.price_channel,
                                         q.id AS queue_id, q.service AS queue_service,
                                         q.service_total AS queue_total, q.status AS queue_status,
                                         q.completed_at,
                                         COALESCE(GROUP_CONCAT(DISTINCT CONCAT(ls.id, ':', ls.name, ':', ls.is_package, ':', ls.opd_price) ORDER BY ls.id SEPARATOR ' | '), '') AS service_lines
                                  FROM appointments a
                                  LEFT JOIN clinic_queue q ON q.appointment_id = a.id
                                  LEFT JOIN appointment_services aps ON aps.appointment_id = a.id
                                  LEFT JOIN lab_services ls ON ls.id = aps.service_id
                                  WHERE a.id IN (74, 75, 76, 77, 78)
                                  GROUP BY a.id, q.id
                                  ORDER BY a.id");
    $services = $conn->query("SELECT id, name, category, is_package, opd_price, is_active
                              FROM lab_services
                              WHERE is_active = 1
                              ORDER BY is_package DESC, id ASC
                              LIMIT 40");
    echo json_encode([
        'ok' => $appointments !== false && $services !== false,
        'appointments' => $appointments ? $appointments->fetch_all(MYSQLI_ASSOC) : [],
        'lab_services' => $services ? $services->fetch_all(MYSQLI_ASSOC) : [],
        'note' => 'Read-only inspection. No data was changed.',
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
}
