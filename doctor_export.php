<?php
ob_start();
require_once 'includes/session.php';
checkRole('doctor');

require_once 'config/database.php';
require_once __DIR__ . '/includes/doctor_clinical.php';
require_once __DIR__ . '/includes/doctor_pdf_export.php';

$action = strtolower(trim((string) ($_GET['action'] ?? 'print')));
$embedded = (string) ($_GET['embedded'] ?? '') === '1';
$recordId = (int) ($_GET['id'] ?? 0);
$doctorId = (int) (getCurrentUser()['id'] ?? 0);

if ((string) ($_GET['type'] ?? '') !== 'medical' || $recordId <= 0) {
    http_response_code(400);
    echo 'Invalid export request.';
    exit;
}

if (!in_array($action, ['print', 'download'], true)) {
    $action = 'print';
}

$conn = getDBConnection();
$data = doctor_clinical_fetch_medical($conn, $recordId, $doctorId);
$conn->close();

if (!$data) {
    http_response_code(404);
    echo 'Record not found.';
    exit;
}

$dateStamp = date('Y-m-d', strtotime((string) $data['created_at']));
$filename = doctor_clinical_export_filename('MedicalRecord', (string) $data['patient_name'], $dateStamp);
$html = doctor_clinical_render_export_html($data);

if ($action === 'download') {
    if (ob_get_length() !== false) {
        ob_end_clean();
    }
    clinic_doctor_pdf_output($data);
}

header('Content-Type: text/html; charset=UTF-8');
echo $html;
if (!$embedded) {
    echo '<script>window.addEventListener("load",function(){setTimeout(function(){window.print();},300);});</script>';
}

