<?php
require_once __DIR__ . '/includes/session.php';
checkRole('admin');
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/patient_profile_photo.php';
require_once __DIR__ . '/includes/clinic_info.php';
require_once __DIR__ . '/includes/doctor_pdf_export.php';

$currentUser = getCurrentUser();
$pageTitle = 'Doctors Report | Globalife Medical Laboratory & Polyclinic';
$conn = getDBConnection();
$clinicInfo = clinic_info_get($conn);
$patientNameSql = dbUsersNameExpression('p');
$doctorNameSql = dbUsersNameExpression('d');
$today = new DateTimeImmutable('today', new DateTimeZone('Asia/Manila'));

function doctors_report_valid_date(string $value): bool {
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date instanceof DateTimeImmutable && $date->format('Y-m-d') === $value;
}

function doctors_report_date_bounds(string $range, string $requestedFrom, string $requestedTo, DateTimeImmutable $today): array {
    $range = strtolower(trim($range));
    $from = '';
    $to = '';
    if ($range === 'today') {
        $from = $to = $today->format('Y-m-d');
    } elseif ($range === 'yesterday') {
        $date = $today->modify('-1 day')->format('Y-m-d');
        $from = $to = $date;
    } elseif ($range === 'this_week') {
        $from = $today->modify('monday this week')->format('Y-m-d');
        $to = $today->modify('sunday this week')->format('Y-m-d');
    } elseif ($range === 'this_month') {
        $from = $today->modify('first day of this month')->format('Y-m-d');
        $to = $today->modify('last day of this month')->format('Y-m-d');
    } elseif ($range === 'this_quarter') {
        $month = (int) $today->format('n');
        $quarterStartMonth = 1 + (int) (floor(($month - 1) / 3) * 3);
        $from = $today->setDate((int) $today->format('Y'), $quarterStartMonth, 1)->format('Y-m-d');
        $to = $today->setDate((int) $today->format('Y'), $quarterStartMonth + 2, 1)->modify('last day of this month')->format('Y-m-d');
    } elseif ($range === 'this_year') {
        $from = $today->setDate((int) $today->format('Y'), 1, 1)->format('Y-m-d');
        $to = $today->setDate((int) $today->format('Y'), 12, 31)->format('Y-m-d');
    } elseif ($range === 'custom') {
        $from = doctors_report_valid_date($requestedFrom) ? $requestedFrom : '';
        $to = doctors_report_valid_date($requestedTo) ? $requestedTo : '';
        if ($from !== '' && $to !== '' && $from > $to) {
            [$from, $to] = [$to, $from];
        }
    }
    return [$from, $to];
}

function doctors_report_status_label(string $status): string {
    return ucfirst(strtolower(trim($status)));
}

function doctors_report_priority(array $patient): string {
    $priority = [];
    $dob = trim((string) ($patient['date_of_birth'] ?? ''));
    if ($dob !== '' && $dob !== '0000-00-00') {
        try {
            $birthDate = new DateTimeImmutable($dob);
            $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Manila'));
            if ($birthDate <= $today && $birthDate->diff($today)->y >= 60) {
                $priority[] = 'Senior';
            }
        } catch (Throwable $exception) {
            // Use the stored age below when the date of birth is invalid.
        }
    } elseif ((int) ($patient['age'] ?? 0) >= 60) {
        $priority[] = 'Senior';
    }
    if (strcasecmp(trim((string) ($patient['pregnancy_status'] ?? '')), 'Pregnant') === 0) {
        $priority[] = 'Pregnant';
    }
    if (trim((string) ($patient['pwd_type'] ?? '')) !== '') {
        $priority[] = 'PWD';
    }
    return $priority ? implode(' / ', $priority) : '—';
}

function doctors_report_display_date(string $date): string {
    $timestamp = strtotime($date);
    return $timestamp ? date('F j, Y', $timestamp) : '—';
}

function doctors_report_display_time(string $time): string {
    $timestamp = strtotime($time);
    return $timestamp ? date('g:i A', $timestamp) : '—';
}

function doctors_report_summary_period(string $range, string $from, string $to): string {
    if ($range === 'all' || ($from === '' && $to === '')) {
        return 'All dates';
    }
    if ($from !== '' && $to !== '') {
        return $from === $to ? doctors_report_display_date($from) : doctors_report_display_date($from) . ' - ' . doctors_report_display_date($to);
    }
    return $from !== '' ? 'From ' . doctors_report_display_date($from) : 'Until ' . doctors_report_display_date($to);
}

function doctors_report_pdf_build(array $streams, ?array $image = null): string {
    $objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '',
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>',
    ];
    $imageObjectNumber = null;
    if ($image) {
        $imageObjectNumber = count($objects) + 1;
        $objects[] = '<< /Type /XObject /Subtype /Image /Width ' . (int) $image['width']
            . ' /Height ' . (int) $image['height']
            . ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter ' . ($image['filter'] ?? '/FlateDecode')
            . ' /Length ' . strlen($image['data']) . " >>\nstream\n" . $image['data'] . "\nendstream";
    }
    $pageRefs = [];
    foreach ($streams as $stream) {
        $pageObjectNumber = count($objects) + 1;
        $contentObjectNumber = $pageObjectNumber + 1;
        $pageRefs[] = $pageObjectNumber . ' 0 R';
        $resources = '/Font << /F1 3 0 R /F2 4 0 R >>';
        if ($imageObjectNumber !== null) {
            $resources .= ' /XObject << /Im1 ' . $imageObjectNumber . ' 0 R >>';
        }
        $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << ' . $resources . ' >> /Contents ' . $contentObjectNumber . ' 0 R >>';
        $objects[] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream";
    }
    if (!$pageRefs) {
        $streams = [''];
        return doctors_report_pdf_build($streams, $image);
    }
    $objects[1] = '<< /Type /Pages /Kids [' . implode(' ', $pageRefs) . '] /Count ' . count($pageRefs) . ' >>';
    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objects as $index => $object) {
        $offsets[] = strlen($pdf);
        $pdf .= ($index + 1) . " 0 obj\n" . $object . "\nendobj\n";
    }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
    for ($index = 1; $index <= count($objects); $index++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$index]);
    }
    $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF";
    return $pdf;
}

function doctors_report_pdf_output(array $rows, array $summary, array $clinicInfo): void {
    $streams = [];
    $logo = clinic_pdf_image(clinic_info_logo_file_path($clinicInfo));
    $chunks = array_chunk($rows, 22);
    if (!$chunks) {
        $chunks = [[]];
    }
    foreach ($chunks as $chunk) {
        $ops = [];
        $headerX = 42;
        if ($logo) {
            $ops[] = "q 34 0 0 34 42 775 cm /Im1 Do Q";
            $headerX = 86;
        }
        clinic_pdf_text($ops, $headerX, 800, 16, (string) ($clinicInfo['clinic_name'] ?? 'Globalife Medical Laboratory & Polyclinic'), true);
        clinic_pdf_text($ops, $headerX, 780, 12, 'Doctors Report', true);
        clinic_pdf_text($ops, 42, 764, 8.5, 'Doctor: ' . $summary['doctor']);
        clinic_pdf_text($ops, 250, 764, 8.5, 'Period: ' . $summary['period']);
        clinic_pdf_text($ops, 42, 749, 8.5, 'Status: ' . $summary['status']);
        clinic_pdf_text($ops, 250, 749, 8.5, 'Total appointments: ' . $summary['total']);
        clinic_pdf_text($ops, 42, 734, 8.5, 'Generated: ' . $summary['generated']);
        clinic_pdf_line($ops, 42, 722, 553, 722, 1.1);
        $columns = [42, 132, 232, 332, 432, 505];
        $headers = ['Patient', 'Doctor', 'Schedule', 'Priority', 'Service', 'Status'];
        foreach ($headers as $index => $header) {
            clinic_pdf_text($ops, $columns[$index], 705, 7.5, $header, true);
        }
        clinic_pdf_line($ops, 42, 697, 553, 697, 0.6);
        $y = 681;
        if (!$chunk) {
            clinic_pdf_text($ops, 42, $y, 9, 'No appointments found for the selected filters.');
        }
        foreach ($chunk as $row) {
            $values = [
                (string) $row['patient_name'],
                (string) $row['doctor_name'],
                doctors_report_display_date((string) $row['appointment_date']) . ' ' . doctors_report_display_time((string) $row['appointment_time']),
                doctors_report_priority($row),
                'Doctor consultation',
                doctors_report_status_label((string) $row['status']),
            ];
            foreach ($values as $index => $value) {
                $text = clinic_pdf_clean($value);
                $maxLength = $index === 0 || $index === 1 ? 17 : 15;
                if (strlen($text) > $maxLength) {
                    $text = substr($text, 0, $maxLength - 3) . '...';
                }
                clinic_pdf_text($ops, $columns[$index], $y, 7.5, $text);
            }
            clinic_pdf_line($ops, 42, $y - 6, 553, $y - 6, 0.25);
            $y -= 25;
        }
        clinic_pdf_line($ops, 42, 46, 553, 46, 0.45);
        clinic_pdf_text($ops, 42, 31, 7, 'Generated by the Globalife Clinic System.');
        $streams[] = implode("\n", $ops);
    }
    $pdf = doctors_report_pdf_build($streams, $logo);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="Doctors_Report_' . date('Y-m-d') . '.pdf"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    exit;
}

$doctorFilter = (int) ($_GET['doctor_id'] ?? 0);
$dateRange = strtolower(trim((string) ($_GET['date_range'] ?? 'all')));
$allowedDateRanges = ['all', 'today', 'yesterday', 'this_week', 'this_month', 'this_quarter', 'this_year', 'custom'];
if (!in_array($dateRange, $allowedDateRanges, true)) {
    $dateRange = 'all';
}
$requestedFrom = trim((string) ($_GET['date_from'] ?? ''));
$requestedTo = trim((string) ($_GET['date_to'] ?? ''));
[$dateFrom, $dateTo] = doctors_report_date_bounds($dateRange, $requestedFrom, $requestedTo, $today);
$statusFilter = strtolower(trim((string) ($_GET['status'] ?? '')));
$allowedStatuses = ['pending', 'confirmed', 'completed', 'cancelled'];
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}
$searchTerm = trim((string) ($_GET['search'] ?? ''));
if (function_exists('mb_substr')) {
    $searchTerm = mb_substr($searchTerm, 0, 100, 'UTF-8');
} else {
    $searchTerm = substr($searchTerm, 0, 100);
}

$doctors = [];
$doctorResult = $conn->query("SELECT d.id, {$doctorNameSql} AS doctor_name, d.specialty FROM users AS d WHERE d.role = 'doctor' AND COALESCE(d.is_active, 1) = 1 ORDER BY {$doctorNameSql} ASC");
if ($doctorResult) {
    while ($doctor = $doctorResult->fetch_assoc()) {
        $doctors[] = $doctor;
    }
}
if ($doctorFilter > 0 && !array_filter($doctors, static fn (array $doctor): bool => (int) $doctor['id'] === $doctorFilter)) {
    $doctorFilter = 0;
}

$where = ["a.booking_type = 'consultation'", 'a.doctor_id IS NOT NULL', "d.role = 'doctor'", "p.role = 'patient'"];
$params = [];
$types = '';
if ($doctorFilter > 0) {
    $where[] = 'a.doctor_id = ?';
    $params[] = $doctorFilter;
    $types .= 'i';
}
if ($dateFrom !== '') {
    $where[] = 'a.appointment_date >= ?';
    $params[] = $dateFrom;
    $types .= 's';
}
if ($dateTo !== '') {
    $where[] = 'a.appointment_date <= ?';
    $params[] = $dateTo;
    $types .= 's';
}
if ($statusFilter !== '') {
    $where[] = 'LOWER(a.status) = ?';
    $params[] = $statusFilter;
    $types .= 's';
}
if ($searchTerm !== '') {
    $where[] = "({$patientNameSql} LIKE ? OR {$doctorNameSql} LIKE ? OR 'Doctor consultation' LIKE ?)";
    $searchNeedle = '%' . $searchTerm . '%';
    $params[] = $searchNeedle;
    $params[] = $searchNeedle;
    $params[] = $searchNeedle;
    $types .= 'sss';
}
$sql = "SELECT a.id, a.appointment_date, a.appointment_time, a.status, a.doctor_id,
    {$patientNameSql} AS patient_name, {$doctorNameSql} AS doctor_name,
    p.first_name, p.middle_name, p.last_name, p.suffix, p.profile_photo, p.profile_updated_at,
    p.date_of_birth, p.age, p.pregnancy_status, p.pwd_type
    FROM appointments a
    INNER JOIN users p ON p.id = a.patient_id
    INNER JOIN users d ON d.id = a.doctor_id
    WHERE " . implode(' AND ', $where) . "
    ORDER BY a.appointment_date DESC, a.appointment_time DESC, a.id DESC";
$stmt = $conn->prepare($sql);
if (!$stmt) {
    throw new RuntimeException('Doctors report could not be prepared.');
}
if ($params) {
    $bindValues = [$types];
    foreach ($params as $paramIndex => &$paramValue) {
        $bindValues[] = &$paramValue;
    }
    call_user_func_array([$stmt, 'bind_param'], $bindValues);
    unset($paramValue);
}
$stmt->execute();
$reportRows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$selectedDoctorName = 'All Doctors';
foreach ($doctors as $doctor) {
    if ((int) $doctor['id'] === $doctorFilter) {
        $selectedDoctorName = (string) $doctor['doctor_name'];
        break;
    }
}
$summary = [
    'doctor' => $selectedDoctorName,
    'period' => doctors_report_summary_period($dateRange, $dateFrom, $dateTo),
    'status' => $statusFilter !== '' ? doctors_report_status_label($statusFilter) : 'All Statuses',
    'total' => (string) count($reportRows),
    'generated' => date('F j, Y g:i A'),
];

if (strtolower((string) ($_GET['download'] ?? '')) === 'pdf') {
    doctors_report_pdf_output($reportRows, $summary, $clinicInfo);
}

$page = max(1, (int) ($_GET['page'] ?? 1));
$pageSize = 5;
$totalRows = count($reportRows);
$totalPages = max(1, (int) ceil($totalRows / $pageSize));
$page = min($page, $totalPages);
$visibleRows = array_slice($reportRows, ($page - 1) * $pageSize, $pageSize);
$showReport = (string) ($_GET['generate_report'] ?? '') === '1';
$showFilterSuccess = (string) ($_GET['filter_applied'] ?? '') === '1';
$reportLogoPath = clinic_info_logo_web_path($clinicInfo);

function doctors_report_query(array $extra = []): string {
    $query = [
        'doctor_id' => (string) ($_GET['doctor_id'] ?? ''),
        'search' => (string) ($_GET['search'] ?? ''),
        'date_range' => (string) ($_GET['date_range'] ?? 'all'),
        'date_from' => (string) ($_GET['date_from'] ?? ''),
        'date_to' => (string) ($_GET['date_to'] ?? ''),
        'status' => (string) ($_GET['status'] ?? ''),
    ];
    foreach ($extra as $key => $value) {
        $query[$key] = $value;
    }
    return 'doctors_report?' . http_build_query(array_filter($query, static fn ($value): bool => $value !== '' && $value !== null));
}

$additionalStyles = patientAvatarStyles() . '
    .doctors-report-page{max-width:1770px;margin:0 auto;padding:16px 32px 54px;box-sizing:border-box;color:#073b4c}
    .doctors-report-filter-card,.doctors-report-table-card{background:#fff;border:1px solid #d6e8f4;border-radius:18px;box-shadow:0 10px 28px rgba(16,85,125,.06)}
    .doctors-report-filter-card{padding:28px 32px;margin-bottom:28px}.doctors-report-filters{display:grid;grid-template-columns:minmax(120px,1fr) minmax(130px,1fr) minmax(180px,1.25fr) minmax(120px,.9fr) minmax(360px,1.65fr);align-items:end;gap:10px}.doctors-report-actions{display:flex;align-items:center;justify-content:center;gap:8px;min-width:0}
    .doctors-report-field{display:grid;gap:8px;min-width:0}.doctors-report-field label{font-weight:800;color:#173f59;font-size:.98rem}.doctors-report-field select,.doctors-report-field input{width:100%;min-height:48px;padding:0 16px;border:1px solid #cfe1ee;border-radius:10px;background:#fff;color:#17324a;font:inherit;box-sizing:border-box;outline:none}.doctors-report-field select:focus,.doctors-report-field input:focus{border-color:#158dcc;box-shadow:0 0 0 3px rgba(21,141,204,.14)}
    .doctors-report-date-field{min-width:0}.doctors-report-custom-range{display:none;grid-column:1 / -1;grid-template-columns:repeat(2,minmax(240px,360px));gap:18px;margin-top:4px}.doctors-report-custom-range.is-visible{display:grid}.doctors-report-custom-range .doctors-report-field{min-width:0}
    .doctors-report-btn{min-height:48px;padding:0 14px;border:1px solid transparent;border-radius:10px;font:inherit;font-weight:800;cursor:pointer;white-space:nowrap;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;box-sizing:border-box}.doctors-report-btn-primary{color:#fff;background:linear-gradient(135deg,#42c3dd,#007cbb);box-shadow:0 8px 16px rgba(0,124,187,.15)}.doctors-report-btn-secondary{color:#0066ad;background:#fff;border-color:#cfe1ee}.doctors-report-btn-primary:hover,.doctors-report-btn-secondary:hover{transform:translateY(-1px);filter:brightness(1.02)}
    .doctors-report-table-card{padding:30px 36px 20px}.doctors-report-count{font-size:.875rem;font-weight:500;color:#708792}.doctors-report-table-wrap{overflow-x:auto}.doctors-report-table{width:100%;min-width:980px;border-collapse:collapse}.doctors-report-table th{text-align:left;padding:0 14px 18px;border-bottom:1px solid #dce8f0;color:#6b8799;font-size:.83rem;letter-spacing:.08em;text-transform:uppercase}.doctors-report-table td{padding:16px 14px;border-bottom:1px solid #e0ebf2;color:#365f78;vertical-align:middle}.doctors-report-table tbody tr:hover{background:#f7fbfe}.doctors-report-patient{display:flex;align-items:center;gap:10px;min-width:170px}.doctors-report-patient strong{color:#0668bf;font-size:1rem}.doctors-report-doctor{min-width:145px}.doctors-report-schedule strong{display:block;color:#0c304b;font-size:.98rem}.doctors-report-schedule span{display:block;margin-top:4px;color:#607b8d}.doctors-report-priority{white-space:nowrap}.doctors-report-service{min-width:160px}.doctors-report-status{text-align:left}.doctors-report-status-badge{display:inline-flex;align-items:center;padding:8px 12px;border-radius:999px;font-size:.78rem;font-weight:900;text-transform:uppercase;letter-spacing:.03em}.doctors-report-status-badge.pending{background:#fff0c8;color:#a06400}.doctors-report-status-badge.confirmed{background:#e4f0ff;color:#0065bf}.doctors-report-status-badge.completed{background:#dff6e8;color:#087b3f}.doctors-report-status-badge.cancelled{background:#fde8ed;color:#bd1734}.doctors-report-empty{padding:48px 16px;text-align:center;color:#718999}.doctors-report-pagination-footer{display:flex;align-items:center;justify-content:space-between;gap:14px;padding-top:18px;margin-top:4px;border-top:1px solid #eef3f6}.doctors-report-pagination{display:flex;align-items:center;justify-content:flex-end;gap:8px;padding:0}.doctors-report-page-btn{width:36px;height:36px;min-width:36px;padding:0;border:1px solid #dce8ef;border-radius:7px;background:#fff;color:#0b4f80;font:inherit;font-size:.875rem;font-weight:800;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;box-sizing:border-box}.doctors-report-page-btn:hover:not(.disabled){border-color:#0f7cc2;color:#0066cc}.doctors-report-page-btn.active{border-color:#0066cc;background:#0066cc;color:#fff;box-shadow:0 10px 20px rgba(0,102,204,.18)}.doctors-report-page-btn.disabled{opacity:.45;color:#0b4f80;pointer-events:none;background:#fff}.doctors-report-modal{position:fixed;inset:0;z-index:5000;background:rgba(5,32,52,.62);backdrop-filter:blur(4px);display:flex;align-items:center;justify-content:center;padding:20px;box-sizing:border-box}.doctors-report-modal-card{width:min(1100px,100%);max-height:calc(100vh - 40px);overflow:auto;background:#fff;border:1px solid #dce8ef;border-radius:12px;box-shadow:0 24px 70px rgba(7,59,76,.28);padding:0}.doctors-report-modal-actions{display:flex;justify-content:flex-end;align-items:center;gap:8px;padding:14px 20px;border-bottom:1px solid #e6eef4;background:#fbfdff;margin:0}.doctors-report-modal-actions .doctors-report-btn{min-height:38px;padding:0 13px;border-radius:8px;font-size:.82rem}.doctors-report-preview{padding:28px 30px 34px;color:#10233f}.doctors-report-preview-header{display:flex;align-items:center;gap:14px;border:0;border-bottom:0;padding:0}.doctors-report-preview-logo{width:58px;height:58px;flex:0 0 58px;object-fit:contain}.doctors-report-preview-header p{margin:0}.doctors-report-preview-clinic{color:#0066cc;font-weight:800;font-size:.86rem}.doctors-report-preview-location{color:#60758a;font-size:.72rem;margin:0 0 5px!important}.doctors-report-preview-title{margin:0;color:#073b4c;font-size:1.3rem;line-height:1.2}.doctors-report-preview-summary{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px 18px;margin:20px 0;padding:14px 16px;border:1px solid #dce8ef;border-radius:8px;background:#f7fbfe}.doctors-report-preview-summary div{display:grid;gap:3px;min-width:0}.doctors-report-preview-summary span{display:block;color:#708792;font-size:.68rem;font-weight:800;letter-spacing:.04em;text-transform:uppercase}.doctors-report-preview-summary strong{display:block;margin-top:0;color:#10233f;font-size:.82rem;font-weight:700;overflow-wrap:anywhere}.doctors-report-preview .doctors-report-table{min-width:760px;table-layout:fixed;border-collapse:collapse}.doctors-report-preview .doctors-report-table th,.doctors-report-preview .doctors-report-table td{padding:9px 8px;border:1px solid #dce8ef;text-align:left;vertical-align:top;font-size:.76rem;overflow-wrap:anywhere}.doctors-report-preview .doctors-report-table th{background:#eaf7ff;color:#426a7e;font-size:.66rem;font-weight:800;letter-spacing:.03em;text-transform:uppercase}.doctors-report-preview .doctors-report-table .doctors-report-status-badge{padding:3px 7px;font-size:.59rem;white-space:nowrap}.doctors-report-preview .doctors-report-table th:nth-child(1),.doctors-report-preview .doctors-report-table td:nth-child(1){width:20%}.doctors-report-preview .doctors-report-table th:nth-child(2),.doctors-report-preview .doctors-report-table td:nth-child(2){width:20%}.doctors-report-preview .doctors-report-table th:nth-child(3),.doctors-report-preview .doctors-report-table td:nth-child(3){width:21%}.doctors-report-preview .doctors-report-table th:nth-child(4),.doctors-report-preview .doctors-report-table td:nth-child(4){width:15%}.doctors-report-preview .doctors-report-table th:nth-child(5),.doctors-report-preview .doctors-report-table td:nth-child(5){width:16%}.doctors-report-preview .doctors-report-table th:nth-child(6),.doctors-report-preview .doctors-report-table td:nth-child(6){width:8%}
    body.app-layout .doctors-report-modal{position:fixed!important;inset:0!important;left:0!important;top:0!important;right:0!important;bottom:0!important;width:100vw!important;height:100vh!important;min-height:100vh;margin:0!important;z-index:99999!important}
    .doctors-report-success-modal{position:fixed;inset:0;z-index:100000;display:flex;align-items:center;justify-content:center;padding:20px;box-sizing:border-box;background:rgba(5,32,52,.58);backdrop-filter:blur(4px)}.doctors-report-success-card{width:min(420px,100%);padding:30px 26px 26px;border:1px solid #d8e6ed;border-radius:14px;background:#fff;box-shadow:0 24px 70px rgba(7,24,38,.26);text-align:center}.doctors-report-success-icon{display:inline-grid;place-items:center;width:60px;height:60px;margin-bottom:14px;border-radius:50%;background:#dcf7e7;color:#148047;font-size:2rem;font-weight:950}.doctors-report-success-card h2{margin:0 0 8px;color:#073b4c;font-size:1.3rem}.doctors-report-success-card p{margin:0 0 20px;color:#60727d;line-height:1.45}.doctors-report-success-card .doctors-report-btn{min-width:120px;min-height:42px}
    @media (max-width:900px){.doctors-report-filters{grid-template-columns:repeat(3,minmax(0,1fr))}.doctors-report-actions{grid-column:1 / -1}.doctors-report-actions .doctors-report-btn{width:auto}}
    @media (max-width:700px){.doctors-report-page{padding:10px 12px 36px}.doctors-report-filter-card,.doctors-report-table-card{padding:20px 16px;border-radius:14px}.doctors-report-filters{grid-template-columns:1fr;gap:14px}.doctors-report-actions{grid-column:1;display:grid;grid-template-columns:1fr}.doctors-report-actions .doctors-report-btn{width:100%}.doctors-report-custom-range{grid-template-columns:1fr}.doctors-report-pagination-footer{align-items:flex-start;flex-direction:column}.doctors-report-pagination{justify-content:center;flex-wrap:wrap;width:100%}.doctors-report-preview{padding:20px 16px 24px}.doctors-report-preview-summary{grid-template-columns:1fr 1fr}.doctors-report-modal{padding:10px}.doctors-report-modal-actions{justify-content:stretch;flex-wrap:wrap}.doctors-report-modal-actions .doctors-report-btn{flex:1 1 150px}.doctors-report-preview-header{align-items:flex-start}.doctors-report-preview-title{font-size:1.2rem}}
    @media print{body{background:#fff!important}.doctors-report-modal{position:static;padding:0;background:#fff}.doctors-report-modal-card{max-height:none;overflow:visible;box-shadow:none;padding:0;width:100%}.doctors-report-modal-actions,.doctors-report-page>*:not(.doctors-report-modal){display:none!important}.doctors-report-preview-summary{grid-template-columns:repeat(4,1fr)}.doctors-report-preview .doctors-report-table{min-width:0;width:100%;font-size:9pt}.doctors-report-preview .doctors-report-table th,.doctors-report-preview .doctors-report-table td{padding:7px 5px}.doctors-report-preview .doctors-report-table thead{display:table-header-group}.doctors-report-preview .doctors-report-table tr{break-inside:avoid}.doctors-report-preview{color:#000}}
';

include __DIR__ . '/includes/header.php';
?>
<main class="doctors-report-page">
    <section class="doctors-report-filter-card" aria-label="Doctors report filters">
        <form class="doctors-report-filters" method="get" action="doctors_report">
            <div class="doctors-report-field">
                <label for="doctorsReportDoctor">Select Doctor</label>
                <select id="doctorsReportDoctor" name="doctor_id">
                    <option value="">All Doctors</option>
                    <?php foreach ($doctors as $doctor): ?>
                        <?php
                        $doctorOptionLabel = trim((string) $doctor['doctor_name']);
                        $doctorSpecialty = trim((string) ($doctor['specialty'] ?? ''));
                        if ($doctorSpecialty !== '') {
                            $doctorOptionLabel .= ' - ' . strtoupper($doctorSpecialty);
                        }
                        ?>
                        <option value="<?php echo (int) $doctor['id']; ?>"<?php echo $doctorFilter === (int) $doctor['id'] ? ' selected' : ''; ?>><?php echo htmlspecialchars($doctorOptionLabel); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="doctors-report-field doctors-report-date-field">
                <label for="doctorsReportDateRange">Date Filter</label>
                <select id="doctorsReportDateRange" name="date_range">
                    <option value="all"<?php echo $dateRange === 'all' ? ' selected' : ''; ?>>All Dates</option>
                    <option value="today"<?php echo $dateRange === 'today' ? ' selected' : ''; ?>>Today</option>
                    <option value="yesterday"<?php echo $dateRange === 'yesterday' ? ' selected' : ''; ?>>Yesterday</option>
                    <option value="this_week"<?php echo $dateRange === 'this_week' ? ' selected' : ''; ?>>This Week</option>
                    <option value="this_month"<?php echo $dateRange === 'this_month' ? ' selected' : ''; ?>>This Month</option>
                    <option value="this_quarter"<?php echo $dateRange === 'this_quarter' ? ' selected' : ''; ?>>This Quarter</option>
                    <option value="this_year"<?php echo $dateRange === 'this_year' ? ' selected' : ''; ?>>This Year</option>
                    <option value="custom"<?php echo $dateRange === 'custom' ? ' selected' : ''; ?>>Custom Date Range</option>
                </select>
            </div>
            <div class="doctors-report-field">
                <label for="doctorsReportSearch">Search</label>
                <input type="search" id="doctorsReportSearch" name="search" value="<?php echo htmlspecialchars($searchTerm); ?>" placeholder="Patient, doctor, or service">
            </div>
            <div class="doctors-report-field">
                <label for="doctorsReportStatus">Status</label>
                <select id="doctorsReportStatus" name="status">
                    <option value="">All Statuses</option>
                    <?php foreach ($allowedStatuses as $status): ?>
                        <option value="<?php echo htmlspecialchars($status); ?>"<?php echo $statusFilter === $status ? ' selected' : ''; ?>><?php echo htmlspecialchars(doctors_report_status_label($status)); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="doctors-report-actions">
                <button type="submit" name="filter_applied" value="1" class="doctors-report-btn doctors-report-btn-primary">Apply Filter</button>
                <a href="doctors_report" class="doctors-report-btn doctors-report-btn-secondary">Reset</a>
                <button type="submit" name="generate_report" value="1" class="doctors-report-btn doctors-report-btn-primary">Generate Report</button>
            </div>
            <div class="doctors-report-custom-range<?php echo $dateRange === 'custom' ? ' is-visible' : ''; ?>" id="doctorsReportCustomRange">
                <div class="doctors-report-field"><label for="doctorsReportDateFrom">Start Date</label><input type="date" id="doctorsReportDateFrom" name="date_from" value="<?php echo htmlspecialchars($requestedFrom); ?>"></div>
                <div class="doctors-report-field"><label for="doctorsReportDateTo">End Date</label><input type="date" id="doctorsReportDateTo" name="date_to" value="<?php echo htmlspecialchars($requestedTo); ?>"></div>
            </div>
        </form>
    </section>

    <section class="doctors-report-table-card" aria-label="Doctor consultation appointments">
        <?php if (!$visibleRows): ?>
            <div class="doctors-report-empty"><strong>No appointments found</strong><br>There are no doctor consultation appointments matching the selected filters.</div>
        <?php else: ?>
            <div class="doctors-report-table-wrap">
                <table class="doctors-report-table">
                    <thead><tr><th>Patient</th><th>Doctor</th><th>Schedule</th><th>Priority Type</th><th>Service</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($visibleRows as $row): ?>
                        <tr>
                            <td><div class="doctors-report-patient"><?php echo renderPatientAvatar($row, ['size' => 'sm']); ?><strong><?php echo htmlspecialchars((string) $row['patient_name']); ?></strong></div></td>
                            <td class="doctors-report-doctor"><?php echo htmlspecialchars((string) $row['doctor_name']); ?></td>
                            <td class="doctors-report-schedule"><strong><?php echo htmlspecialchars(doctors_report_display_date((string) $row['appointment_date'])); ?></strong><span><?php echo htmlspecialchars(doctors_report_display_time((string) $row['appointment_time'])); ?></span></td>
                            <td class="doctors-report-priority"><?php echo htmlspecialchars(doctors_report_priority($row)); ?></td>
                            <td class="doctors-report-service">Doctor consultation</td>
                            <td class="doctors-report-status"><span class="doctors-report-status-badge <?php echo htmlspecialchars(strtolower((string) $row['status'])); ?>"><?php echo htmlspecialchars(doctors_report_status_label((string) $row['status'])); ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <?php if ($totalRows > 0): ?>
            <div class="doctors-report-pagination-footer">
                <span class="doctors-report-count">Showing <?php echo (($page - 1) * $pageSize + 1); ?> to <?php echo min($page * $pageSize, $totalRows); ?> of <?php echo $totalRows; ?> appointments.</span>
                <div class="doctors-report-pagination" aria-label="Doctors report pages">
                <a class="doctors-report-page-btn<?php echo $page <= 1 ? ' disabled' : ''; ?>" href="<?php echo htmlspecialchars(doctors_report_query(['page' => max(1, $page - 1)])); ?>" aria-label="Previous page">&lsaquo;</a>
                <?php $firstPage = max(1, min($page - 1, $totalPages - 2)); $lastPage = min($totalPages, $firstPage + 2); for ($pageNumber = $firstPage; $pageNumber <= $lastPage; $pageNumber++): ?>
                    <a class="doctors-report-page-btn<?php echo $pageNumber === $page ? ' active' : ''; ?>" href="<?php echo htmlspecialchars(doctors_report_query(['page' => $pageNumber])); ?>"><?php echo $pageNumber; ?></a>
                <?php endfor; ?>
                <a class="doctors-report-page-btn<?php echo $page >= $totalPages ? ' disabled' : ''; ?>" href="<?php echo htmlspecialchars(doctors_report_query(['page' => min($totalPages, $page + 1)])); ?>" aria-label="Next page">&rsaquo;</a>
                </div>
            </div>
        <?php endif; ?>
    </section>

</main>
<?php if ($showReport): ?>
    <div class="doctors-report-modal" role="dialog" aria-modal="true" aria-labelledby="doctorsReportPreviewTitle">
        <div class="doctors-report-modal-card">
            <div class="doctors-report-modal-actions">
                <a class="doctors-report-btn doctors-report-btn-primary" href="<?php echo htmlspecialchars(doctors_report_query(['download' => 'pdf'])); ?>">Download PDF</a>
                <button type="button" class="doctors-report-btn doctors-report-btn-primary" id="printDoctorsReport">Print Report</button>
                <a class="doctors-report-btn doctors-report-btn-secondary" href="<?php echo htmlspecialchars(doctors_report_query()); ?>">Close</a>
            </div>
            <div class="doctors-report-preview" id="doctorsReportPreview">
                <div class="doctors-report-preview-header">
                    <img class="doctors-report-preview-logo" src="<?php echo htmlspecialchars($reportLogoPath); ?>" alt="Globalife clinic logo">
                    <div><p class="doctors-report-preview-clinic"><?php echo htmlspecialchars((string) $clinicInfo['clinic_name']); ?></p><p class="doctors-report-preview-location"><?php echo htmlspecialchars((string) $clinicInfo['clinic_location']); ?></p><h2 class="doctors-report-preview-title" id="doctorsReportPreviewTitle">Doctors Report</h2></div>
                </div>
                <div class="doctors-report-preview-summary">
                    <div><span>Doctor</span><strong><?php echo htmlspecialchars($summary['doctor']); ?></strong></div>
                    <div><span>Date range</span><strong><?php echo htmlspecialchars($summary['period']); ?></strong></div>
                    <div><span>Status</span><strong><?php echo htmlspecialchars($summary['status']); ?></strong></div>
                    <div><span>Total appointments</span><strong><?php echo htmlspecialchars($summary['total']); ?></strong></div>
                    <div><span>Generated</span><strong><?php echo htmlspecialchars(date('F j, Y g:i A')); ?></strong></div>
                </div>
                <div class="doctors-report-table-wrap">
                    <table class="doctors-report-table"><thead><tr><th>Patient</th><th>Doctor</th><th>Schedule</th><th>Priority Type</th><th>Service</th><th>Status</th></tr></thead><tbody>
                    <?php if (!$reportRows): ?><tr><td colspan="6" class="doctors-report-empty">No appointments found for the selected filters.</td></tr><?php else: foreach ($reportRows as $row): ?><tr><td><?php echo htmlspecialchars((string) $row['patient_name']); ?></td><td><?php echo htmlspecialchars((string) $row['doctor_name']); ?></td><td><?php echo htmlspecialchars(doctors_report_display_date((string) $row['appointment_date']) . ' ' . doctors_report_display_time((string) $row['appointment_time'])); ?></td><td><?php echo htmlspecialchars(doctors_report_priority($row)); ?></td><td>Doctor consultation</td><td><span class="doctors-report-status-badge <?php echo htmlspecialchars(strtolower((string) $row['status'])); ?>"><?php echo htmlspecialchars(doctors_report_status_label((string) $row['status'])); ?></span></td></tr><?php endforeach; endif; ?>
                    </tbody></table>
                </div>
            </div>
        </div>
    </div>
<?php endif; ?>
<?php if ($showFilterSuccess): ?>
    <div class="doctors-report-success-modal" id="doctorsReportFilterSuccess" role="dialog" aria-modal="true" aria-labelledby="doctorsReportFilterSuccessTitle">
        <div class="doctors-report-success-card">
            <span class="doctors-report-success-icon" aria-hidden="true">✓</span>
            <h2 id="doctorsReportFilterSuccessTitle">Filters Applied</h2>
            <p>The selected filters were applied successfully.</p>
            <button type="button" class="doctors-report-btn doctors-report-btn-primary" id="doctorsReportFilterSuccessOk">OK</button>
        </div>
    </div>
<?php endif; ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var reportForm = document.querySelector('.doctors-report-filters');
    var doctorSelect = document.getElementById('doctorsReportDoctor');
    if (reportForm && doctorSelect) {
        doctorSelect.addEventListener('change', function () {
            reportForm.submit();
        });
    }
    var dateSelect = document.getElementById('doctorsReportDateRange');
    var customRange = document.getElementById('doctorsReportCustomRange');
    if (dateSelect && customRange) {
        dateSelect.addEventListener('change', function () {
            customRange.classList.toggle('is-visible', dateSelect.value === 'custom');
            if (dateSelect.value !== 'custom' && reportForm) {
                reportForm.submit();
            }
        });
    }
    var statusSelect = document.getElementById('doctorsReportStatus');
    if (statusSelect && reportForm) {
        statusSelect.addEventListener('change', function () {
            reportForm.submit();
        });
    }
    var searchInput = document.getElementById('doctorsReportSearch');
    if (searchInput && reportForm) {
        searchInput.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
                reportForm.submit();
            }
        });
    }
    var dateFromInput = document.getElementById('doctorsReportDateFrom');
    var dateToInput = document.getElementById('doctorsReportDateTo');
    if (dateFromInput && dateToInput && reportForm) {
        var submitCustomRange = function () {
            if (dateSelect && dateSelect.value === 'custom' && dateFromInput.value && dateToInput.value) {
                reportForm.submit();
            }
        };
        dateFromInput.addEventListener('change', submitCustomRange);
        dateToInput.addEventListener('change', submitCustomRange);
    }
    var filterSuccessModal = document.getElementById('doctorsReportFilterSuccess');
    var filterSuccessOk = document.getElementById('doctorsReportFilterSuccessOk');
    if (filterSuccessModal) {
        var closeFilterSuccess = function () {
            filterSuccessModal.style.display = 'none';
            filterSuccessModal.setAttribute('aria-hidden', 'true');
        };
        if (filterSuccessOk) {
            filterSuccessOk.addEventListener('click', closeFilterSuccess);
            filterSuccessOk.focus();
        }
        filterSuccessModal.addEventListener('click', function (event) {
            if (event.target === filterSuccessModal) closeFilterSuccess();
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') closeFilterSuccess();
        });
        var filterUrl = new URL(window.location.href);
        filterUrl.searchParams.delete('filter_applied');
        if (window.history && window.history.replaceState) {
            window.history.replaceState({}, document.title, filterUrl.toString());
        }
    }
    var printButton = document.getElementById('printDoctorsReport');
    var preview = document.getElementById('doctorsReportPreview');
    if (printButton && preview) {
        printButton.addEventListener('click', function () {
            var printWindow = window.open('', '_blank', 'width=1200,height=900');
            if (!printWindow) return;
            printWindow.document.write('<!doctype html><html><head><title>Doctors Report</title><style>@page{size:A4;margin:14mm}body{font-family:Arial,sans-serif;color:#073b4c;margin:0}.doctors-report-preview-header{display:flex;gap:14px;align-items:center;border-bottom:1px solid #d9e6ef;padding-bottom:14px}.doctors-report-preview-logo{width:58px;height:58px;object-fit:contain}.doctors-report-preview-header p{margin:0}.doctors-report-preview-clinic{font-weight:bold;font-size:16px}.doctors-report-preview-location{font-size:10px;color:#607b8d;margin-top:3px!important}.doctors-report-preview-title{font-size:20px;margin:8px 0 0}.doctors-report-preview-summary{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;padding:15px 0}.doctors-report-preview-summary div{border:1px solid #dce8f0;padding:8px}.doctors-report-preview-summary span{display:block;color:#607b8d;font-size:9px}.doctors-report-preview-summary strong{display:block;font-size:10px;margin-top:4px}.doctors-report-table{width:100%;border-collapse:collapse;font-size:9px}.doctors-report-table th{text-align:left;text-transform:uppercase;font-size:8px;letter-spacing:.05em;color:#557487;border-bottom:1px solid #b8cfdd;padding:8px 5px}.doctors-report-table td{border-bottom:1px solid #e2edf2;padding:8px 5px;vertical-align:top}.doctors-report-table thead{display:table-header-group}.doctors-report-table tr{break-inside:avoid}</style></head><body>' + preview.innerHTML + '</body></html>');
            printWindow.document.close();
            printWindow.focus();
            printWindow.print();
        });
    }
});
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
