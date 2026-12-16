<?php
require_once 'includes/session.php';
checkRole('patient');

require_once 'config/database.php';
require_once 'includes/appointment_booking.php';
require_once __DIR__ . '/includes/patient_profile_photo.php';
require_once __DIR__ . '/includes/lab_services_seed_data.php';
require_once __DIR__ . '/includes/doctor_schedule.php';

$currentUser = getCurrentUser();

if (isset($_GET['reset']) || isset($_GET['start'])) {
    unset($_SESSION['lab_booking']);
}

if (!isset($_SESSION['lab_booking']) || !is_array($_SESSION['lab_booking'])) {
    $_SESSION['lab_booking'] = [];
}
$bk =& $_SESSION['lab_booking'];
$defaults = [
    'step' => 1,
    'type' => null,
    'service_ids' => [],
    'doctor_id' => null,
    'consultation_specialty' => '',
    'price_channel' => 'opd',
    'appointment_date' => '',
    'appointment_time' => '',
    'calendar_ready' => false,
];
foreach ($defaults as $k => $v) {
    if (!array_key_exists($k, $bk)) {
        $bk[$k] = $v;
    }
}
$bk['price_channel'] = 'opd';

function booking_step_back(array &$booking): void {
    $currentStep = (int) ($booking['step'] ?? 1);
    if ($currentStep <= 1) {
        return;
    }

    if (($booking['type'] ?? '') === 'ultrasound' && $currentStep === 4) {
        $booking['step'] = 1;
    } else {
        $booking['step'] = $currentStep - 1;
    }

    if ($booking['step'] === 1) {
        $booking['type'] = null;
        $booking['service_ids'] = [];
        $booking['doctor_id'] = null;
        $booking['consultation_specialty'] = '';
        $booking['price_channel'] = 'opd';
        $booking['appointment_date'] = '';
        $booking['appointment_time'] = '';
        $booking['calendar_ready'] = false;
    } elseif ($booking['step'] === 2) {
        $booking['doctor_id'] = null;
        $booking['consultation_specialty'] = '';
        $booking['appointment_date'] = '';
        $booking['appointment_time'] = '';
    } elseif ($booking['step'] === 3) {
        $booking['doctor_id'] = null;
        $booking['appointment_date'] = '';
        $booking['appointment_time'] = '';
    } elseif (($booking['type'] ?? '') === 'ultrasound' && $booking['step'] < 4) {
        $booking['step'] = 1;
    } elseif ($booking['step'] <= 3) {
        $booking['appointment_time'] = '';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['booking_step'])) {
    $requestedStep = max(1, min(5, (int) $_GET['booking_step']));
    while ((int) ($bk['step'] ?? 1) > $requestedStep) {
        booking_step_back($bk);
    }
}

if (isset($_GET['step_back'])) {
    booking_step_back($bk);
    header('Location: book_appointment?booking_step=' . (int) ($bk['step'] ?? 1));
    exit;
}

$conn = getDBConnection();
init_doctor_schema_and_accounts($conn);

$headerNameSql = dbUsersNameExpression();
$headerStmt = $conn->prepare("SELECT {$headerNameSql} AS full_name, email, email_verified_at, phone, phone_verified_at, profile_photo, profile_updated_at FROM users WHERE id = ?");
$headerStmt->bind_param("i", $currentUser['id']);
$headerStmt->execute();
$patientHeaderDetails = $headerStmt->get_result()->fetch_assoc() ?: [];
$headerStmt->close();
$headerPatientPhotoUrl = patientProfilePhotoUrl($patientHeaderDetails['profile_photo'] ?? null, $patientHeaderDetails['profile_updated_at'] ?? null);
$headerPatientInitials = patientProfileInitials($patientHeaderDetails['full_name'] ?? $currentUser['full_name']);
$headerPatientDisplayName = $patientHeaderDetails['full_name'] ?? $currentUser['full_name'];
$hasVerifiedEmail = filter_var(trim((string) ($patientHeaderDetails['email'] ?? '')), FILTER_VALIDATE_EMAIL) !== false
    && trim((string) ($patientHeaderDetails['email_verified_at'] ?? '')) !== '';
$hasVerifiedPhone = clinic_sms_normalize_phone(trim((string) ($patientHeaderDetails['phone'] ?? ''))) !== null
    && trim((string) ($patientHeaderDetails['phone_verified_at'] ?? '')) !== '';
$bookingAccessBlocked = !$hasVerifiedEmail && !$hasVerifiedPhone;

if ($bookingAccessBlocked && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Location: book_appointment?contact_required=1');
    exit;
}

$error = '';
$bookedId = isset($_GET['booked']) ? (int) $_GET['booked'] : 0;
$bookedQueueNumber = '';
if ($bookedId > 0) {
    appointment_init_queue_schema($conn);
    $queueStmt = $conn->prepare("SELECT q.queue_number
        FROM clinic_queue q
        INNER JOIN appointments a ON a.id = q.appointment_id
        WHERE q.appointment_id = ?
          AND q.status <> 'cancelled'
          AND a.status IN ('confirmed', 'completed')
        LIMIT 1");
    $queueStmt->bind_param('i', $bookedId);
    $queueStmt->execute();
    $bookedQueueRow = $queueStmt->get_result()->fetch_assoc();
    $queueStmt->close();
    $bookedQueueNumber = (string) ($bookedQueueRow['queue_number'] ?? '');
}
$appointmentEmailWarning = (string) ($_SESSION['appointment_email_warning'] ?? '');
unset($_SESSION['appointment_email_warning']);

/**
 * Package deals in booking: first price sheet only (OPD pre-employment, sanitary permit, CVSU).
 *
 * @return array<int,array<string,mixed>>
 */
function fetchLabBookingPackages(mysqli $conn): array {
    $cats = lab_booking_package_only_categories();
    $placeholders = implode(',', array_fill(0, count($cats), '?'));
    $types = str_repeat('s', count($cats));
    $sql = "SELECT id, name, category, description, included_tests, opd_price, home_service_price, is_package FROM lab_services WHERE is_active = 1 AND is_package = 1 AND category IN ($placeholders) ORDER BY category, name";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$cats);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * Individual tests: second price sheet (excludes sheet-1 categories even if mis-tagged).
 *
 * @return array<int,array<string,mixed>>
 */
function fetchLabBookingIndividuals(mysqli $conn): array {
    $cats = lab_booking_package_only_categories();
    $placeholders = implode(',', array_fill(0, count($cats), '?'));
    $types = str_repeat('s', count($cats));
    $sql = "SELECT id, name, category, description, included_tests, opd_price, home_service_price, is_package FROM lab_services WHERE is_active = 1 AND is_package = 0 AND category NOT IN ($placeholders) ORDER BY category, name";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$cats);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * @param int[] $ids
 * @return array<int,array<string,mixed>>
 */
function fetchServicesByIds(mysqli $conn, array $ids): array {
    if (empty($ids)) {
        return [];
    }
    $ids = array_values(array_unique(array_map('intval', $ids)));
    $ids = array_filter($ids, fn ($i) => $i > 0);
    if (empty($ids)) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $types = str_repeat('i', count($ids));
    $sql = "SELECT id, name, category, description, included_tests, opd_price, home_service_price, is_package FROM lab_services WHERE is_active = 1 AND id IN ($placeholders)";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$ids);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function serviceUnitPrice(array $svc, string $channel): float {
    if ($channel === 'home' && isset($svc['home_service_price']) && $svc['home_service_price'] !== null && (float) $svc['home_service_price'] > 0) {
        return (float) $svc['home_service_price'];
    }
    return (float) $svc['opd_price'];
}

function consultationDoctorDirectory(mysqli $conn): array {
    $doctorNameSql = dbUsersNameExpression();
    $sql = "SELECT id, username, {$doctorNameSql} AS full_name, specialty
            FROM users
            WHERE role = 'doctor'
              AND COALESCE(is_active, 1) = 1
            ORDER BY {$doctorNameSql} ASC";
    $stmt = $conn->prepare($sql);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    foreach ($rows as &$row) {
        $row['clinic_hours'] = doctor_format_clinic_hours_lines(
            doctor_fetch_availability_slots($conn, (int) $row['id'])
        );
    }
    unset($row);

    return $rows;
}

function consultationSpecialtyParts(string $specialty): array {
    $parts = preg_split('/\s*\/\s*/', trim($specialty));
    $normalized = [];
    foreach (is_array($parts) ? $parts : [] as $part) {
        $part = trim((string) preg_replace('/^\s*(?:and|&)\s+/i', '', trim((string) $part)));
        if ($part === '') {
            continue;
        }
        $key = strtolower((string) preg_replace('/\s+/', ' ', $part));
        $normalized[$key] = $key === 'pediatrician' ? 'Pediatrician' : ($key === 'general doctor' ? 'General Doctor' : $part);
    }
    return array_values($normalized);
}

function consultationSpecialtyLabel(string $specialty): string {
    $parts = consultationSpecialtyParts($specialty);
    $hasGeneralDoctor = in_array('General Doctor', $parts, true);
    $hasPediatrician = in_array('Pediatrician', $parts, true);
    if ($hasGeneralDoctor && $hasPediatrician) {
        return 'General Doctor / Pediatrician';
    }
    return $parts[0] ?? '';
}

function consultationSpecialties(array $doctors): array {
    $found = [];
    foreach ($doctors as $doctor) {
        $specialtyLabel = consultationSpecialtyLabel((string) ($doctor['specialty'] ?? 'General Doctor'));
        if ($specialtyLabel !== '') {
            $found[$specialtyLabel] = true;
        }
    }

    $ordered = [];
    foreach (['General Doctor', 'Pediatrician', 'General Doctor / Pediatrician'] as $preferred) {
        if (isset($found[$preferred])) {
            $ordered[] = $preferred;
            unset($found[$preferred]);
        }
    }
    return array_merge($ordered, array_keys($found));
}

function consultationDoctorMatchesSpecialty(array $doctor, string $specialty): bool {
    $selectedParts = consultationSpecialtyParts($specialty);
    if (empty($selectedParts)) {
        return false;
    }
    $doctorParts = consultationSpecialtyParts((string) ($doctor['specialty'] ?? ''));
    return count($selectedParts) === count($doctorParts)
        && empty(array_diff($selectedParts, $doctorParts))
        && empty(array_diff($doctorParts, $selectedParts));
}

function consultationDoctorNameKey(string $name): string {
    return strtolower((string) preg_replace('/\s+/', ' ', trim($name)));
}

function bookingAutomaticTime(mysqli $conn, array $booking, string $date): string {
    $dayOfWeek = (int) date('N', strtotime($date));
    $windows = [];

    if (($booking['type'] ?? '') === 'consultation' && !empty($booking['doctor_id'])) {
        foreach (doctor_fetch_availability_slots($conn, (int) $booking['doctor_id']) as $slot) {
            if ((int) ($slot['day_of_week'] ?? 0) === $dayOfWeek) {
                $windows[] = [
                    substr((string) $slot['time_start'], 0, 5),
                    substr((string) $slot['time_end'], 0, 5),
                ];
            }
        }
    } elseif (($booking['type'] ?? '') === 'ultrasound') {
        if (appointment_ultrasound_is_available_date($date)) {
            $windows[] = ['08:00', '17:00'];
        }
    } elseif ($dayOfWeek >= 1 && $dayOfWeek <= 6) {
        $windows[] = ['08:00', '17:00'];
    }

    $today = date('Y-m-d');
    $minimumTime = $date === $today ? date('H:i', strtotime('+15 minutes')) : '00:00';
    foreach ($windows as [$start, $end]) {
        $candidate = max($start, $minimumTime);
        if ($candidate <= $end) {
            return $candidate;
        }
    }

    return '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['booking_action'] ?? '';

    if ($action === 'begin_booking') {
        $bk['appointment_date'] = '';
        $bk['appointment_time'] = '';
        $bk['doctor_id'] = null;
        $bk['consultation_specialty'] = '';
        $bk['calendar_ready'] = true;
        $bk['step'] = 1;
        header('Location: book_appointment?booking_step=' . (int) ($bk['step'] ?? 1));
        exit;
    }

    if ($action === 'progressive_booking') {
        $t = trim((string) ($_POST['booking_type'] ?? ''));
        $allowedTypes = ['package', 'individual', 'consultation', 'ultrasound'];
        $bk['type'] = $t;
        $bk['service_ids'] = [];
        $bk['doctor_id'] = null;
        $bk['consultation_specialty'] = '';
        $bk['price_channel'] = 'opd';
        $bk['calendar_ready'] = true;
        $bk['step'] = 1;

        if (!in_array($t, $allowedTypes, true)) {
            $error = 'Please choose an appointment type.';
        } elseif ($t === 'consultation') {
            $specialty = trim((string) ($_POST['consultation_specialty'] ?? ''));
            $doctorId = (int) ($_POST['doctor_id'] ?? 0);
            $doctors = consultationDoctorDirectory($conn);
            $specialties = consultationSpecialties($doctors);
            $matchedDoctor = null;
            foreach ($doctors as $doctor) {
                if ((int) ($doctor['id'] ?? 0) === $doctorId && consultationDoctorMatchesSpecialty($doctor, $specialty)) {
                    $matchedDoctor = $doctor;
                    break;
                }
            }
            if ($specialty === '' || !in_array($specialty, $specialties, true)) {
                $error = 'Please select a doctor specialization.';
            } elseif (!$matchedDoctor) {
                $error = 'Please select a doctor for the chosen specialization.';
            } else {
                $bk['consultation_specialty'] = $specialty;
                $bk['doctor_id'] = $doctorId;
            }
        } elseif ($t === 'package') {
            $packageId = (int) ($_POST['package_id'] ?? 0);
            $validPackageIds = array_map(
                static fn (array $package): int => (int) ($package['id'] ?? 0),
                fetchLabBookingPackages($conn)
            );
            if ($packageId <= 0 || !in_array($packageId, $validPackageIds, true)) {
                $error = 'Please select a laboratory package.';
            } else {
                $bk['service_ids'] = [$packageId];
            }
        } elseif ($t === 'individual') {
            $ids = $_POST['service_ids'] ?? [];
            $ids = is_array($ids) ? array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0))) : [];
            $validIndividualIds = array_map(
                static fn (array $service): int => (int) ($service['id'] ?? 0),
                fetchLabBookingIndividuals($conn)
            );
            $invalidIds = array_diff($ids, $validIndividualIds);
            if (empty($ids) || !empty($invalidIds)) {
                $error = 'Please select at least one valid laboratory test.';
            } else {
                $bk['service_ids'] = $ids;
            }
        }

        $date = trim((string) ($_POST['appointment_date'] ?? ''));
        $bk['appointment_date'] = $date;
        $bk['appointment_time'] = '';
        if ($error === '' && $date === '') {
            $error = 'Please choose an appointment date.';
        }
        if ($error === '' && $date !== '') {
            try {
                $selectedDate = new DateTime($date);
                $today = new DateTime();
                $today->setTime(0, 0, 0);
                if ($selectedDate < $today) {
                    $error = 'Appointment date cannot be in the past.';
                } elseif (appointment_date_booking_cutoff_passed($date)) {
                    $error = 'Booking for today is closed after 5:00 PM. Please choose another date.';
                }
            } catch (Exception $e) {
                $error = 'Please choose a valid appointment date.';
            }
        }
        if ($error === '' && $date !== '') {
            $time = bookingAutomaticTime($conn, $bk, $date);
            if ($t === 'ultrasound' && !appointment_ultrasound_is_available_date($date)) {
                $error = 'Ultra sound appointments are available on Wednesday and Saturday only. Please choose another date.';
            } elseif ($time === '') {
                $error = 'There is no remaining availability on the selected date. Please choose another date.';
            } elseif ($t === 'consultation' && !user_is_doctor_available_at($conn, (int) $bk['doctor_id'], $date, $time)) {
                $error = 'The selected doctor is not available on that date. Please choose another date.';
            } elseif ($t === 'consultation' && appointment_doctor_day_capacity($conn, (int) $bk['doctor_id'], $date)['is_full']) {
                $capacity = appointment_doctor_day_capacity($conn, (int) $bk['doctor_id'], $date);
                $error = 'This doctor is fully booked on the selected date (' . $capacity['booked'] . '/' . $capacity['limit'] . ' bookings).';
            } elseif ($t === 'ultrasound' && appointment_ultrasound_day_capacity($conn, $date)['is_full']) {
                $capacity = appointment_ultrasound_day_capacity($conn, $date);
                $error = 'Ultra sound appointments are fully booked on the selected date (' . $capacity['booked'] . '/' . $capacity['limit'] . ' bookings).';
            } elseif ($t !== 'consultation' && appointment_lab_day_capacity($conn, $date)['is_full']) {
                $capacity = appointment_lab_day_capacity($conn, $date);
                $error = 'Laboratory appointments are fully booked on the selected date (' . $capacity['booked'] . '/' . $capacity['limit'] . ' bookings).';
            } elseif ($t !== 'consultation' && !appointment_clinic_is_open_at($date, $time)) {
                $error = 'The clinic is closed on the selected date. Please choose another date.';
            }
            if ($error === '') {
                $bk['appointment_date'] = $date;
                $bk['appointment_time'] = $time;
                $booking = appointment_create_direct(
                    $conn,
                    (int) $currentUser['id'],
                    [
                        'type' => $bk['type'],
                        'service_ids' => $bk['service_ids'],
                        'doctor_id' => $bk['type'] === 'consultation' && !empty($bk['doctor_id']) ? (int) $bk['doctor_id'] : null,
                        'price_channel' => $bk['price_channel'],
                        'appointment_date' => $bk['appointment_date'],
                        'appointment_time' => $bk['appointment_time'],
                    ]
                );

                if (!$booking['ok']) {
                    $error = (string) $booking['error'];
                } else {
                    unset($_SESSION['lab_booking']);
                    $failedChannels = [];
                    if (empty($booking['email_sent'])) {
                        $failedChannels[] = 'email';
                    }
                    if (empty($booking['sms_sent'])) {
                        $failedChannels[] = 'SMS';
                    }
                    if ($failedChannels) {
                        $_SESSION['appointment_email_warning'] = 'Your appointment was saved, but the '
                            . implode(' and ', $failedChannels)
                            . ' notification could not be delivered. You can still view the booking in My Appointments.';
                    }
                    $appointmentId = (int) $booking['appointment_id'];
                    $conn->close();
                    header('Location: book_appointment?booked=' . $appointmentId);
                    exit;
                }
            }
        }
    }

    if ($action === 'select_type') {
        $t = $_POST['booking_type'] ?? '';
        if (!in_array($t, ['package', 'individual', 'consultation', 'ultrasound'], true)) {
            $error = 'Please choose a service type.';
        } else {
            $preferredDate = trim($_POST['preferred_date'] ?? '');
            if ($preferredDate !== '') {
                try {
                    $pickedDate = new DateTime($preferredDate);
                    $todayDate = new DateTime();
                    $todayDate->setTime(0, 0, 0);
                    if ($pickedDate >= $todayDate) {
                        $bk['appointment_date'] = $preferredDate;
                    }
                } catch (Exception $e) {
                    $bk['appointment_date'] = '';
                }
            }
            $bk['type'] = $t;
            $bk['service_ids'] = [];
            $bk['doctor_id'] = null;
            $bk['consultation_specialty'] = '';
            $bk['calendar_ready'] = true;
            $bk['step'] = $t === 'ultrasound' ? 4 : 2;
        header('Location: book_appointment?booking_step=' . (int) ($bk['step'] ?? 1));
            exit;
        }
    }

    if ($action === 'choose_services') {
        if ($bk['type'] === 'consultation') {
            $specialty = trim((string) ($_POST['consultation_specialty'] ?? ''));
            $availableSpecialties = consultationSpecialties(consultationDoctorDirectory($conn));
            if ($specialty === '' || !in_array($specialty, $availableSpecialties, true)) {
                $error = 'Please select a doctor specialization before continuing.';
            } else {
                $bk['consultation_specialty'] = $specialty;
                $bk['doctor_id'] = null;
                $bk['service_ids'] = [];
                $bk['appointment_date'] = '';
                $bk['appointment_time'] = '';
                $bk['step'] = 3;
        header('Location: book_appointment?booking_step=' . (int) ($bk['step'] ?? 1));
                exit;
            }
        } elseif ($bk['type'] === 'package') {
            $pid = (int) ($_POST['package_id'] ?? 0);
            if ($pid <= 0) {
                $error = 'Please select a package.';
            } else {
                $bk['service_ids'] = [$pid];
                $bk['doctor_id'] = null;
                $bk['consultation_specialty'] = '';
                $bk['step'] = 3;
        header('Location: book_appointment?booking_step=' . (int) ($bk['step'] ?? 1));
                exit;
            }
        } elseif ($bk['type'] === 'individual') {
            $ids = $_POST['service_ids'] ?? [];
            if (!is_array($ids)) {
                $ids = [];
            }
            $ids = array_map('intval', $ids);
            $ids = array_values(array_filter($ids, fn ($i) => $i > 0));
            if (empty($ids)) {
                $error = 'Select at least one laboratory test.';
            } else {
                $bk['service_ids'] = $ids;
                $bk['doctor_id'] = null;
                $bk['consultation_specialty'] = '';
                $bk['step'] = 3;
        header('Location: book_appointment?booking_step=' . (int) ($bk['step'] ?? 1));
                exit;
            }
        } else {
            $bk['step'] = 1;
        header('Location: book_appointment?booking_step=' . (int) ($bk['step'] ?? 1));
            exit;
        }
    }

    if ($action === 'choose_doctor') {
        if ($bk['type'] !== 'consultation') {
            $bk['step'] = 2;
        header('Location: book_appointment?booking_step=' . (int) ($bk['step'] ?? 1));
            exit;
        }
        $doctorId = (int) ($_POST['doctor_id'] ?? 0);
        $specialty = trim((string) ($bk['consultation_specialty'] ?? ''));
        $matchedDoctor = null;
        foreach (consultationDoctorDirectory($conn) as $doctor) {
            if ((int) ($doctor['id'] ?? 0) === $doctorId && consultationDoctorMatchesSpecialty($doctor, $specialty)) {
                $matchedDoctor = $doctor;
                break;
            }
        }
        if (!$matchedDoctor) {
            $error = 'Please choose a doctor for the selected specialization.';
        } else {
            $bk['doctor_id'] = $doctorId;
            $bk['appointment_date'] = '';
            $bk['appointment_time'] = '';
            $bk['step'] = 4;
        header('Location: book_appointment?booking_step=' . (int) ($bk['step'] ?? 1));
            exit;
        }
    }

    if ($action === 'set_channel') {
        $bk['price_channel'] = 'opd';
        if ($bk['type'] !== 'consultation') {
            $bk['doctor_id'] = null;
        }
        if (in_array($bk['type'], ['package', 'individual'], true) && empty($bk['service_ids'])) {
            $bk['step'] = 2;
        header('Location: book_appointment?booking_step=' . (int) ($bk['step'] ?? 1));
            exit;
        }
        $bk['step'] = 4;
        header('Location: book_appointment?booking_step=' . (int) ($bk['step'] ?? 1));
        exit;
    }

    if ($action === 'refresh_schedule') {
        $d = trim($_POST['appointment_date'] ?? '');
        if ($d !== '') {
            $bk['appointment_date'] = $d;
            $bk['appointment_time'] = bookingAutomaticTime($conn, $bk, $d);
        }
        if ($bk['type'] !== 'consultation') {
            $bk['doctor_id'] = null;
        }
        $bk['step'] = 4;
        header('Location: book_appointment?booking_step=' . (int) ($bk['step'] ?? 1));
        exit;
    }

    if ($action === 'set_schedule') {
        $d = trim($_POST['appointment_date'] ?? '');
        $bk['step'] = 4;
        if ($d !== '') {
            $bk['appointment_date'] = $d;
        }
        if ($d === '') {
            $error = 'Please choose an appointment date.';
            if ($bk['type'] !== 'consultation') {
                $bk['doctor_id'] = null;
            }
        } else {
            $t = bookingAutomaticTime($conn, $bk, $d);
            $selected_date = new DateTime($d);
            $today = new DateTime();
            $today->setTime(0, 0, 0);
            if ($selected_date < $today) {
                $error = 'Appointment date cannot be in the past.';
                if ($bk['type'] !== 'consultation') {
                    $bk['doctor_id'] = null;
                }
            } elseif (appointment_date_booking_cutoff_passed($d)) {
                $error = 'Booking for today is closed after 5:00 PM. Please choose another date.';
            } elseif ($bk['type'] === 'ultrasound' && !appointment_ultrasound_is_available_date($d)) {
                $error = 'Ultra sound appointments are available on Wednesday and Saturday only. Please choose another date.';
            } elseif ($t === '') {
                $error = 'There is no remaining availability on the selected date. Please choose another date.';
            } elseif ($bk['type'] === 'consultation' && empty($bk['doctor_id'])) {
                $error = 'Please choose a doctor before selecting a schedule.';
            } elseif ($bk['type'] === 'consultation' && !user_is_doctor_available_at($conn, (int) $bk['doctor_id'], $d, $t)) {
                $error = 'The selected doctor is not available on that date. Please choose one of the doctor schedule days.';
            } elseif ($bk['type'] === 'consultation' && appointment_doctor_day_capacity($conn, (int) $bk['doctor_id'], $d)['is_full']) {
                $capacity = appointment_doctor_day_capacity($conn, (int) $bk['doctor_id'], $d);
                $error = 'This doctor is fully booked on the selected date ('
                    . $capacity['booked'] . '/' . $capacity['limit']
                    . ' bookings). Please choose another date.';
            } elseif ($bk['type'] === 'ultrasound' && appointment_ultrasound_day_capacity($conn, $d)['is_full']) {
                $capacity = appointment_ultrasound_day_capacity($conn, $d);
                $error = 'Ultra sound appointments are fully booked on the selected date ('
                    . $capacity['booked'] . '/' . $capacity['limit']
                    . ' bookings). Please choose another date.';
            } elseif ($bk['type'] !== 'consultation' && appointment_lab_day_capacity($conn, $d)['is_full']) {
                $capacity = appointment_lab_day_capacity($conn, $d);
                $error = ($bk['type'] === 'ultrasound' ? 'Ultra sound appointments' : 'Laboratory appointments')
                    . ' are fully booked on the selected date ('
                    . $capacity['booked'] . '/' . $capacity['limit']
                    . ' bookings). Please choose another date.';
            } elseif ($bk['type'] !== 'consultation' && !appointment_clinic_is_open_at($d, $t)) {
                $error = 'The clinic is closed on the selected date. Please choose another date.';
            } else {
                if ($bk['type'] !== 'consultation') {
                    $bk['doctor_id'] = null;
                }
            }
            if ($error === '') {
                $bk['appointment_date'] = $d;
                $bk['appointment_time'] = $t;
                $bk['step'] = 5;
        header('Location: book_appointment?booking_step=' . (int) ($bk['step'] ?? 1));
                exit;
            }
        }
    }

    if ($action === 'confirm_booking') {
        $hasBookingSelection = $bk['type'] === 'consultation'
            ? !empty($bk['doctor_id'])
            : ($bk['type'] === 'ultrasound' || !empty($bk['service_ids']));
        if ($bk['step'] < 5 || !$hasBookingSelection || $bk['type'] === null) {
            $bk['step'] = 1;
        header('Location: book_appointment?booking_step=' . (int) ($bk['step'] ?? 1));
            exit;
        }
        if ($bk['type'] !== 'consultation') {
            $bk['doctor_id'] = null;
        }

        if (($_POST['appointment_terms_agreed'] ?? '') !== '1') {
            $error = 'Please review and agree to the appointment request terms before submitting.';
        }

        if ($error === '') {
            $booking = appointment_create_direct(
                $conn,
                (int) $currentUser['id'],
                [
                    'type' => $bk['type'],
                    'service_ids' => $bk['service_ids'],
                    'doctor_id' => $bk['type'] === 'consultation' && !empty($bk['doctor_id']) ? (int) $bk['doctor_id'] : null,
                    'price_channel' => $bk['price_channel'],
                    'appointment_date' => $bk['appointment_date'],
                    'appointment_time' => $bk['appointment_time'],
                ]
            );

            if (!$booking['ok']) {
                $error = (string) $booking['error'];
            } else {
                unset($_SESSION['lab_booking']);
                $failedChannels = [];
                if (empty($booking['email_sent'])) {
                    $failedChannels[] = 'email';
                }
                if (empty($booking['sms_sent'])) {
                    $failedChannels[] = 'SMS';
                }
                if ($failedChannels) {
                    $_SESSION['appointment_email_warning'] = 'Your appointment was saved, but the '
                        . implode(' and ', $failedChannels)
                        . ' notification could not be delivered. You can still view the booking in My Appointments.';
                }
                $appointmentId = (int) $booking['appointment_id'];
                $conn->close();
                header('Location: book_appointment?booked=' . $appointmentId);
                exit;
            }
        }
    }
}

$step = (int) ($bk['step'] ?? 1);
if ($step < 1) {
    $step = 1;
}
if ($step > 5) {
    $step = 5;
}

if ($step === 2 && empty($bk['type'])) {
    $step = 1;
    $bk['step'] = 1;
}
if ($bk['type'] === 'ultrasound' && in_array($step, [2, 3], true)) {
    $step = 4;
    $bk['step'] = 4;
}
if ($step >= 3 && $bk['type'] === 'consultation' && trim((string) ($bk['consultation_specialty'] ?? '')) === '') {
    $step = 2;
    $bk['step'] = 2;
}
if ($step >= 4 && $bk['type'] === 'consultation' && empty($bk['doctor_id'])) {
    $step = 3;
    $bk['step'] = 3;
}
if ($step >= 3 && in_array($bk['type'], ['package', 'individual'], true) && empty($bk['service_ids'])) {
    $step = 2;
    $bk['step'] = 2;
}
if ($step >= 4 && in_array($bk['type'], ['package', 'individual'], true) && empty($bk['service_ids'])) {
    $step = 2;
    $bk['step'] = 2;
}
if ($step >= 5 && ($bk['appointment_date'] === '' || $bk['appointment_time'] === '')) {
    $step = 4;
    $bk['step'] = 4;
}
$packageServices = [];
$individualServices = [];
$bookingDoctors = [];
$consultationSpecialties = [];
$consultationDoctorsForSpecialty = [];
$selectedSpecialty = consultationSpecialtyLabel((string) ($bk['consultation_specialty'] ?? ''));
if ($step === 1 || $bk['type'] === 'package') {
    $packageServices = lab_order_package_services(fetchLabBookingPackages($conn));
}
if ($step === 1 || $bk['type'] === 'individual') {
    $individualServices = fetchLabBookingIndividuals($conn);
}
if ($step === 1 || $bk['type'] === 'consultation') {
    $bookingDoctors = consultationDoctorDirectory($conn);
    $consultationSpecialties = consultationSpecialties($bookingDoctors);
    $consultationDoctorsForSpecialty = array_values(array_filter(
        $bookingDoctors,
        static fn (array $doctor): bool => consultationDoctorMatchesSpecialty($doctor, $selectedSpecialty)
    ));
}

$groupedPackages = !empty($packageServices) ? lab_group_services_list($packageServices) : [];
$groupedIndividual = !empty($individualServices) ? lab_group_services_list($individualServices) : [];

$selectedServices = [];
$displayTotal = 0;
if (in_array($bk['type'], ['package', 'individual'], true) && !empty($bk['service_ids'])) {
    $selectedServices = fetchServicesByIds($conn, $bk['service_ids']);
    if (count($selectedServices) !== count($bk['service_ids'])) {
        $selectedServices = [];
        $bk['service_ids'] = [];
        $bk['step'] = 2;
        $step = 2;
    } else {
        foreach ($selectedServices as $s) {
            if (!lab_booking_service_matches_type($s, $bk['type'])) {
                $selectedServices = [];
                $bk['service_ids'] = [];
                $bk['step'] = 2;
                $step = 2;
                break;
            }
        }
    }
    if (!empty($selectedServices)) {
        if (($bk['type'] ?? '') === 'package') {
            $bk['price_channel'] = 'opd';
            $ch = 'opd';
        } else {
            $ch = $bk['price_channel'] === 'home' ? 'home' : 'opd';
        }
        foreach ($selectedServices as $s) {
            $displayTotal += serviceUnitPrice($s, $ch);
        }
    }
}

$calendarSelected = trim((string) ($bk['appointment_date'] ?? ''));
$calendarRequestedMonth = trim($_GET['calendar_month'] ?? '');
$calendarPickerOpen = isset($_GET['calendar_picker']) && $_GET['calendar_picker'] === '1';
$calendarBaseDate = preg_match('/^\d{4}-\d{2}$/', $calendarRequestedMonth) ? ($calendarRequestedMonth . '-01') : ($calendarSelected !== '' ? $calendarSelected : date('Y-m-d'));
try {
    $calendarBase = new DateTime($calendarBaseDate);
} catch (Exception $e) {
    $calendarBase = new DateTime();
}
$calendarMonthStart = (clone $calendarBase)->modify('first day of this month');
$calendarMonthLabel = $calendarMonthStart->format('F Y');
$calendarFirstWeekday = (int) $calendarMonthStart->format('w');
$calendarDaysInMonth = (int) $calendarMonthStart->format('t');
$calendarToday = date('Y-m-d');
$calendarCutoffPassedToday = appointment_date_booking_cutoff_passed($calendarToday);
$calendarMonthEnd = (clone $calendarMonthStart)->modify('first day of next month')->format('Y-m-d');
$calendarPrevMonth = (clone $calendarMonthStart)->modify('-1 month')->format('Y-m');
$calendarNextMonth = (clone $calendarMonthStart)->modify('+1 month')->format('Y-m');
$calendarStartValue = $calendarMonthStart->format('Y-m-d');
$calendarPatientBookedDates = appointment_patient_booked_dates_between(
    $conn,
    (int) ($currentUser['id'] ?? 0),
    $calendarStartValue,
    $calendarMonthEnd
);
$calendarDoctorSlotsByDow = [];
for ($dow = 1; $dow <= 7; $dow++) {
    $calendarDoctorSlotsByDow[$dow] = [];
}
$selectedDoctor = null;
if ($bk['type'] === 'consultation' && !empty($bk['doctor_id'])) {
    $selectedDoctorStmt = $conn->prepare(
        "SELECT id, " . dbUsersNameExpression() . " AS full_name, specialty FROM users
         WHERE id = ? AND role = 'doctor' AND COALESCE(is_active, 1) = 1 LIMIT 1"
    );
    $selectedDoctorId = (int) $bk['doctor_id'];
    $selectedDoctorStmt->bind_param('i', $selectedDoctorId);
    $selectedDoctorStmt->execute();
    $selectedDoctor = $selectedDoctorStmt->get_result()->fetch_assoc() ?: null;
    $selectedDoctorStmt->close();
    if ($selectedDoctor) {
        $selectedDoctor['clinic_hours'] = doctor_format_clinic_hours_lines(
            doctor_fetch_availability_slots($conn, (int) $selectedDoctor['id'])
        );
        $isAllowedConsultationDoctor = false;
        foreach ($bookingDoctors as $doctor) {
            if (
                (int) ($doctor['id'] ?? 0) === (int) $selectedDoctor['id']
                && consultationDoctorMatchesSpecialty($doctor, $selectedSpecialty)
            ) {
                $isAllowedConsultationDoctor = true;
                break;
            }
        }
        if (!$isAllowedConsultationDoctor) {
            $selectedDoctor = null;
            $bk['doctor_id'] = null;
            if ($step >= 4) {
                $step = 3;
                $bk['step'] = 3;
            }
        }
    }
}
$consultationDoctorKeys = array_fill_keys(
    array_map(
        static fn (array $doctor): string => consultationDoctorNameKey((string) $doctor['full_name']),
        $bookingDoctors ?: consultationDoctorDirectory($conn)
    ),
    true
);
$doctorNameSql = dbUsersNameExpression('u');
$doctorSlotSql = "SELECT u.id, {$doctorNameSql} AS full_name, u.specialty, da.day_of_week, da.time_start, da.time_end
    FROM doctor_availability da
    INNER JOIN users u ON u.id = da.user_id
    WHERE u.role = 'doctor' AND COALESCE(u.is_active, 1) = 1
      AND da.time_start < da.time_end";
if ($selectedDoctor) {
    $doctorSlotSql .= ' AND u.id = ' . (int) $selectedDoctor['id'];
}
$doctorSlotSql .= " ORDER BY da.day_of_week, da.time_start, {$doctorNameSql}";
$doctorSlotResult = $conn->query($doctorSlotSql);
if ($doctorSlotResult) {
    while ($slot = $doctorSlotResult->fetch_assoc()) {
        if ($bk['type'] === 'consultation' && empty($consultationDoctorKeys[consultationDoctorNameKey((string) ($slot['full_name'] ?? ''))])) {
            continue;
        }
        $dow = (int) ($slot['day_of_week'] ?? 0);
        if ($dow < 1 || $dow > 7) {
            continue;
        }
        $doctorSlotId = (int) $slot['id'];
        $calendarDoctorSlotsByDow[$dow][$doctorSlotId] = [
            'id' => (int) $slot['id'],
            'doctor' => (string) $slot['full_name'],
            'specialty' => (string) ($slot['specialty'] ?? ''),
            'start' => substr((string) $slot['time_start'], 0, 5),
            'end' => substr((string) $slot['time_end'], 0, 5),
        ];
    }
}
$calendarDoctorIds = [];
foreach ($calendarDoctorSlotsByDow as $dow => $doctorSlots) {
    $calendarDoctorSlotsByDow[$dow] = array_values($doctorSlots);
    foreach ($calendarDoctorSlotsByDow[$dow] as $slot) {
        $calendarDoctorIds[(int) $slot['id']] = true;
    }
}
$calendarDoctorDayCounts = appointment_doctor_daily_counts_between(
    $conn,
    $calendarStartValue,
    $calendarMonthEnd,
    array_keys($calendarDoctorIds)
);
$doctorDailyLimit = appointment_doctor_daily_limit();
$calendarConsultationDayCounts = appointment_consultation_daily_counts_between($conn, $calendarStartValue, $calendarMonthEnd);
$consultationDailyLimit = appointment_consultation_daily_limit();
$calendarLabDayCounts = appointment_lab_daily_counts_between($conn, $calendarStartValue, $calendarMonthEnd);
$labDailyLimit = appointment_lab_daily_limit();
$calendarUltrasoundDayCounts = appointment_ultrasound_daily_counts_between($conn, $calendarStartValue, $calendarMonthEnd);
$ultrasoundDailyLimit = appointment_ultrasound_daily_limit();
$conn->close();

$pageTitle = "Book Appointment | Globalife Medical Laboratory & Polyclinic";
$additionalStyles = '
    body { background: linear-gradient(135deg, #f0f7fa 0%, #e8f4f8 100%); min-height: 100vh; }
    .container { max-width: 1320px; }
    .booking-container { max-width: 720px; margin: 40px auto; padding: 40px; background: #fff; border-radius: 20px; box-shadow: 0 10px 40px rgba(0,0,0,0.1); }
    .booking-container.book-wide { max-width: 1240px; }
    @media (min-width: 761px) {
        .container { width: 100%; max-width: none; padding-left: 24px; padding-right: 24px; box-sizing: border-box; }
        .booking-container, .booking-container.book-wide { width: 100%; max-width: none; margin-left: 0; margin-right: 0; box-sizing: border-box; }
    }
    .booking-header { text-align: center; margin-bottom: 28px; }
    .booking-header h2 { color: #0077b6; font-size: 2rem; margin-bottom: 8px; }
    .choice-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 16px; margin-top: 20px; }
    @media (max-width: 980px) { .choice-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 600px) { .choice-grid { grid-template-columns: 1fr; } }
    .choice-card { border: 2px solid #e0e0e0; border-radius: 16px; padding: 28px; text-align: center; cursor: pointer; transition: all 0.2s; background: #fafafa; }
    .choice-card:hover { border-color: #0077b6; box-shadow: 0 6px 20px rgba(0,119,182,0.15); }
    .choice-card h3 { margin: 0 0 10px; color: #023e8a; font-size: 1.25rem; }
    .choice-card p { margin: 0; color: #666; font-size: 0.95rem; }
    .progressive-booking-form { max-width: none; }
    .progressive-top-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 18px; }
    .progressive-schedule-grid { display: grid; grid-template-columns: 1fr; gap: 18px; }
    .progressive-type-grid { max-width: 560px; }
    .progressive-fields { margin-top: 4px; }
    .progressive-panel { display: none; scroll-margin: 28px 0; padding: 18px; border: 1px solid #d8e8f2; border-radius: 14px; background: #fbfdff; }
    .progressive-panel.is-active { display: block; }
    .progressive-panel:focus { outline: 3px solid rgba(8,120,181,.2); outline-offset: 3px; }
    .progressive-panel h3 { margin: 0 0 5px; color: #073b4c; font-size: 1.08rem; }
    .progressive-panel > p { margin: 0 0 14px; color: #607784; font-size: .9rem; line-height: 1.45; }
    .progressive-panel .form-group:last-child { margin-bottom: 0; }
    .progressive-search-row { display: grid; grid-template-columns: minmax(0, 1.5fr) minmax(180px, .8fr); gap: 12px; margin-bottom: 14px; }
    .progressive-service-list { display: grid; gap: 8px; max-height: 300px; overflow-y: auto; padding: 4px; border: 1px solid #e1edf4; border-radius: 11px; background: #fff; }
    .progressive-service-row { position: relative; display: grid; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; gap: 10px; padding: 11px 12px; border: 1px solid #e3edf4; border-radius: 10px; background: #fff; }
    .progressive-service-row.is-hidden { display: none; }
    .progressive-service-row > input[type="radio"], .progressive-service-row > input[type="checkbox"] { width: 19px; height: 19px; margin: 0; accent-color: #0878b5; cursor: pointer; }
    .progressive-service-row > input[type="radio"]:focus-visible, .progressive-service-row > input[type="checkbox"]:focus-visible { outline: 3px solid rgba(8,120,181,.2); outline-offset: 2px; }
    .progressive-service-row > input[type="radio"]:disabled, .progressive-service-row > input[type="checkbox"]:disabled { opacity: .45; cursor: not-allowed; }
    .progressive-service-row label { min-width: 0; cursor: pointer; }
    .progressive-service-row label strong { display: block; color: #073b4c; line-height: 1.3; overflow-wrap: anywhere; }
    .progressive-service-row label small { display: block; margin-top: 3px; color: #6a7e92; line-height: 1.35; }
    .progressive-service-row .price-tag { white-space: nowrap; }
    .progressive-service-actions { display: inline-flex; align-items: center; justify-content: flex-end; gap: 10px; white-space: nowrap; }
    .progressive-selection-summary { margin-top: 12px; padding: 13px 15px; border: 1px solid #d8e8f2; border-left: 4px solid #55b7dc; border-radius: 11px; background: #fff; color: #173b5b; }
    #progressivePackageSummary { border-color: #d8c7f1; border-left-color: #7c4dba; background: #f7f0ff; }
    #progressivePackageSummary .progressive-selection-header strong, #progressivePackageSummary .progressive-selection-total strong { color: #63399b; }
    #progressivePackageSummary .progressive-selection-total { border-top-color: #dfd1f2; }
    #progressiveIndividualSummary { border-color: #b7e4c7; border-left-color: #2f9b62; background: #effaf3; }
    #progressiveIndividualSummary .progressive-selection-header strong, #progressiveIndividualSummary .progressive-selection-total strong { color: #197044; }
    #progressiveIndividualSummary .progressive-selected-item { border-color: #c8ead4; background: #f8fffa; }
    #progressiveIndividualSummary .progressive-selection-total { border-top-color: #bfe5cb; }
    .progressive-selection-summary[hidden] { display: none; }
    .progressive-selection-header { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 8px; }
    .progressive-selection-header strong { color: #173b5b; font-size: .9rem; }
    .progressive-selection-count { color: #607784; font-size: .78rem; font-weight: 800; }
    .progressive-selected-items { display: grid; gap: 6px; }
    .progressive-selected-item { display: grid; grid-template-columns: minmax(0, 1fr) auto auto; align-items: center; gap: 12px; padding: 8px 10px; border: 1px solid #d8eaf3; border-radius: 8px; background: #fbfdff; font-size: .86rem; }
    .progressive-selected-item span:first-child { min-width: 0; overflow-wrap: anywhere; }
    .progressive-selected-item strong { color: #0878b5; white-space: nowrap; text-align: right; }
    .progressive-selected-remove { border: 0; background: transparent; color: #c1121f; font: inherit; font-size: .76rem; font-weight: 900; cursor: pointer; }
    .progressive-selection-total { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-top: 10px; padding-top: 10px; border-top: 1px solid #cfe7f2; color: #173b5b; font-size: .9rem; }
    .progressive-selection-total strong { color: #0878b5; font-size: 1.05rem; }
    .progressive-service-empty { padding: 18px; color: #607784; text-align: center; }
    .progressive-schedule { display: none; margin-top: 18px; padding-top: 18px; border-top: 1px solid #e3edf4; }
    .progressive-schedule.is-active { display: block; }
    .progressive-schedule-note { margin: -8px 0 14px; color: #607784; font-size: .86rem; line-height: 1.4; }
    .progressive-date-picker { position: relative; min-height: 52px; }
    .progressive-date-trigger { position: relative; z-index: 2; display: flex; align-items: center; justify-content: space-between; gap: 14px; width: 100%; min-height: 64px; padding: 10px 14px; border: 2px solid #55b7dc; border-radius: 12px; background: #f5fcff; color: #173b5b; font: inherit; text-align: left; cursor: pointer; box-shadow: 0 5px 14px rgba(8,120,181,.12); transition: border-color .18s ease, background-color .18s ease, box-shadow .18s ease, transform .18s ease; }
    .progressive-date-trigger:hover { border-color: #0878b5; background: #eef9fe; box-shadow: 0 8px 18px rgba(8,120,181,.18); transform: translateY(-1px); }
    .progressive-date-trigger:disabled { cursor: not-allowed; opacity: .65; transform: none; box-shadow: none; }
    .progressive-date-trigger:focus-visible { outline: 3px solid rgba(8,120,181,.22); outline-offset: 2px; }
    .progressive-date-trigger-content { display: flex; align-items: center; min-width: 0; gap: 10px; }
    .progressive-date-trigger svg { width: 25px; height: 25px; flex: 0 0 25px; fill: none; stroke: #0878b5; stroke-width: 2.2; stroke-linecap: round; stroke-linejoin: round; }
    .progressive-date-trigger-label { display: grid; gap: 2px; min-width: 0; }
    .progressive-date-trigger-label strong { color: #173b5b; font-size: 1rem; font-weight: 700; line-height: 1.25; }
    .progressive-date-trigger-label small { color: #0878b5; font-size: .72rem; font-weight: 800; line-height: 1.2; }
    .progressive-date-trigger.has-value .progressive-date-trigger-label small { color: #16865b; }
    .progressive-date-picker input[type="date"] { position: absolute; width: 1px; height: 1px; opacity: 0; pointer-events: none; }
    .progressive-calendar-modal { position: fixed; inset: 0; z-index: 6500; display: none; align-items: center; justify-content: center; padding: 18px; background: rgba(3,37,56,.56); backdrop-filter: blur(5px); -webkit-backdrop-filter: blur(5px); }
    .progressive-calendar-modal.is-open { display: flex; }
    body.modal-open { overflow: hidden; }
    .progressive-calendar-dialog { display: flex; flex-direction: column; width: min(100%, 520px); max-height: calc(100vh - 36px); overflow: hidden; border: 1px solid #c9e2ef; border-radius: 18px; background: #fff; box-shadow: 0 24px 70px rgba(4,35,52,.3); }
    .progressive-calendar-head { display: flex; align-items: center; justify-content: space-between; gap: 14px; padding: 16px 18px; border-bottom: 1px solid #d8eaf3; background: linear-gradient(135deg,#f7fdff,#e8f7ff); color: #073b4c; }
    .progressive-calendar-head strong { font-size: 1.08rem; }
    .progressive-calendar-close { flex: 0 0 34px; width: 34px; height: 34px; border: 0; border-radius: 50%; background: #fff; color: #0878b5; font-size: 1.35rem; line-height: 1; cursor: pointer; box-shadow: 0 4px 12px rgba(20,79,123,.12); }
    .progressive-calendar-body { min-height: 0; overflow: auto; flex: 1 1 auto; padding: 16px; }
    .progressive-calendar-month { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 12px; }
    .progressive-calendar-month strong { color: #0f1f35; font-size: 1.05rem; }
    .progressive-calendar-nav { width: 36px; height: 36px; border: 1px solid #c9e2ef; border-radius: 9px; background: #fff; color: #0878b5; font-size: 1.35rem; line-height: 1; cursor: pointer; }
    .progressive-calendar-nav:disabled { opacity: .4; cursor: not-allowed; }
    .progressive-calendar-selection { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin: 0 0 14px; padding: 10px 12px; border: 1px solid #d8e8f2; border-radius: 10px; background: #f8fcff; color: #607784; font-size: .78rem; }
    .progressive-calendar-selection strong { display: block; margin-top: 2px; color: #0f1f35; font-size: .88rem; }
    .progressive-calendar-selection span:last-child { color: #16865b; font-weight: 900; text-align: right; }
    .progressive-calendar-weekdays, .progressive-calendar-grid { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 5px; }
    .progressive-calendar-weekdays { margin-bottom: 5px; color: #607784; font-size: .72rem; font-weight: 900; text-align: center; }
    .progressive-calendar-grid button, .progressive-calendar-empty { min-height: 44px; border-radius: 9px; }
    .progressive-calendar-grid button { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 2px; border: 1px solid #d8e8f2; background: #fff; color: #173b5b; font: inherit; font-weight: 800; cursor: pointer; }
    .progressive-calendar-grid button small { color: #607784; font-size: .58rem; font-weight: 700; line-height: 1.1; white-space: nowrap; }
    .progressive-calendar-grid button.is-open small { color: #16865b; }
    .progressive-calendar-grid button.is-full small { color: #a36a12; }
    .progressive-calendar-grid button.is-closed small { color: #9aa8b2; }
    .progressive-calendar-grid button:hover, .progressive-calendar-grid button:focus-visible { border-color: #0878b5; background: #eef8fd; outline: none; }
    .progressive-calendar-grid button.is-today { box-shadow: inset 0 0 0 2px #77c7e5; }
    .progressive-calendar-grid button.is-patient-booked { border-color: #f2c58b; background: #fff4e3; color: #8b5a16; cursor: pointer; }
    .progressive-calendar-grid button.is-patient-booked small { color: #a36a12; }
    .progressive-calendar-grid button.is-patient-booked:hover, .progressive-calendar-grid button.is-patient-booked:focus-visible { border-color: #d99a43; background: #ffebc9; outline: none; }
    .progressive-calendar-grid button.is-selected { border-color: #0878b5; background: #0878b5; color: #fff; }
    .progressive-calendar-grid button:disabled { border-color: #edf2f5; background: #f7fafb; color: #9aa8b2; cursor: not-allowed; }
    .progressive-calendar-grid button.is-selected small { color: #dff6ff; }
    .progressive-calendar-help { margin: 12px 0 0; color: #607784; font-size: .83rem; line-height: 1.4; }
    .progressive-calendar-warning { margin: 12px 0 0; padding: 10px 12px; border: 1px solid #f2c58b; border-radius: 9px; background: #fff4e3; color: #8b5a16; font-size: .83rem; font-weight: 800; line-height: 1.4; }
    .progressive-calendar-warning[hidden] { display: none; }
    .progressive-calendar-actions { display: flex; flex: 0 0 auto; justify-content: flex-end; gap: 10px; padding: 12px 16px 16px; border-top: 1px solid #d8eaf3; background: #fff; }
    .progressive-calendar-cancel, .progressive-calendar-confirm { min-height: 42px; padding: 0 18px; border-radius: 9px; font: inherit; font-weight: 900; cursor: pointer; }
    .progressive-calendar-cancel { border: 1px solid #c9dce8; background: #fff; color: #44647a; }
    .progressive-calendar-confirm { border: 0; background: #0878b5; color: #fff; box-shadow: 0 6px 14px rgba(8,120,181,.18); }
    .progressive-calendar-confirm:disabled { background: #b8cad8; cursor: not-allowed; box-shadow: none; }
    @media (min-width: 761px) {
        .progressive-calendar-dialog { width: min(100%, 760px); }
        .progressive-calendar-head { padding: 20px 24px; }
        .progressive-calendar-head strong { font-size: 1.25rem; }
        .progressive-calendar-body { padding: 22px 24px; }
        .progressive-calendar-month { margin-bottom: 16px; }
        .progressive-calendar-month strong { font-size: 1.3rem; }
        .progressive-calendar-nav { width: 44px; height: 44px; font-size: 1.55rem; }
        .progressive-calendar-weekdays, .progressive-calendar-grid { gap: 8px; }
        .progressive-calendar-weekdays { font-size: .82rem; }
        .progressive-calendar-grid button, .progressive-calendar-empty { min-height: 68px; }
        .progressive-calendar-grid button { font-size: 1.05rem; }
        .progressive-calendar-grid button small { font-size: .68rem; }
        .progressive-calendar-selection { padding: 13px 15px; font-size: .86rem; }
        .progressive-calendar-selection strong { font-size: 1rem; }
        .progressive-calendar-help { font-size: .92rem; }
        .progressive-calendar-actions { padding: 16px 24px 20px; }
    }
    @media (max-width: 760px) {
        .progressive-calendar-grid button { min-width: 0; padding: 4px 2px; }
        .progressive-calendar-grid button small { max-width: 100%; font-size: .52rem; line-height: 1.05; white-space: normal; overflow-wrap: anywhere; text-align: center; }
    }
    .progressive-form-error { display: none; margin: 0 0 16px; padding: 11px 13px; border-left: 4px solid #c1121f; border-radius: 8px; background: #fff0f0; color: #a30e19; }
    .progressive-form-error.is-visible { display: block; }
    .progressive-actions { display: flex; justify-content: flex-end; align-items: center; gap: 10px; margin-top: 18px; padding-top: 18px; border-top: 1px solid #e3edf4; }
    .progressive-actions .btn-primary { width: auto; min-width: 220px; margin-top: 0; }
    .progressive-actions .btn-secondary { margin-right: 0; }
    .svc-toolbar { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; margin-bottom: 16px; }
    .svc-toolbar label { font-weight: 600; font-size: 0.9rem; display: block; margin-bottom: 4px; }
    .svc-toolbar input, .svc-toolbar select { padding: 10px 12px; border: 2px solid #e0e0e0; border-radius: 10px; font-size: 1rem; min-width: 200px; box-sizing: border-box; }
    .svc-summary { background: linear-gradient(135deg, #e3f2fd, #f0f7fa); border: 1px solid #90caf9; border-radius: 12px; padding: 14px 16px; margin-bottom: 16px; font-size: 0.95rem; }
    .svc-summary strong { color: #023e8a; }
    .cat-block { margin-bottom: 18px; }
    .cat-heading { font-size: 1.05rem; font-weight: 700; color: #023e8a; margin: 0 0 10px; padding: 8px 0; border-bottom: 2px solid #caf0f8; }
    .service-list { max-height: 520px; overflow-y: auto; border: 1px solid #e8e8e8; border-radius: 12px; padding: 12px; }
    .service-row { display: flex; gap: 10px; align-items: flex-start; padding: 10px; border-radius: 8px; margin-bottom: 6px; }
    .service-row:hover { background: #f5fbff; }
    .service-row.hidden { display: none !important; }
    .service-row label { flex: 1; cursor: pointer; min-width: 0; }
    .price-cols { display: flex; gap: 12px; flex-shrink: 0; font-size: 0.85rem; color: #555; }
    .price-cols span { min-width: 72px; text-align: right; }
    .price-tag { color: #0077b6; font-weight: 700; white-space: nowrap; }
    .consultation-fee-note { white-space: normal; overflow-wrap: anywhere; }
    .form-group { margin-bottom: 18px; }
    .form-group label { display: block; margin-bottom: 6px; font-weight: 600; color: #333; }
    .form-group input, .form-group select { width: 100%; padding: 12px; border: 2px solid #e0e0e0; border-radius: 10px; font-size: 1rem; box-sizing: border-box; }
    .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }
    @media (max-width: 600px) { .form-row { grid-template-columns: 1fr; } }
    .schedule-hero { display: flex; align-items: center; gap: 18px; padding: 20px 24px; margin-bottom: 22px; border: 1px solid #b9daf4; border-radius: 12px; background: linear-gradient(90deg, #f7fcff 0%, #fafdff 58%, #eef9ff 100%); color: #10233f; }
    .schedule-hero-icon, .selected-date-icon { position: relative; display: inline-grid; place-items: center; width: 64px; height: 64px; flex: 0 0 64px; border-radius: 14px; background: #f3faff; border: 1px solid #d8e9f6; color: #0572d4; box-shadow: 0 10px 22px rgba(13, 102, 184, .09); font-size: 0; }
    .schedule-hero-icon::before, .selected-date-icon::before { content: ""; width: 29px; height: 26px; border: 3px solid currentColor; border-radius: 6px; box-sizing: border-box; }
    .schedule-hero-icon::after, .selected-date-icon::after { content: ""; position: absolute; width: 28px; height: 3px; top: 24px; border-radius: 999px; background: currentColor; box-shadow: -7px -7px 0 -1px currentColor, 7px -7px 0 -1px currentColor; }
    .schedule-hero strong { display: block; margin-bottom: 8px; color: #086bd8; font-size: 1.45rem; font-weight: 900; }
    .schedule-hero p { margin: 0; color: #50647a; font-size: .98rem; font-weight: 500; }
    .schedule-card { border: 1px solid #d8e8f2; border-radius: 18px; background: #fff; padding: 0; margin-bottom: 16px; overflow: hidden; box-shadow: 0 16px 34px rgba(20,79,123,.08); }
    .schedule-layout { display: block; }
    .schedule-controls { display: block; }
    .schedule-note { display: none; }
    .booking-calendar-panel { border: 1px solid #d8e8f2; border-radius: 18px; background: #fff; padding: 18px; margin: 0 0 18px; box-shadow: 0 10px 24px rgba(20,79,123,.06); }
    .booking-calendar-panel .schedule-layout { grid-template-columns: 1fr; }
    .calendar-actions { display: flex; justify-content: flex-end; align-items: center; gap: 14px; margin-top: 14px; }
    .calendar-actions .btn-primary { width: auto; min-width: 230px; margin-top: 0; padding: 13px 28px; }
    .calendar-actions .btn-primary:disabled { opacity: .48; cursor: not-allowed; background: #b8cad8; box-shadow: none; }
    .selected-date-card { display: flex; align-items: center; gap: 14px; padding: 14px 18px; border: 1px solid #d2e5f2; border-radius: 10px; background: #fff; min-height: 72px; }
    .selected-date-icon { width: 48px; height: 48px; flex-basis: 48px; border-radius: 12px; font-size: 1.45rem; }
    .selected-date-copy { min-width: 0; display: flex; align-items: center; flex-wrap: wrap; gap: 8px 12px; }
    .selected-date-copy > span:first-child { flex-basis: 100%; color: #086bd8; font-size: .98rem; font-weight: 900; }
    .selected-date-card strong { display: inline-flex; align-items: center; color: #0f1f35; font-size: .88rem; font-weight: 800; }
    .selected-date-pill { display: inline-flex; align-items: center; min-height: 24px; padding: 2px 12px; border-radius: 999px; background: #dff6e9; color: #137342; border: 1px solid #bfe9d0; font-size: .76rem; font-weight: 900; }
    .selected-date-slots { display: inline-flex; color: #45566c; font-size: .86rem; font-weight: 700; }
    .selected-date-card.is-invalid { border-color:#c9303e; box-shadow:0 0 0 3px rgba(201,48,62,.1); }
    .mobile-date-picker-trigger, .mobile-calendar-modal { display: none; }
    @media (min-width: 761px) {
        .mobile-date-picker-trigger { display:flex; align-items:center; justify-content:space-between; gap:16px; width:100%; min-height:76px; padding:16px 20px; border:1px solid #b9d9ea; border-radius:14px; background:#f8fcff; color:#0b4f80; font:inherit; text-align:left; cursor:pointer; box-shadow:0 8px 18px rgba(20,79,123,.06); }
        .mobile-date-picker-trigger:hover { border-color:#73b9da; background:#f3fbff; }
        .mobile-date-picker-trigger:focus-visible { outline:3px solid rgba(15,124,194,.24); outline-offset:2px; }
        .mobile-date-picker-copy { min-width:0; display:grid; gap:4px; }
        .mobile-date-picker-copy small { color:#60727d; font-size:.78rem; font-weight:800; text-transform:uppercase; letter-spacing:.04em; }
        .mobile-date-picker-copy strong { overflow-wrap:anywhere; font-size:1rem; line-height:1.3; }
        .mobile-date-picker-action { flex:0 0 auto; padding:10px 14px; border-radius:9px; background:#e5f5fb; color:#006b9f; font-size:.86rem; font-weight:900; }
        .mobile-calendar-modal { position:fixed; inset:0; z-index:6500; align-items:center; justify-content:center; padding:24px; background:rgba(3,37,56,.56); backdrop-filter:blur(5px); -webkit-backdrop-filter:blur(5px); }
        .mobile-calendar-modal.is-open { display:flex; }
        .mobile-calendar-dialog { display:flex; flex-direction:column; width:min(100%, 980px); max-height:90vh; overflow:hidden; border:1px solid #c9e2ef; border-radius:20px; background:#fff; box-shadow:0 24px 70px rgba(4,35,52,.3); }
        .mobile-calendar-dialog-head { display:flex; align-items:center; justify-content:space-between; gap:16px; padding:18px 24px; border-bottom:1px solid #d8eaf3; background:linear-gradient(135deg,#f7fdff,#e8f7ff); color:#073b4c; }
        .mobile-calendar-dialog-head strong { font-size:1.2rem; }
        .mobile-calendar-close { flex:0 0 38px; width:38px; height:38px; border:0; border-radius:50%; background:#fff; color:#0878b5; font-size:1.45rem; line-height:1; cursor:pointer; box-shadow:0 4px 12px rgba(20,79,123,.12); }
        .mobile-calendar-close:hover, .mobile-calendar-close:focus-visible { background:#e5f5fb; }
        .mobile-calendar-dialog-body { min-height:0; overflow:auto; padding:12px; }
        .mobile-calendar-dialog .mini-calendar { overflow:visible; }
        .mobile-calendar-dialog-actions { flex:0 0 auto; padding:12px 24px 18px; border-top:1px solid #d8eaf3; background:#fff; }
        .mobile-calendar-confirm { display:block; width:min(100%, 320px); min-height:46px; margin:0 auto; border:0; border-radius:10px; background:#0878b5; color:#fff; font:inherit; font-size:.95rem; font-weight:900; cursor:pointer; box-shadow:0 6px 14px rgba(8,120,181,.18); }
        .mobile-calendar-confirm:hover, .mobile-calendar-confirm:focus-visible { background:#056696; }
        .mobile-calendar-confirm:disabled { background:#b8cad8; color:#f7fbfd; cursor:not-allowed; box-shadow:none; }
    }
    .mini-calendar { border: 0; border-radius: 0; background: #fff; overflow: hidden; box-shadow: none; }
    .mini-calendar-head { display: grid; grid-template-columns: minmax(360px, 1fr) minmax(360px, .9fr); align-items: center; gap: 24px; padding: 22px 28px 14px; background: #fff; color: #073b4c; border-bottom: 1px solid #d8e8f2; }
    .mini-calendar-title { display: grid; grid-template-columns: 42px 1fr 42px; align-items: center; gap: 18px; padding-right: 4px; }
    .mini-calendar-title strong { color: #0f1f35; font-size: 1.45rem; font-weight: 900; }
    .calendar-nav { display: inline-flex; align-items: center; justify-content: center; width: 42px; height: 42px; border-radius: 10px; border: 1px solid #d8e8f2; color: #0572d4; text-decoration: none; font-size: 1.25rem; font-weight: 900; background: #fff; }
    .calendar-nav:hover { background: #eef7ff; }
    .cal-grid { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 0; padding: 0; background: #dcebf3; border-top: 0; }
    .cal-dow { background: #f7fbfd; color: #526176; font-size: .78rem; font-weight: 900; text-align: center; text-transform: uppercase; padding: 13px 4px; }
    .cal-empty { min-height: 118px; background: #fff; border-top: 1px solid #d8e8f2; }
    .cal-day { min-height: 118px; border: 0; border-top: 1px solid #d8e8f2; background: #fff; color: #0f1f35; font-family: inherit; font-size: .9rem; font-weight: 900; cursor: pointer; display: flex; flex-direction: column; align-items: flex-start; justify-content: flex-start; gap: 8px; padding: 16px 18px; text-align: left; position: relative; }
    .cal-date-number { display: inline-flex; align-items: center; justify-content: center; min-width: 24px; height: 24px; border-radius: 50%; font-size: 1rem; font-weight: 900; }
    .calendar-events { display: grid; gap: 5px; }
    .cal-day small { display: block; max-width: 100%; min-height: 20px; padding: 0; border-radius: 0; font-weight: 800; line-height: 1.25; white-space: normal; overflow: visible; text-overflow: clip; }
    .doctor-event { background:#e8f8f4; color:#073f38; border:1px solid #a9ddd1; border-left:4px solid #159a83; box-shadow:0 2px 5px rgba(21,154,131,.08); }
    .doctor-event.is-full { background:#fff8ec; color:#8a5b12; border-color:#f0d6a8; border-left-color:#d99b2b; }
    .doctor-event.is-full .availability-label,.doctor-event.is-full .availability-doctor,.doctor-event.is-full .availability-count { color:#8a5b12; }
    .clinic-hours-event { display:none !important; }
    .clinic-hours-event span { display:block; }
    .clinic-hours-event .clinic-hours-label { font-size:.54rem; color:#287d70; font-weight:900; text-transform:uppercase; }
    .clinic-closed-event { display:inline-flex !important; align-items:center; width:auto; min-height:24px; padding:2px 11px !important; border-radius:999px !important; background:#eef2f5; color:#657584; border:1px solid #d7e0e7; font-size:.76rem; font-weight:900; }
    .availability-label { display:block; color:#137e6c; font-size:.52rem; font-weight:900; letter-spacing:.02em; text-transform:uppercase; }
    .availability-doctor { display:block; color:#073f38; font-size:.67rem; font-weight:900; line-height:1.18; }
    .availability-count { display:block; margin-top:3px; color:#356b61; font-size:.58rem; font-weight:900; }
    .capacity-event { background:transparent; color:#0f2942; border:0; }
    .capacity-event strong, .capacity-event span { display:block; }
    .capacity-event strong { display:inline-flex; min-height:24px; align-items:center; padding:2px 14px; border-radius:999px; background:#dff6e9; border:1px solid #bfe9d0; color:#137342; font-size:.76rem; font-weight:900; }
    .capacity-event span { margin-top:7px; font-size:.82rem; color:#283a52; font-weight:800; }
    .capacity-event.is-full strong { background:#fff0d2; color:#8a5b12; border-color:#f0d6a8; }
    .more-event { background:#f0faf7; color:#137e6c; border:1px solid #c6e8df; }
    .cal-day.is-clinic-open { background:#fff; }
    .cal-day.has-doctor { background:#fff; box-shadow:none; }
    .cal-day.has-doctor .cal-date-number { color:#0f1f35; background:transparent; }
    .cal-day:hover { background: #f8fcff; outline: 2px solid #8ec7e2; outline-offset: -2px; }
    .cal-day.calendar-readonly { cursor: default; }
    .cal-day.calendar-readonly:hover { background:#fbfdff; outline:none; }
    .cal-day.calendar-readonly.has-doctor:hover { background:#f6fcfa; }
    .cal-day.calendar-readonly.is-past:hover { background: #f7fafc; }
    .cal-day.is-today .cal-date-number { background: #eaf7ff; color: #0b65a0; }
    .cal-day.is-selected { background:#f3fbff; outline:1px solid #a7d1f5; outline-offset:-1px; box-shadow:inset 0 0 0 1px #d5ecff; }
    .cal-day.is-selected .cal-date-number { background: transparent; color: #0572d4; }
    .cal-day.is-fully-booked { background:#fffaf2; box-shadow:inset 0 3px 0 #d99b2b; }
    .cal-day.is-fully-booked .cal-date-number { background:#fff0d2; color:#8a5b12; }
    .cal-day.is-patient-booked { background:#fff4e3; box-shadow:inset 0 3px 0 #d99a43; color:#8b5a16; }
    .cal-day.is-patient-booked .cal-date-number { background:#ffebc9; color:#8b5a16; }
    .cal-day.is-patient-booked:hover { background:#ffebc9; outline:2px solid #d99a43; outline-offset:-2px; }
    .cal-day.is-unavailable { background:#f8fafb; box-shadow:none; }
    .cal-day.is-unavailable .cal-date-number,
    .cal-day.is-closed .cal-date-number { background:transparent; color:#8290a2; }
    .cal-day:disabled { cursor:not-allowed; color:#8a99a3; background:#f8fafb; box-shadow:none; }
    .cal-day:disabled small { opacity: .82; }
    .cal-day.is-closed { background:#f8fafb; }
    .calendar-booked-warning { margin: 12px 0 0; padding: 10px 12px; border: 1px solid #f2c58b; border-radius: 9px; background: #fff4e3; color: #8b5a16; font-size: .83rem; font-weight: 800; line-height: 1.4; }
    .calendar-booked-warning[hidden] { display: none; }
    @media (max-width: 980px) { .mini-calendar-head { grid-template-columns:1fr; gap:14px; } }
    @media (max-width: 760px) {
        .booking-container { margin: 22px auto; padding: 24px 14px 148px; }
        .booking-calendar-panel { padding: 12px; }
        .progressive-calendar-modal { padding: 10px; }
        .progressive-calendar-dialog { max-height: 94vh; border-radius: 15px; }
        .progressive-calendar-head { padding: 13px 14px; }
        .progressive-calendar-head strong { font-size: .98rem; }
        .progressive-calendar-body { padding: 12px 10px; }
        .progressive-calendar-weekdays, .progressive-calendar-grid { gap: 3px; }
        .progressive-calendar-grid button, .progressive-calendar-empty { min-height: 42px; }
        .progressive-calendar-actions { padding: 10px; }
        .progressive-calendar-cancel, .progressive-calendar-confirm { flex: 1; padding: 0 10px; }
        .progressive-date-trigger { min-height: 60px; padding: 9px 11px; }
        .progressive-date-trigger-label strong { font-size: .92rem; }
        .progressive-date-trigger-label small { font-size: .66rem; }
        .schedule-hero { align-items:flex-start; padding:16px; }
        .schedule-hero-icon { width:52px; height:52px; flex-basis:52px; }
        .mobile-date-picker-trigger { display:flex; align-items:center; justify-content:space-between; gap:12px; width:100%; min-height:66px; padding:12px 14px; border:1px solid #b9d9ea; border-radius:12px; background:#f8fcff; color:#0b4f80; font:inherit; text-align:left; cursor:pointer; box-shadow:0 6px 16px rgba(20,79,123,.06); }
        .mobile-date-picker-trigger:focus-visible { outline:3px solid rgba(15,124,194,.24); outline-offset:2px; }
        .mobile-date-picker-copy { min-width:0; display:grid; gap:3px; }
        .mobile-date-picker-copy small { color:#60727d; font-size:.72rem; font-weight:800; text-transform:uppercase; letter-spacing:.04em; }
        .mobile-date-picker-copy strong { overflow-wrap:anywhere; font-size:.94rem; line-height:1.25; }
        .mobile-date-picker-action { flex:0 0 auto; padding:8px 10px; border-radius:8px; background:#e5f5fb; color:#006b9f; font-size:.78rem; font-weight:900; }
        .mobile-calendar-modal { position:fixed; inset:0; z-index:6500; align-items:center; justify-content:center; padding:12px; background:rgba(3,37,56,.56); backdrop-filter:blur(5px); -webkit-backdrop-filter:blur(5px); }
        .mobile-calendar-modal.is-open { display:flex; }
        .mobile-calendar-dialog { display:flex; flex-direction:column; width:min(100%, 640px); max-height:92vh; overflow:hidden; border:1px solid #c9e2ef; border-radius:18px; background:#fff; box-shadow:0 24px 70px rgba(4,35,52,.3); }
        .mobile-calendar-dialog-head { display:flex; align-items:center; justify-content:space-between; gap:12px; padding:14px 16px; border-bottom:1px solid #d8eaf3; background:linear-gradient(135deg,#f7fdff,#e8f7ff); color:#073b4c; }
        .mobile-calendar-dialog-head strong { font-size:1rem; }
        .mobile-calendar-close { flex:0 0 34px; width:34px; height:34px; border:0; border-radius:50%; background:#fff; color:#0878b5; font-size:1.35rem; line-height:1; cursor:pointer; box-shadow:0 4px 12px rgba(20,79,123,.12); }
        .mobile-calendar-close:hover, .mobile-calendar-close:focus-visible { background:#e5f5fb; }
        .mobile-calendar-dialog-body { min-height:0; overflow:auto; padding:8px; }
        .mobile-calendar-dialog .mini-calendar { overflow:visible; }
        .mobile-calendar-dialog-actions { flex:0 0 auto; padding:10px 12px 12px; border-top:1px solid #d8eaf3; background:#fff; }
        .mobile-calendar-confirm { display:block; width:100%; min-height:44px; border:0; border-radius:10px; background:#0878b5; color:#fff; font:inherit; font-size:.9rem; font-weight:900; cursor:pointer; box-shadow:0 6px 14px rgba(8,120,181,.18); }
        .mobile-calendar-confirm:hover, .mobile-calendar-confirm:focus-visible { background:#056696; }
        .mobile-calendar-confirm:disabled { background:#b8cad8; color:#f7fbfd; cursor:not-allowed; box-shadow:none; }
        .mini-calendar-head { padding: 12px 10px 10px; gap: 10px; }
        .mini-calendar-title { grid-template-columns: 36px minmax(0, 1fr) 36px; gap: 6px; padding-right: 0; }
        .mini-calendar-title strong { min-width: 0; text-align: center; font-size: 1.05rem; overflow-wrap: anywhere; }
        .mobile-calendar-dialog .selected-date-card { min-height: 64px; gap: 10px; padding: 9px 12px; border-radius: 10px; }
        .mobile-calendar-dialog .selected-date-icon { width: 40px; height: 40px; flex-basis: 40px; border-radius: 10px; }
        .mobile-calendar-dialog .selected-date-icon::before { width: 24px; height: 21px; border-width: 2px; }
        .mobile-calendar-dialog .selected-date-icon::after { width: 23px; height: 2px; top: 19px; box-shadow: -6px -6px 0 -1px currentColor, 6px -6px 0 -1px currentColor; }
        .mobile-calendar-dialog .selected-date-copy { gap: 4px 8px; }
        .mobile-calendar-dialog .selected-date-copy > span:first-child { font-size: .8rem; }
        .mobile-calendar-dialog .selected-date-card strong { font-size: .78rem; }
        .mobile-calendar-dialog .selected-date-pill { min-height: 20px; padding: 1px 8px; font-size: .66rem; }
        .mobile-calendar-dialog .selected-date-slots { font-size: .7rem; }
        .mobile-calendar-dialog .cal-grid { grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 1px; padding: 6px; background: #dcebf3; }
        .mobile-calendar-dialog .cal-dow { display:block; padding: 7px 1px; font-size: .58rem; }
        .mobile-calendar-dialog .cal-empty { display:block; min-height: 52px; background:#fff; border-top:1px solid #d8e8f2; }
        .mobile-calendar-dialog .cal-day { min-width: 0; min-height: 52px; height: 52px; border: 0; border-top: 1px solid #d8e8f2; border-radius: 0; padding: 5px 2px; gap: 2px; align-items: center; justify-content: flex-start; box-shadow: none; text-align: center; }
        .mobile-calendar-dialog .cal-date-number { min-width: 26px; height: 26px; font-size: .84rem; }
        .mobile-calendar-dialog .calendar-events { display: none; }
        .mobile-calendar-dialog .cal-day::after { content: ""; width: 5px; height: 5px; flex: 0 0 5px; border-radius: 50%; background: #a8b7c4; }
        .mobile-calendar-dialog .cal-day.is-clinic-open::after,
        .mobile-calendar-dialog .cal-day.has-doctor::after { background: #16a085; }
        .mobile-calendar-dialog .cal-day.is-fully-booked::after { background: #d99b2b; }
        .mobile-calendar-dialog .cal-day.is-selected::after { background: #0572d4; }
        .mobile-calendar-dialog .cal-day:disabled { opacity: .78; }
        .capacity-event strong { max-width: 100%; justify-content: center; padding-left: 8px; padding-right: 8px; text-align: center; }
        .capacity-event span { margin-top: 5px; font-size: .74rem; line-height: 1.25; }
        .clinic-closed-event { max-width: 100%; padding-left: 8px !important; padding-right: 8px !important; white-space: normal; }
        .calendar-actions { align-items:stretch; flex-direction:column; position: static; z-index: auto; padding: 10px 0 0; background: transparent; }
        .calendar-actions .btn-primary { width:100%; min-width:0; }
    }
    @media (max-width: 520px) {
        .booking-container { padding-left: 10px; padding-right: 10px; }
        .booking-calendar-panel { padding: 8px; }
        .mobile-calendar-dialog .cal-grid { gap: 1px; padding: 5px; }
        .mobile-calendar-dialog .cal-day { min-height: 48px; height: 48px; padding: 4px 1px; }
        .mobile-calendar-dialog .cal-empty { min-height: 48px; }
        .mobile-calendar-dialog .cal-date-number { min-width: 24px; height: 24px; font-size: .8rem; }
        .mobile-calendar-dialog { max-height:94vh; }
        .mobile-calendar-dialog-body { padding:4px; }
        .availability-label { font-size: .5rem; }
        .availability-doctor { font-size: .62rem; }
    }
    .date-required-modal { position:fixed; inset:0; z-index:6700; display:none; place-items:center; padding:20px; background:rgba(3,37,56,.56); backdrop-filter:blur(5px); -webkit-backdrop-filter:blur(5px); }
    .date-required-modal.is-open { display:grid; }
    .date-required-dialog { width:min(440px,100%); border:1px solid #c9e2ef; border-radius:18px; background:#fff; box-shadow:0 24px 70px rgba(4,35,52,.3); overflow:hidden; }
    .date-required-head { padding:22px 24px 16px; background:linear-gradient(135deg,#f7fdff,#e8f7ff); color:#073b4c; }
    .date-required-icon { display:grid; place-items:center; width:46px; height:46px; margin-bottom:12px; border-radius:50%; background:#e5f5fb; color:#0878b5; font-size:1.35rem; font-weight:900; }
    .date-required-head h3 { margin:0; font-size:1.28rem; }
    .date-required-body { padding:18px 24px 6px; color:#587180; line-height:1.5; }
    .date-required-body p { margin:0; }
    .date-required-actions { display:flex; justify-content:flex-end; gap:10px; padding:16px 24px 22px; }
    .date-required-actions button { min-height:44px; padding:0 16px; border-radius:10px; font:inherit; font-weight:800; cursor:pointer; }
    .date-required-close { border:1px solid #c9e2ef; background:#f5fbff; color:#08618f; }
    .date-required-choose { border:0; background:#0878b5; color:#fff; }
    .date-required-choose:hover, .date-required-choose:focus-visible { background:#056696; }
    @media (max-width:520px) { .date-required-dialog { width:100%; } .date-required-head, .date-required-body { padding-left:18px; padding-right:18px; } .date-required-actions { padding-left:18px; padding-right:18px; flex-direction:column-reverse; } .date-required-actions button { width:100%; } }
    .doctor-required-modal { position:fixed; inset:0; z-index:6700; display:none; place-items:center; padding:20px; background:rgba(3,37,56,.56); backdrop-filter:blur(5px); -webkit-backdrop-filter:blur(5px); }
    .doctor-required-modal.is-open { display:grid; }
    .doctor-required-dialog { width:min(440px,100%); border:1px solid #c9e2ef; border-radius:18px; background:#fff; box-shadow:0 24px 70px rgba(4,35,52,.3); overflow:hidden; }
    .doctor-required-head { padding:22px 24px 16px; background:linear-gradient(135deg,#f7fdff,#e8f7ff); color:#073b4c; }
    .doctor-required-icon { display:grid; place-items:center; width:46px; height:46px; margin-bottom:12px; border-radius:50%; background:#e5f5fb; color:#0878b5; font-size:1.35rem; font-weight:900; }
    .doctor-required-head h3 { margin:0; font-size:1.28rem; }
    .doctor-required-body { padding:18px 24px 6px; color:#587180; line-height:1.5; }
    .doctor-required-body p { margin:0; }
    .doctor-required-actions { display:flex; justify-content:flex-end; gap:10px; padding:16px 24px 22px; }
    .doctor-required-actions button { min-height:44px; padding:0 16px; border-radius:10px; font:inherit; font-weight:800; cursor:pointer; }
    .doctor-required-close { border:1px solid #c9e2ef; background:#f5fbff; color:#08618f; }
    .doctor-required-choose { border:0; background:#0878b5; color:#fff; }
    .doctor-required-choose:hover, .doctor-required-choose:focus-visible { background:#056696; }
    @media (max-width:520px) { .doctor-required-dialog { width:100%; } .doctor-required-head, .doctor-required-body { padding-left:18px; padding-right:18px; } .doctor-required-actions { padding-left:18px; padding-right:18px; flex-direction:column-reverse; } .doctor-required-actions button { width:100%; } }
    .btn-primary { width: 100%; background: linear-gradient(135deg, #0077b6, #023e8a); color: #fff; padding: 14px; border: none; border-radius: 10px; font-size: 1.05rem; font-weight: 600; cursor: pointer; margin-top: 8px; }
    .btn-secondary { display: inline-block; padding: 10px 18px; border-radius: 8px; background: #e3f2fd; color: #023e8a; text-decoration: none; font-weight: 600; margin-right: 10px; border: none; cursor: pointer; font-size: 1rem; }
    @media (max-width: 760px) {
        .booking-container {
            width: calc(100% - 20px);
            margin: 14px auto;
            padding: 18px 12px 32px;
            border-radius: 14px;
            box-sizing: border-box;
        }
        .booking-container.book-wide { max-width: calc(100% - 20px); }
        .booking-header { margin-bottom: 16px; }
        .booking-header h2 { margin-bottom: 4px; font-size: 1.45rem; line-height: 1.2; }
        .booking-header p { font-size: .84rem; line-height: 1.35; }
        .choice-grid { gap: 8px; margin-top: 12px; }
        .choice-card { padding: 16px 12px; border-radius: 12px; }
        .choice-card h3 { margin-bottom: 5px; font-size: 1rem; line-height: 1.2; }
        .choice-card p { font-size: .82rem; line-height: 1.35; }
        .progressive-top-grid, .progressive-schedule-grid { grid-template-columns: 1fr; gap: 0; }
        .progressive-panel { padding: 13px; border-radius: 11px; }
        .progressive-search-row { grid-template-columns: 1fr; gap: 0; margin-bottom: 10px; }
        .progressive-service-list { max-height: 280px; }
        .progressive-service-row { grid-template-columns: auto minmax(0, 1fr) auto; gap: 8px; padding: 10px; }
        .progressive-service-actions { grid-column: auto; justify-content: flex-end; width: auto; }
        .progressive-service-row .price-tag { grid-column: auto; }
        .progressive-selected-item { gap: 7px; padding: 8px; font-size: .8rem; }
        .progressive-actions { flex-direction: column-reverse; align-items: stretch; }
        .progressive-actions .btn-primary, .progressive-actions .btn-secondary { width: 100%; min-width: 0; text-align: center; box-sizing: border-box; }
        .svc-toolbar { gap: 8px; margin-bottom: 12px; }
        .svc-toolbar input, .svc-toolbar select { min-width: 0; width: 100%; padding: 9px 10px; font-size: .92rem; }
        .svc-summary { padding: 10px 12px; margin-bottom: 12px; font-size: .84rem; }
        .cat-block { margin-bottom: 12px; }
        .cat-heading { margin-bottom: 7px; padding: 6px 0; font-size: .94rem; }
        .service-list { max-height: 420px; padding: 7px; border-radius: 10px; }
        .service-row { gap: 8px; padding: 8px; margin-bottom: 4px; }
        .price-cols { gap: 6px; font-size: .76rem; }
        .price-cols span { min-width: 58px; }
        .form-group { margin-bottom: 12px; }
        .form-group label { margin-bottom: 4px; font-size: .88rem; }
        .form-group input, .form-group select { padding: 10px; font-size: .94rem; }
        .schedule-hero { gap: 10px; padding: 12px; margin-bottom: 14px; border-radius: 10px; }
        .schedule-hero-icon { width: 44px; height: 44px; flex-basis: 44px; border-radius: 10px; }
        .schedule-hero strong { margin-bottom: 4px; font-size: 1.05rem; }
        .schedule-hero p { font-size: .82rem; line-height: 1.35; }
        .schedule-card, .booking-calendar-panel { border-radius: 12px; margin-bottom: 12px; }
        .step-context-box, .info-box { padding: 10px 12px; margin-bottom: 12px; font-size: .84rem; }
        .summary-table { margin: 8px 0; }
        .summary-table td { padding: 6px 0; font-size: .86rem; }
        .review-check { gap: 8px; padding: 10px 11px; margin-bottom: 12px; font-size: .84rem; line-height: 1.35; }
        .review-check input { width: 17px; height: 17px; }
        .booking-container .btn-primary { padding: 12px; border-radius: 9px; font-size: .95rem; }
        .booking-container .btn-secondary { padding: 9px 14px; font-size: .9rem; }
    }
    @media (max-width: 520px) {
        .cal-day { min-height: 118px; padding: 9px; gap: 6px; }
        .cal-date-number { min-width: 26px; height: 26px; font-size: .98rem; }
        .availability-doctor { font-size: .6rem; }
        .availability-count { font-size: .56rem; }
        .capacity-event span { font-size: .7rem; }
    }
    .error-message { background: #fee; color: #c1121f; padding: 14px; border-radius: 10px; margin-bottom: 18px; border-left: 4px solid #c1121f; }
    .warning-message { background: #fff4e5; color: #92400e; padding: 14px; border-radius: 10px; margin-bottom: 18px; border-left: 4px solid #f59e0b; }
    .success-banner { background: #d4edda; color: #155724; padding: 20px; border-radius: 12px; margin-bottom: 22px; border-left: 4px solid #28a745; }
    .info-box { background: #e3f2fd; border-left: 4px solid #2196f3; padding: 14px; border-radius: 8px; margin-bottom: 20px; color: #1565c0; font-size: 0.95rem; }
    .clinic-reminder-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:8px 15px; margin:14px 0 12px; padding:16px 18px; border-left:4px solid #2f7d32; border-radius:13px; background:linear-gradient(135deg,#e9fff3 0%,#b9f2d7 100%); box-shadow:0 8px 18px rgba(28,112,64,.07); }
    .clinic-reminder-heading { grid-column:1 / -1; margin-bottom:2px; }
    .clinic-reminder-heading h3 { margin:0 0 4px; color:#08745f; font-size:1.05rem; }
    .clinic-reminder-heading p { margin:0; color:#23695d; font-size:.8rem; line-height:1.4; }
    .clinic-reminder { display:grid; grid-template-columns:26px minmax(0,1fr); column-gap:8px; align-items:start; padding:3px 0; }
    .clinic-reminder-number { display:inline-grid; grid-row:span 2; place-items:center; width:26px; height:26px; margin:0; border-radius:50%; background:#168b63; color:#fff; font-size:.76rem; font-weight:900; }
    .clinic-reminder strong { display:block; color:#075f50; margin:1px 0 3px; line-height:1.25; }
    .clinic-reminder span { color:#23695d; font-size:.8rem; line-height:1.35; }
    .clinic-restrictions { display:grid; gap:8px; margin:0 0 18px; padding:15px 18px 16px; border-left:4px solid #0878b5; border-radius:13px; background:linear-gradient(135deg,#e9f5ff 0%,#c9e0ff 100%); color:#164f9c; box-shadow:0 8px 18px rgba(0,119,182,.07); }
    .clinic-restrictions-heading { display:flex; align-items:center; gap:9px; color:#164a9d; }
    .clinic-restrictions-heading svg { width:21px; height:21px; flex:0 0 21px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
    .clinic-restrictions-heading h3 { margin:0; font-size:1rem; }
    .clinic-restrictions ul { display:grid; gap:5px; margin:0; padding-left:23px; }
    .clinic-restrictions li { padding-left:1px; color:#2457a0; font-size:.8rem; line-height:1.35; }
    .clinic-restrictions li::marker { color:#2188df; }
    .booking-progress { margin:16px 0 22px; padding:12px 14px; border:1px solid #dce9f4; border-radius:12px; background:#f8fcff; }
    .booking-progress-copy { display:flex; align-items:center; justify-content:space-between; gap:12px; color:#60727d; font-size:.78rem; }
    .booking-progress-copy strong { color:#0b4f80; font-size:.88rem; text-align:right; }
    .booking-progress-track { display:flex; gap:6px; margin-top:10px; }
    .booking-progress-dot { flex:1 1 0; height:5px; border-radius:999px; background:#dbe8ef; }
    .booking-progress-dot.is-complete { background:#27a9d6; }
    .review-check { display: flex; align-items: flex-start; gap: 10px; background: #f8fbff; border: 1px solid #dce9f4; border-radius: 10px; padding: 13px 14px; margin-bottom: 14px; color: #26495f; font-weight: 600; }
    .review-check input { margin-top: 3px; width: 18px; height: 18px; accent-color: #0077b6; }
    .review-terms-link { padding: 0; border: 0; background: transparent; color: #086ca5; font: inherit; font-weight: 800; text-align: left; text-decoration: underline; text-underline-offset: 2px; cursor: pointer; }
    .review-terms-link:hover, .review-terms-link:focus-visible { color: #023e8a; }
    .review-submit:disabled { opacity: .5; cursor: not-allowed; background: #a9bbc7; box-shadow: none; }
    .appointment-terms-modal { position: fixed; inset: 0; z-index: 6600; display: none; place-items: center; padding: 20px; background: rgba(3,37,56,.52); backdrop-filter: blur(7px); -webkit-backdrop-filter: blur(7px); }
    .appointment-terms-modal.open { display: grid; }
    .appointment-terms-dialog { width: min(680px, 100%); max-height: min(86vh, 760px); overflow: auto; border: 1px solid #c9e2ef; border-radius: 22px; background: #fff; box-shadow: 0 28px 80px rgba(4,35,52,.3); }
    .appointment-terms-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 18px; padding: 22px 24px 16px; background: linear-gradient(135deg,#f7fdff,#e8f7ff); border-bottom: 1px solid #d8eaf3; }
    .appointment-terms-head h3 { margin: 0; color: #073b4c; font-size: 1.45rem; }
    .appointment-terms-head p { margin: 6px 0 0; color: #587180; line-height: 1.45; }
    .appointment-terms-close { flex: 0 0 38px; width: 38px; height: 38px; border: 0; border-radius: 50%; background: #fff; color: #0878b5; font-size: 1.4rem; cursor: pointer; box-shadow: 0 5px 14px rgba(20,79,123,.12); }
    .appointment-terms-body { padding: 20px 24px 8px; }
    .appointment-terms-body ol { margin: 0; padding-left: 22px; color: #36586a; line-height: 1.55; }
    .appointment-terms-body li { margin-bottom: 13px; padding-left: 4px; }
    .appointment-terms-body li strong { color: #073b4c; }
    .appointment-terms-actions { display: flex; justify-content: flex-end; gap: 10px; padding: 16px 24px 22px; }
    .appointment-terms-actions button { min-height: 44px; padding: 0 18px; border-radius: 10px; font: inherit; font-weight: 800; cursor: pointer; }
    .appointment-terms-cancel { border: 1px solid #c9e2ef; background: #f5fbff; color: #08618f; }
    .appointment-terms-confirm { border: 0; background: #0878b5; color: #fff; }
    .appointment-terms-confirm:hover, .appointment-terms-confirm:focus-visible { background: #056696; }
    @media (max-width: 520px) { .appointment-terms-dialog { max-height: 90vh; } .appointment-terms-head, .appointment-terms-body { padding-left: 18px; padding-right: 18px; } .appointment-terms-actions { padding-left: 18px; padding-right: 18px; flex-direction: column-reverse; } .appointment-terms-actions button { width: 100%; } }
    @media (max-width: 820px) { .clinic-reminder-grid { grid-template-columns:1fr; } }
    @media (max-width: 520px) {
        .booking-progress { margin:12px 0 16px; padding:10px 11px; }
        .booking-progress-copy { display:block; font-size:.72rem; }
        .booking-progress-copy strong { display:block; margin-top:3px; font-size:.82rem; text-align:left; }
        .booking-progress-track { margin-top:8px; }
        .clinic-reminder-grid { gap:6px; padding:12px 11px; }
        .clinic-reminder { grid-template-columns:25px minmax(0,1fr); column-gap:8px; }
        .clinic-reminder-number { width:25px; height:25px; font-size:.74rem; }
        .clinic-reminder strong { font-size:.8rem; }
        .clinic-reminder span { font-size:.72rem; line-height:1.3; }
        .clinic-restrictions { gap:7px; padding:12px 11px 13px; }
        .clinic-restrictions-heading h3 { font-size:.9rem; }
        .clinic-restrictions li { font-size:.72rem; line-height:1.3; }
    }
    .detail-block { background: #f8fafc; border-radius: 12px; padding: 16px; margin-bottom: 14px; }
    .detail-block h4 { margin: 0 0 8px; color: #0077b6; font-size: 1rem; }
    .detail-block p { margin: 0; color: #444; line-height: 1.5; }
    .channel-opt { display: flex; gap: 20px; flex-wrap: wrap; margin-top: 10px; }
    .channel-opt label { font-weight: 500; cursor: pointer; }
    .back-link { display: inline-flex; align-items: center; gap: 8px; color: #0077b6; text-decoration: none; font-weight: 500; margin-bottom: 18px; }
    .summary-table { width: 100%; border-collapse: collapse; margin: 12px 0; }
    .summary-table td { padding: 8px 0; border-bottom: 1px solid #eee; }
    .summary-table td:last-child { text-align: right; font-weight: 600; color: #0077b6; }
    .step-context-box { border-left-width:5px; background:linear-gradient(135deg,#eff9ff 0%,#f8fdff 100%); color:#115b7d; box-shadow:0 10px 24px rgba(0,119,182,.08); }
    .doctor-directory { margin-top:14px; padding:22px; border:1px solid #d7e9f2; border-radius:20px; background:linear-gradient(135deg,#ffffff 0%,#f7fcff 100%); box-shadow:0 16px 34px rgba(20,79,123,.08); }
    .doctor-directory-head { display:flex; align-items:center; justify-content:space-between; gap:16px; margin-bottom:16px; padding-bottom:14px; border-bottom:1px solid #e2eff6; }
    .doctor-directory-head span { display:block; color:#0884bd; font-size:.72rem; font-weight:950; letter-spacing:.08em; text-transform:uppercase; }
    .doctor-directory-head strong { display:block; margin-top:3px; color:#073b4c; font-size:1.18rem; line-height:1.2; }
    .doctor-directory-head small { color:#657a86; font-size:.88rem; line-height:1.35; text-align:right; }
    .selection-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:14px; margin-top:14px; }
    .selection-radio { position:absolute; opacity:0; pointer-events:none; }
    .selection-card { display:block; min-height:118px; padding:18px; border:2px solid #cfe4ef; border-radius:16px; background:#fff; cursor:pointer; box-shadow:0 8px 20px rgba(20,79,123,.06); transition:border-color .18s ease, box-shadow .18s ease, transform .18s ease; }
    .selection-card:hover { transform:translateY(-2px); border-color:#8ec7e2; box-shadow:0 14px 28px rgba(20,79,123,.1); }
    .selection-radio:checked + .selection-card { border-color:#0f7cc2; background:#edf8ff; box-shadow:0 0 0 3px rgba(15,124,194,.12); }
    .selection-card strong { display:block; color:#073b4c; font-size:1.12rem; }
    .selection-card span { display:block; margin-top:8px; color:#526c7b; font-size:.9rem; line-height:1.4; }
    .doc-grid { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:14px; margin-top:0; }
    .doc-card { display:grid; grid-template-columns:48px minmax(0,1fr); gap:13px; align-items:start; min-height:116px; border-radius:16px; padding:16px; border:1px solid #cfe4ef; background:linear-gradient(180deg,#ffffff 0%,#fbfeff 100%); box-shadow:0 8px 20px rgba(20,79,123,.06); transition:transform .18s ease, box-shadow .18s ease, border-color .18s ease; }
    .doc-card:hover { transform:translateY(-2px); border-color:#9fd5eb; box-shadow:0 14px 28px rgba(20,79,123,.1); }
    .selection-radio:checked + .doc-card { border-color:#0f7cc2; background:#edf8ff; box-shadow:0 0 0 3px rgba(15,124,194,.12); }
    .doc-avatar { flex:0 0 48px; width:48px; height:48px; display:grid; place-items:center; border-radius:15px; background:linear-gradient(135deg,#def7ff,#eefaff); color:#0878b5; box-shadow:inset 0 0 0 1px rgba(8,120,181,.08); }
    .doc-avatar svg { width:24px; height:24px; stroke:currentColor; stroke-width:2; fill:none; stroke-linecap:round; stroke-linejoin:round; }
    .doc-copy { min-width:0; }
    .doc-badge { display:inline-flex; align-items:center; min-height:22px; padding:0 9px; border-radius:999px; background:#edf8fd; color:#0878b5; font-size:.64rem; font-weight:950; letter-spacing:.07em; text-transform:uppercase; }
    .doc-card h4 { margin:9px 0 5px; color:#073b4c; font-size:1.02rem; line-height:1.25; overflow-wrap:anywhere; }
    .doc-card-name { display:block; margin:9px 0 5px; color:#073b4c; font-size:1.02rem; font-weight:800; line-height:1.25; overflow-wrap:anywhere; }
    .doc-specialty { margin:0; color:#607784; font-size:.86rem; line-height:1.35; }
    .doc-list-note { margin:16px 0 0; padding:12px 14px; border-radius:13px; background:#f2f9fd; color:#4f6674; font-size:.9rem; line-height:1.45; }
    .doc-list-actions { margin-top:18px; display:flex; justify-content:flex-end; gap:10px; align-items:center; }
    .doc-list-actions .btn-primary { width:auto; min-width:260px; margin:0; padding:13px 28px; border-radius:12px; box-shadow:0 12px 24px rgba(0,119,182,.15); }
    @media (max-width: 980px) { .doc-grid { grid-template-columns:repeat(2,minmax(0,1fr)); } }
    @media (max-width: 640px) { .doctor-directory { padding:15px; } .doctor-directory-head { align-items:flex-start; flex-direction:column; } .doctor-directory-head small { text-align:left; } .selection-grid, .doc-grid { grid-template-columns:1fr; } .doc-list-actions .btn-primary { width:100%; min-width:0; } }
    .capacity-modal { position:fixed; inset:0; z-index:5400; display:none; place-items:center; padding:20px; background:rgba(5,35,52,.58); backdrop-filter:blur(5px); }
    .capacity-modal.open { display:grid; }
    .capacity-dialog { width:min(560px,100%); max-height:min(82vh,720px); overflow:auto; border:1px solid #c9e2ef; border-radius:22px; background:#fff; box-shadow:0 28px 80px rgba(4,35,52,.3); }
    .capacity-dialog-head { display:flex; align-items:flex-start; justify-content:space-between; gap:18px; padding:22px 24px; background:linear-gradient(135deg,#f7fdff,#e8f7ff); border-bottom:1px solid #d8eaf3; }
    .capacity-dialog-head span { display:block; color:#0878b5; font-size:.74rem; font-weight:950; letter-spacing:.06em; text-transform:uppercase; }
    .capacity-dialog-head h3 { margin:5px 0 0; color:#073b4c; font-size:1.45rem; }
    .capacity-modal-close { flex:0 0 40px; width:40px; height:40px; border:0; border-radius:50%; background:#fff; color:#0878b5; font-size:1.45rem; cursor:pointer; box-shadow:0 5px 14px rgba(20,79,123,.12); }
    .capacity-dialog-body { padding:22px 24px 24px; }
    .capacity-summary { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:10px; margin-bottom:16px; }
    .capacity-stat { padding:13px; border:1px solid #dbeaf2; border-radius:14px; background:#f9fcfe; }
    .capacity-stat span { display:block; color:#687e8a; font-size:.68rem; font-weight:900; text-transform:uppercase; }
    .capacity-stat strong { display:block; margin-top:4px; color:#073b4c; font-size:1.25rem; }
    .capacity-doctors { display:grid; gap:10px; }
    .capacity-doctor-row { display:flex; align-items:center; justify-content:space-between; gap:14px; padding:14px 16px; border:1px solid #dbeaf2; border-radius:14px; background:#fff; }
    .capacity-doctor-row.is-full { border-color:#f0d6a8; background:#fffaf2; }
    .capacity-doctor-copy strong { display:block; color:#073b4c; }
    .capacity-doctor-copy span { display:block; margin-top:3px; color:#687e8a; font-size:.8rem; }
    .capacity-chip { flex:0 0 auto; padding:7px 10px; border-radius:999px; background:#e8f8ef; color:#17643a; font-size:.75rem; font-weight:950; }
    .capacity-chip.full { background:#fff0d2; color:#8a5b12; }
    .capacity-message { margin:14px 0 0; padding:12px 14px; border-radius:12px; background:#eef8fd; color:#315c70; line-height:1.5; }
    .capacity-message.full { background:#fff8ec; color:#7b5418; }
    .contact-verification-modal { position:fixed; inset:0; z-index:6500; display:grid; place-items:center; padding:20px; background:rgba(3,37,56,.46); backdrop-filter:blur(8px); -webkit-backdrop-filter:blur(8px); }
    .contact-verification-dialog { width:min(520px,100%); border:1px solid #c9e2ef; border-radius:22px; background:#fff; box-shadow:0 28px 80px rgba(4,35,52,.3); overflow:hidden; }
    .contact-verification-head { padding:24px 26px 16px; text-align:center; background:linear-gradient(135deg,#f7fdff,#e8f7ff); border-bottom:1px solid #d8eaf3; }
    .contact-verification-icon { width:58px; height:58px; margin:0 auto 12px; display:grid; place-items:center; border-radius:50%; background:#e4f3ff; color:#0878b5; font-size:1.75rem; font-weight:900; }
    .contact-verification-head h3 { margin:0; color:#073b4c; font-size:1.45rem; }
    .contact-verification-body { padding:22px 26px 26px; text-align:center; }
    .contact-verification-body p { margin:0; color:#587180; line-height:1.55; }
    .contact-verification-actions { display:flex; justify-content:center; flex-wrap:wrap; gap:10px; margin-top:20px; }
    .contact-verification-actions a { display:inline-flex; align-items:center; justify-content:center; min-height:44px; padding:0 18px; border-radius:10px; text-decoration:none; font-weight:800; }
    .contact-verification-primary { background:#0878b5; color:#fff; }
    .contact-verification-secondary { border:1px solid #c9e2ef; background:#f5fbff; color:#08618f; }
    @media (max-width:520px) { .capacity-dialog-head,.capacity-dialog-body{padding:18px}.capacity-summary{grid-template-columns:1fr}.capacity-doctor-row{align-items:flex-start;flex-direction:column}.capacity-chip{align-self:flex-start} }
';

include 'includes/header.php';

$stepLabels = $bk['type'] === 'consultation'
    ? [
        1 => 'Appointment type',
        2 => 'Choose specialization',
        3 => 'Choose doctor',
        4 => 'Select schedule',
        5 => 'Visit clinic',
    ]
    : ($bk['type'] === 'ultrasound'
    ? [
        1 => 'Appointment type',
        4 => 'Schedule',
        5 => 'Confirm',
    ]
    : [
        1 => 'Appointment type',
        2 => 'Choose service',
        3 => 'Review details',
        4 => 'Schedule',
        5 => 'Confirm',
    ]);
$stepperItems = [];
foreach ($stepLabels as $actualStep => $label) {
    $stepperItems[] = [
        'actual' => (int) $actualStep,
        'label' => (string) $label,
    ];
}
$currentProgressIndex = 1;
foreach ($stepperItems as $progressIndex => $progressItem) {
    if ($progressItem['actual'] === $step) {
        $currentProgressIndex = $progressIndex + 1;
        break;
    }
}
$currentProgressLabel = $stepLabels[$step] ?? 'Continue booking';
?>

<div class="container">
    <div class="booking-container<?php echo $step === 1 ? ' book-wide' : ''; ?>">
        <?php if ($bookedId > 0): ?>
            <div class="success-banner">
                <strong>Appointment request successfully submitted.</strong><br>
                Reference #<?php echo $bookedId; ?>.
                <?php if ($bookedQueueNumber !== ''): ?>
                    Queue No. <?php echo htmlspecialchars($bookedQueueNumber); ?>.
                <?php endif; ?>
                <?php if ($appointmentEmailWarning === ''): ?>
                    We sent the booking details to your registered email and mobile number.
                <?php else: ?>
                    Your booking is saved and visible in My Appointments.
                <?php endif; ?>
                The clinic will review and confirm your request.
            </div>
            <?php if ($appointmentEmailWarning !== ''): ?>
                <div class="warning-message" role="status"><?php echo htmlspecialchars($appointmentEmailWarning); ?></div>
            <?php endif; ?>
            <a href="patients_my_appointments?highlight=<?php echo (int) $bookedId; ?>" class="btn-primary" style="display:inline-block;width:auto;padding:12px 24px;text-decoration:none;text-align:center;">View my appointments</a>
            <a href="book_appointment?start=1" class="btn-secondary" style="margin-top:12px;">Book another</a>
        <?php else: ?>

        <div class="booking-header">
            <h2>Book an appointment</h2>
            <p>Follow the steps below. Payment is made at the clinic after staff confirms your request.</p>
        </div>

        <?php if ($step === 1): ?>
            <div class="clinic-reminder-grid" aria-labelledby="bookingProcedureTitle">
                <div class="clinic-reminder-heading">
                    <h3 id="bookingProcedureTitle">How to book your appointment</h3>
                    <p>Complete these steps to submit and attend your clinic appointment.</p>
                </div>
                <div class="clinic-reminder">
                    <span class="clinic-reminder-number" aria-hidden="true">1</span>
                    <strong>Choose an appointment</strong>
                    <span>Select a doctor consultation, ultrasound, laboratory package, or individual laboratory tests.</span>
                </div>
                <div class="clinic-reminder">
                    <span class="clinic-reminder-number" aria-hidden="true">2</span>
                    <strong>Select your schedule</strong>
                    <span>Choose an open clinic date before continuing.</span>
                </div>
                <div class="clinic-reminder">
                    <span class="clinic-reminder-number" aria-hidden="true">3</span>
                    <strong>Submit your request</strong>
                    <span>Review the appointment details, then send the request to the clinic.</span>
                </div>
                <div class="clinic-reminder">
                    <span class="clinic-reminder-number" aria-hidden="true">4</span>
                    <strong>Visit the clinic</strong>
                    <span>Arrive 10-15 minutes early, and pay at the front desk.</span>
                </div>
            </div>
            <section class="clinic-restrictions" aria-labelledby="scheduleRestrictionsTitle">
                <div class="clinic-restrictions-heading">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 10v6M12 7h.01"></path></svg>
                    <h3 id="scheduleRestrictionsTitle">Scheduling restrictions</h3>
                </div>
                <ul>
                    <li>Laboratory tests and package deals are available Monday to Saturday, from 8:00 AM to 5:00 PM.</li>
                    <li>Ultrasound appointments are available on Wednesday and Saturday, from 8:00 AM to 5:00 PM.</li>
                    <li>Doctor consultation schedules depend on the availability of the selected doctor.</li>
                    <li>Past dates and dates with no available slots cannot be selected.</li>
                    <li>The system assigns the earliest available clinic time after you choose a date.</li>
                </ul>
            </section>
        <?php else: ?>
            <div class="booking-progress" aria-label="Booking progress">
                <div class="booking-progress-copy">
                    <span>Booking progress</span>
                    <strong>Step <?php echo $currentProgressIndex; ?> of <?php echo count($stepperItems); ?>: <?php echo htmlspecialchars($currentProgressLabel); ?></strong>
                </div>
                <div class="booking-progress-track" aria-hidden="true">
                    <?php foreach ($stepperItems as $progressIndex => $progressItem): ?>
                        <span class="booking-progress-dot<?php echo $progressIndex + 1 <= $currentProgressIndex ? ' is-complete' : ''; ?>"></span>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <?php if ($step === 1): ?>
            <div class="info-box step-context-box">
                <strong>Select your service and preferred schedule.</strong>
            </div>
            <form method="post" action="book_appointment" class="progressive-booking-form" id="progressiveBookingForm">
                <input type="hidden" name="booking_action" value="progressive_booking">
                <div class="progressive-type-grid">
                    <div class="form-group">
                        <label for="progressiveBookingType">Appointment Type <span aria-hidden="true" style="color:#c1121f;">*</span></label>
                        <select name="booking_type" id="progressiveBookingType" required>
                            <option value="" disabled <?php echo empty($bk['type']) ? 'selected' : ''; ?>>Select appointment type...</option>
                            <option value="consultation" <?php echo $bk['type'] === 'consultation' ? 'selected' : ''; ?>>Doctor Consultation</option>
                            <option value="package" <?php echo $bk['type'] === 'package' ? 'selected' : ''; ?>>Package Deals</option>
                            <option value="individual" <?php echo $bk['type'] === 'individual' ? 'selected' : ''; ?>>Individual Laboratory Tests</option>
                            <option value="ultrasound" <?php echo $bk['type'] === 'ultrasound' ? 'selected' : ''; ?>>Ultrasounds</option>
                        </select>
                    </div>
                </div>

                <div class="progressive-fields">
                    <section class="progressive-panel" data-progressive-panel="consultation" aria-labelledby="consultationPanelTitle">
                        <h3 id="consultationPanelTitle">Doctor Consultation</h3>
                        <p>Choose a specialization first, then select your preferred doctor.</p>
                        <div class="progressive-top-grid">
                            <div class="form-group">
                                <label for="progressiveSpecialty">Choose Specialization <span aria-hidden="true" style="color:#c1121f;">*</span></label>
                                <select name="consultation_specialty" id="progressiveSpecialty" disabled>
                                    <option value="" selected disabled>Select specialization...</option>
                                    <?php foreach ($consultationSpecialties as $specialty): ?>
                                        <option value="<?php echo htmlspecialchars((string) $specialty, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $selectedSpecialty === $specialty ? 'selected' : ''; ?>><?php echo htmlspecialchars((string) $specialty); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="progressiveDoctor">Choose Doctor <span aria-hidden="true" style="color:#c1121f;">*</span></label>
                                <select name="doctor_id" id="progressiveDoctor" disabled>
                                    <option value="" selected disabled>Select specialization first...</option>
                                    <?php foreach ($bookingDoctors as $doctor): ?>
                                        <option
                                            value="<?php echo (int) $doctor['id']; ?>"
                                            data-specialty="<?php echo htmlspecialchars((string) $doctor['specialty'], ENT_QUOTES, 'UTF-8'); ?>"
                                            <?php echo (int) ($bk['doctor_id'] ?? 0) === (int) $doctor['id'] ? 'selected' : ''; ?>
                                        ><?php echo htmlspecialchars((string) $doctor['full_name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                    </section>

                    <section class="progressive-panel" data-progressive-panel="package" aria-labelledby="packagePanelTitle">
                        <h3 id="packagePanelTitle">Package Deals</h3>
                        <p>Search for a package and choose one package for your appointment.</p>
                        <div class="progressive-search-row">
                            <div class="form-group">
                                <label for="progressivePackageSearch">Search Package</label>
                                <input type="search" id="progressivePackageSearch" placeholder="Search package..." autocomplete="off">
                            </div>
                            <div class="form-group">
                                <label for="progressivePackageCategory">Category</label>
                                <select id="progressivePackageCategory">
                                    <option value="">All categories</option>
                                    <?php foreach (array_keys($groupedPackages) as $category): ?>
                                        <option value="<?php echo htmlspecialchars((string) $category, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars((string) $category); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="progressive-service-list" id="progressivePackageList">
                            <?php foreach ($groupedPackages as $category => $services): ?>
                                <?php foreach ($services as $service): ?>
                                    <?php $serviceId = (int) $service['id']; ?>
                                    <div class="progressive-service-row" data-progressive-service data-search="<?php echo htmlspecialchars(strtolower($service['name'] . ' ' . $category . ' ' . ($service['included_tests'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>" data-category="<?php echo htmlspecialchars((string) $category, ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="checkbox" name="package_id" value="<?php echo $serviceId; ?>" id="progressivePackage<?php echo $serviceId; ?>" data-name="<?php echo htmlspecialchars((string) $service['name'], ENT_QUOTES, 'UTF-8'); ?>" data-price="<?php echo (float) $service['opd_price']; ?>" <?php echo count($bk['service_ids']) === 1 && (int) $bk['service_ids'][0] === $serviceId ? 'checked' : ''; ?> disabled>
                                        <label for="progressivePackage<?php echo $serviceId; ?>">
                                            <strong><?php echo htmlspecialchars((string) $service['name']); ?></strong>
                                            <?php if (!empty($service['included_tests'])): ?><small><?php echo htmlspecialchars((string) $service['included_tests']); ?></small><?php endif; ?>
                                        </label>
                                        <span class="progressive-service-actions">
                                            <span class="price-tag">PHP <?php echo number_format((float) $service['opd_price'], 0); ?></span>
                                        </span>
                                    </div>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                            <?php if (empty($groupedPackages)): ?><div class="progressive-service-empty">No packages are available yet.</div><?php endif; ?>
                        </div>
                        <div class="progressive-selection-summary" id="progressivePackageSummary" hidden>
                            <div class="progressive-selection-header">
                                <strong>Selected package</strong>
                                <span class="progressive-selection-count" id="progressivePackageSelectedName"></span>
                                <button type="button" class="progressive-selected-remove" id="progressivePackageRemove">Remove</button>
                            </div>
                            <div class="progressive-selection-total">
                                <span>Estimated total</span>
                                <strong id="progressivePackageTotal">PHP 0</strong>
                            </div>
                        </div>
                    </section>

                    <section class="progressive-panel" data-progressive-panel="individual" aria-labelledby="individualPanelTitle">
                        <h3 id="individualPanelTitle">Individual Laboratory Tests</h3>
                        <p>Search by test name or category, then select one or more tests.</p>
                        <div class="progressive-search-row">
                            <div class="form-group">
                                <label for="progressiveIndividualSearch">Search Laboratory Test</label>
                                <input type="search" id="progressiveIndividualSearch" placeholder="Search test or category..." autocomplete="off">
                            </div>
                            <div class="form-group">
                                <label for="progressiveIndividualCategory">Category</label>
                                <select id="progressiveIndividualCategory">
                                    <option value="">All categories</option>
                                    <?php foreach (array_keys($groupedIndividual) as $category): ?>
                                        <option value="<?php echo htmlspecialchars((string) $category, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars((string) $category); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="progressive-service-list" id="progressiveIndividualList">
                            <?php foreach ($groupedIndividual as $category => $services): ?>
                                <?php foreach ($services as $service): ?>
                                    <?php $serviceId = (int) $service['id']; ?>
                                    <div class="progressive-service-row" data-progressive-service data-search="<?php echo htmlspecialchars(strtolower($service['name'] . ' ' . $category), ENT_QUOTES, 'UTF-8'); ?>" data-category="<?php echo htmlspecialchars((string) $category, ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="checkbox" name="service_ids[]" value="<?php echo $serviceId; ?>" id="progressiveIndividual<?php echo $serviceId; ?>" data-progressive-individual data-price="<?php echo (float) $service['opd_price']; ?>" <?php echo in_array($serviceId, array_map('intval', $bk['service_ids']), true) ? 'checked' : ''; ?> disabled>
                                        <label for="progressiveIndividual<?php echo $serviceId; ?>"><strong><?php echo htmlspecialchars((string) $service['name']); ?></strong></label>
                                        <span class="progressive-service-actions">
                                            <span class="price-tag">PHP <?php echo number_format((float) $service['opd_price'], 0); ?></span>
                                        </span>
                                    </div>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                            <?php if (empty($groupedIndividual)): ?><div class="progressive-service-empty">No individual laboratory tests are available yet.</div><?php endif; ?>
                        </div>
                        <div class="progressive-selection-summary" id="progressiveIndividualSummary" hidden>
                            <div class="progressive-selection-header">
                                <strong>Selected laboratory tests</strong>
                                <span class="progressive-selection-count" id="progressiveIndividualSelectedCount">0 selected</span>
                            </div>
                            <div class="progressive-selected-items" id="progressiveIndividualSelectedItems"></div>
                            <div class="progressive-selection-total">
                                <span>Estimated total</span>
                                <strong id="progressiveIndividualTotal">PHP 0</strong>
                            </div>
                        </div>
                    </section>

                    <section class="progressive-panel" data-progressive-panel="ultrasound" aria-labelledby="ultrasoundPanelTitle">
                        <h3 id="ultrasoundPanelTitle">Ultrasounds</h3>
                        <p>Choose an available appointment date. Ultrasound schedules are available on Wednesday and Saturday.</p>
                    </section>
                </div>

                <div class="progressive-schedule" id="progressiveSchedule">
                    <div class="progressive-schedule-grid">
                        <div class="form-group">
                            <label for="progressiveAppointmentDate">Appointment Date <span aria-hidden="true" style="color:#c1121f;">*</span></label>
                            <div class="progressive-date-picker">
                                <button type="button" class="progressive-date-trigger<?php echo $bk['appointment_date'] !== '' ? ' has-value' : ''; ?>" id="progressiveDateTrigger" aria-controls="progressiveAppointmentDate">
                                    <span class="progressive-date-trigger-content">
                                        <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4.5" width="18" height="16" rx="2.5"></rect><path d="M8 2.5v4M16 2.5v4M3 9h18"></path></svg>
                                        <span class="progressive-date-trigger-label">
                                            <strong id="progressiveDateLabel"><?php echo $bk['appointment_date'] !== '' ? date('F j, Y', strtotime($bk['appointment_date'])) : 'Choose Date'; ?></strong>
                                            <small><?php echo $bk['appointment_date'] !== '' ? 'Date selected' : 'Click to choose a date'; ?></small>
                                        </span>
                                    </span>
                                </button>
                                <input type="date" name="appointment_date" id="progressiveAppointmentDate" value="<?php echo htmlspecialchars($bk['appointment_date']); ?>" min="<?php echo date('Y-m-d'); ?>" disabled>
                                <div class="progressive-calendar-modal" id="progressiveCalendarModal" aria-hidden="true">
                                    <div class="progressive-calendar-dialog" role="dialog" aria-modal="true" aria-labelledby="progressiveCalendarTitle">
                                        <div class="progressive-calendar-head">
                                            <strong id="progressiveCalendarTitle">Choose an appointment date</strong>
                                            <button type="button" class="progressive-calendar-close" id="progressiveCalendarClose" aria-label="Close calendar">&times;</button>
                                        </div>
                                        <div class="progressive-calendar-body">
                                            <div class="progressive-calendar-month">
                                                <button type="button" class="progressive-calendar-nav" id="progressiveCalendarPrev" aria-label="Previous month">&lsaquo;</button>
                                                <strong id="progressiveCalendarMonth"></strong>
                                                <button type="button" class="progressive-calendar-nav" id="progressiveCalendarNext" aria-label="Next month">&rsaquo;</button>
                                            </div>
                                            <div class="progressive-calendar-selection">
                                                <div><span>Selected date</span><strong id="progressiveCalendarSelected">Choose a date</strong></div>
                                                <span id="progressiveCalendarSelectedStatus">Select a date</span>
                                            </div>
                                            <div class="progressive-calendar-weekdays" aria-hidden="true">
                                                <span>Sun</span><span>Mon</span><span>Tue</span><span>Wed</span><span>Thu</span><span>Fri</span><span>Sat</span>
                                            </div>
                                            <div class="progressive-calendar-grid" id="progressiveCalendarGrid"></div>
                                            <p class="progressive-calendar-warning" id="progressiveCalendarWarning" role="alert" hidden>You already have an appointment on this date. Please choose another date.</p>
                                            <p class="progressive-calendar-help" id="progressiveCalendarHelp">Choose an available date for your appointment.</p>
                                        </div>
                                        <div class="progressive-calendar-actions">
                                            <button type="button" class="progressive-calendar-cancel" id="progressiveCalendarCancel">Cancel</button>
                                            <button type="button" class="progressive-calendar-confirm" id="progressiveCalendarConfirm" disabled>Use this date</button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <p class="progressive-schedule-note">The system will assign the earliest available clinic time after you choose the date.</p>
                </div>

                <div class="progressive-form-error" id="progressiveFormError" role="alert"></div>
                <div class="progressive-actions">
                    <button type="submit" class="btn-primary">Book Appointment</button>
                </div>
            </form>
            <script>
            (function() {
                var form = document.getElementById('progressiveBookingForm');
                var typeSelect = document.getElementById('progressiveBookingType');
                var specialtySelect = document.getElementById('progressiveSpecialty');
                var doctorSelect = document.getElementById('progressiveDoctor');
                var dateInput = document.getElementById('progressiveAppointmentDate');
                var dateLabel = document.getElementById('progressiveDateLabel');
                var dateTrigger = document.getElementById('progressiveDateTrigger');
                var dateHint = dateTrigger ? dateTrigger.querySelector('.progressive-date-trigger-label small') : null;
                var packageSummary = document.getElementById('progressivePackageSummary');
                var packageSelectedName = document.getElementById('progressivePackageSelectedName');
                var packageTotal = document.getElementById('progressivePackageTotal');
                var packageRemove = document.getElementById('progressivePackageRemove');
                var individualSummary = document.getElementById('progressiveIndividualSummary');
                var individualSelectedCount = document.getElementById('progressiveIndividualSelectedCount');
                var individualSelectedItems = document.getElementById('progressiveIndividualSelectedItems');
                var individualTotal = document.getElementById('progressiveIndividualTotal');
                var calendarModal = document.getElementById('progressiveCalendarModal');
                var calendarClose = document.getElementById('progressiveCalendarClose');
                var calendarCancel = document.getElementById('progressiveCalendarCancel');
                var calendarConfirm = document.getElementById('progressiveCalendarConfirm');
                var calendarPrev = document.getElementById('progressiveCalendarPrev');
                var calendarNext = document.getElementById('progressiveCalendarNext');
                var calendarMonth = document.getElementById('progressiveCalendarMonth');
                var calendarGrid = document.getElementById('progressiveCalendarGrid');
                var calendarHelp = document.getElementById('progressiveCalendarHelp');
                var calendarWarning = document.getElementById('progressiveCalendarWarning');
                var calendarSelected = document.getElementById('progressiveCalendarSelected');
                var calendarSelectedStatus = document.getElementById('progressiveCalendarSelectedStatus');
                var schedule = document.getElementById('progressiveSchedule');
                var errorBox = document.getElementById('progressiveFormError');
                if (!form || !typeSelect || !specialtySelect || !doctorSelect || !dateInput || !dateLabel || !dateTrigger || !calendarModal || !calendarClose || !calendarCancel || !calendarConfirm || !calendarPrev || !calendarNext || !calendarMonth || !calendarGrid || !calendarHelp || !calendarSelected || !calendarSelectedStatus || !schedule || !errorBox) return;

                var calendarDraftValue = dateInput.value || '';
                var calendarViewDate = new Date();
                calendarViewDate.setDate(1);
                var appointmentSlotData = {
                    lab: <?php echo json_encode($calendarLabDayCounts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
                    ultrasound: <?php echo json_encode($calendarUltrasoundDayCounts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
                    consultation: <?php echo json_encode($calendarConsultationDayCounts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
                    doctorDayCounts: <?php echo json_encode($calendarDoctorDayCounts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
                    doctorSlots: <?php echo json_encode($calendarDoctorSlotsByDow, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
                    patientBookedDates: <?php echo json_encode($calendarPatientBookedDates, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
                    labLimit: <?php echo (int) $labDailyLimit; ?>,
                    ultrasoundLimit: <?php echo (int) $ultrasoundDailyLimit; ?>,
                    consultationLimit: <?php echo (int) $consultationDailyLimit; ?>,
                    doctorLimit: <?php echo (int) $doctorDailyLimit; ?>
                };
                var calendarToday = <?php echo json_encode($calendarToday); ?>;
                var bookingCutoffPassedToday = <?php echo $calendarCutoffPassedToday ? 'true' : 'false'; ?>;

                function pad(value) { return String(value).padStart(2, '0'); }
                function toIsoDate(date) {
                    return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate());
                }
                function fromIsoDate(value) {
                    var parts = (value || '').split('-').map(Number);
                    return parts.length === 3 && parts.every(function(part) { return Number.isFinite(part); })
                        ? new Date(parts[0], parts[1] - 1, parts[2])
                        : null;
                }
                function isBookingCutoffPassed(date) {
                    return toIsoDate(date) === calendarToday && bookingCutoffPassedToday;
                }
                function appointmentHolidayName(iso) {
                    var parts = String(iso || '').split('-');
                    if (parts.length !== 3) return '';
                    var recurringHolidays = {
                        '01-01': "New Year's Day",
                        '12-25': 'Christmas Day',
                        '12-30': 'Rizal Day',
                        '12-31': 'Last Day of the Year'
                    };
                    return recurringHolidays[parts[1] + '-' + parts[2]] || '';
                }
                function isPatientBookedDate(iso) {
                    return Object.prototype.hasOwnProperty.call(appointmentSlotData.patientBookedDates || {}, iso);
                }
                function setCalendarWarning(show) {
                    if (calendarWarning) calendarWarning.hidden = !show;
                }
                function appointmentSlotInfo(date) {
                    var iso = toIsoDate(date);
                    var patientBooked = isPatientBookedDate(iso);
                    if (iso < dateInput.min) {
                        return { booked: 0, limit: 0, remaining: 0, open: false, full: false, patientBooked: patientBooked, label: 'Past', scheduleText: '' };
                    }
                    if (isBookingCutoffPassed(date)) {
                        return { booked: 0, limit: 0, remaining: 0, open: false, full: false, patientBooked: patientBooked, label: 'Booking closed after 5:00 PM', scheduleText: '' };
                    }
                    var holidayName = appointmentHolidayName(iso);
                    if (holidayName) {
                        return { booked: 0, limit: 0, remaining: 0, open: false, full: false, patientBooked: patientBooked, label: 'Holiday: ' + holidayName, holidayName: holidayName, scheduleText: '' };
                    }
                    var phpDayOfWeek = date.getDay() === 0 ? 7 : date.getDay();
                    var type = typeSelect.value;
                    var booked = 0;
                    var limit = 0;
                    var open = date.getDay() !== 0;
                    var label = open ? 'Open' : 'Closed';
                    var scheduleText = '';
                    if (type === 'ultrasound') {
                        booked = Number(appointmentSlotData.ultrasound[iso] || 0);
                        limit = Number(appointmentSlotData.ultrasoundLimit || 0);
                        open = date.getDay() === 3 || date.getDay() === 6;
                        label = open ? 'Open' : 'Closed';
                    } else if (type === 'consultation') {
                        var selectedDoctorId = doctorSelect.value || '';
                        var doctorSlots = appointmentSlotData.doctorSlots[phpDayOfWeek] || [];
                        if (selectedDoctorId) doctorSlots = doctorSlots.filter(function(slot) { return String(slot.id) === String(selectedDoctorId); });
                        booked = selectedDoctorId
                            ? Number((appointmentSlotData.doctorDayCounts[selectedDoctorId] || {})[iso] || 0)
                            : Number(appointmentSlotData.consultation[iso] || 0);
                        limit = selectedDoctorId ? Number(appointmentSlotData.doctorLimit || 0) : Number(appointmentSlotData.consultationLimit || 0);
                        open = doctorSlots.length > 0;
                        label = open ? 'Open' : 'No doctor schedule';
                        if (doctorSlots.length > 0) scheduleText = doctorSlots[0].start + ' - ' + doctorSlots[0].end;
                    } else {
                        booked = Number(appointmentSlotData.lab[iso] || 0);
                        limit = Number(appointmentSlotData.labLimit || 0);
                        label = open ? 'Open' : 'Clinic closed';
                    }
                    var full = limit > 0 && booked >= limit;
                    if (full) label = 'Full';
                    return { booked: booked, limit: limit, remaining: Math.max(0, limit - booked), open: open, full: full, patientBooked: patientBooked, label: label, holidayName: '', scheduleText: scheduleText };
                }
                function dateCanBeSelected(date) {
                    var iso = toIsoDate(date);
                    if (iso < dateInput.min || isBookingCutoffPassed(date) || isPatientBookedDate(iso)) return false;
                    var slotInfo = appointmentSlotInfo(date);
                    return slotInfo.open && !slotInfo.full;
                }
                function renderProgressiveCalendar() {
                    var year = calendarViewDate.getFullYear();
                    var month = calendarViewDate.getMonth();
                    var firstDay = new Date(year, month, 1).getDay();
                    var daysInMonth = new Date(year, month + 1, 0).getDate();
                    var todayMonth = new Date();
                    todayMonth.setDate(1);
                    if (calendarDraftValue && isPatientBookedDate(calendarDraftValue)) {
                        calendarDraftValue = '';
                        calendarConfirm.disabled = true;
                    }
                    calendarMonth.textContent = calendarViewDate.toLocaleDateString('en-US', { month: 'long', year: 'numeric' });
                    calendarPrev.disabled = calendarViewDate <= todayMonth;
                    var selectedDate = fromIsoDate(calendarDraftValue);
                    if (selectedDate) {
                        var selectedInfo = appointmentSlotInfo(selectedDate);
                        calendarSelected.textContent = selectedDate.toLocaleDateString('en-US', { month: 'long', day: 'numeric', year: 'numeric' });
                        calendarSelectedStatus.textContent = selectedInfo.full ? 'Fully booked' : (selectedInfo.open ? selectedInfo.remaining + ' slots left' : selectedInfo.label);
                    } else {
                        calendarSelected.textContent = 'Choose a date';
                        calendarSelectedStatus.textContent = 'Select a date';
                    }
                    calendarGrid.innerHTML = '';
                    for (var blank = 0; blank < firstDay; blank += 1) {
                        var empty = document.createElement('span');
                        empty.className = 'progressive-calendar-empty';
                        empty.setAttribute('aria-hidden', 'true');
                        calendarGrid.appendChild(empty);
                    }
                    for (var day = 1; day <= daysInMonth; day += 1) {
                        var date = new Date(year, month, day);
                        var dateValue = toIsoDate(date);
                        var slotInfo = appointmentSlotInfo(date);
                        var dayButton = document.createElement('button');
                        dayButton.type = 'button';
                        var dayNumber = document.createElement('span');
                        dayNumber.textContent = day;
                        var dayStatus = document.createElement('small');
                        if (slotInfo.patientBooked && dateValue >= dateInput.min) {
                            dayStatus.textContent = 'Already booked';
                            dayButton.title = 'You already have an appointment on this date.';
                        } else if (dateValue < dateInput.min) {
                            dayStatus.textContent = 'Past';
                            dayButton.title = 'Past date';
                        } else if (isBookingCutoffPassed(date)) {
                            dayStatus.textContent = 'Closed';
                            dayButton.title = 'Booking closed after 5:00 PM';
                        } else {
                            dayStatus.textContent = slotInfo.open
                                ? (slotInfo.full ? 'Full' : slotInfo.booked + '/' + slotInfo.limit + ' booked')
                                : (slotInfo.holidayName ? 'Holiday' : 'Closed');
                            dayButton.title = slotInfo.open
                                ? (slotInfo.full ? 'Fully booked' : slotInfo.remaining + ' appointment slots remaining' + (slotInfo.scheduleText ? ' | ' + slotInfo.scheduleText : ''))
                                : slotInfo.label;
                        }
                        dayButton.appendChild(dayNumber);
                        dayButton.appendChild(dayStatus);
                        dayButton.dataset.date = dateValue;
                        dayButton.dataset.patientBooked = slotInfo.patientBooked ? '1' : '0';
                        dayButton.disabled = !dateCanBeSelected(date) && !slotInfo.patientBooked;
                        dayButton.classList.toggle('is-open', slotInfo.open && !slotInfo.full);
                        dayButton.classList.toggle('is-full', slotInfo.full);
                        dayButton.classList.toggle('is-closed', !slotInfo.open);
                        dayButton.classList.toggle('is-patient-booked', slotInfo.patientBooked && dateValue >= dateInput.min);
                        if (dateValue === toIsoDate(new Date())) dayButton.classList.add('is-today');
                        if (dateValue === calendarDraftValue) dayButton.classList.add('is-selected');
                        dayButton.addEventListener('click', function() {
                            if (this.dataset.patientBooked === '1') {
                                calendarDraftValue = '';
                                calendarConfirm.disabled = true;
                                setCalendarWarning(true);
                                renderProgressiveCalendar();
                                return;
                            }
                            calendarDraftValue = this.dataset.date;
                            calendarConfirm.disabled = false;
                            setCalendarWarning(false);
                            renderProgressiveCalendar();
                        });
                        calendarGrid.appendChild(dayButton);
                    }
                    if (typeSelect.value === 'ultrasound') {
                        calendarHelp.textContent = 'Ultrasound appointments are available on Wednesday and Saturday.';
                    } else if (typeSelect.value === 'package' || typeSelect.value === 'individual') {
                        calendarHelp.textContent = 'Choose an available clinic date from Monday to Saturday.';
                    } else {
                        calendarHelp.textContent = 'Choose an available date for your doctor appointment.';
                    }
                }
                function openProgressiveCalendar() {
                    if (dateInput.disabled) return;
                    calendarDraftValue = dateInput.value || '';
                    if (isPatientBookedDate(calendarDraftValue)) {
                        dateInput.value = '';
                        calendarDraftValue = '';
                        setCalendarWarning(true);
                    } else {
                        setCalendarWarning(false);
                    }
                    calendarConfirm.disabled = !calendarDraftValue;
                    var selectedDate = fromIsoDate(calendarDraftValue);
                    calendarViewDate = selectedDate || new Date();
                    calendarViewDate.setDate(1);
                    renderProgressiveCalendar();
                    calendarModal.classList.add('is-open');
                    calendarModal.setAttribute('aria-hidden', 'false');
                    document.body.classList.add('modal-open');
                    calendarClose.focus();
                }
                function closeProgressiveCalendar() {
                    calendarModal.classList.remove('is-open');
                    calendarModal.setAttribute('aria-hidden', 'true');
                    document.body.classList.remove('modal-open');
                }

                function updateDateLabel() {
                    if (!dateInput.value) {
                        dateLabel.textContent = 'Choose Date';
                        dateTrigger.classList.remove('has-value');
                        if (dateHint) dateHint.textContent = 'Click to choose a date';
                        return;
                    }
                    var parts = dateInput.value.split('-');
                    var selectedDate = new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]));
                    dateLabel.textContent = selectedDate.toLocaleDateString('en-US', { month: 'long', day: 'numeric', year: 'numeric' });
                    dateTrigger.classList.add('has-value');
                    if (dateHint) dateHint.textContent = 'Date selected';
                }

                function clearSelectedDate() {
                    dateInput.value = '';
                    calendarDraftValue = '';
                    calendarConfirm.disabled = true;
                    updateDateLabel();
                }

                function setError(message) {
                    errorBox.textContent = message || '';
                    errorBox.classList.toggle('is-visible', !!message);
                }
                function formatPeso(amount) {
                    return 'PHP ' + Number(amount || 0).toLocaleString('en-US', { minimumFractionDigits: 0, maximumFractionDigits: 2 });
                }
                function updateSelectionSummaries() {
                    var selectedPackage = form.querySelector('input[name="package_id"]:checked');
                    if (selectedPackage) {
                        packageSummary.hidden = false;
                        packageSelectedName.textContent = selectedPackage.getAttribute('data-name') || 'Selected package';
                        packageTotal.textContent = formatPeso(selectedPackage.getAttribute('data-price'));
                    } else {
                        packageSummary.hidden = true;
                        packageSelectedName.textContent = '';
                        packageTotal.textContent = 'PHP 0';
                    }

                    var selectedTests = Array.from(form.querySelectorAll('input[name="service_ids[]"]:checked'));
                    var total = selectedTests.reduce(function(sum, input) { return sum + Number(input.getAttribute('data-price') || 0); }, 0);
                    individualSummary.hidden = selectedTests.length === 0;
                    individualSelectedCount.textContent = selectedTests.length + (selectedTests.length === 1 ? ' selected test' : ' selected tests');
                    individualTotal.textContent = formatPeso(total);
                    individualSelectedItems.innerHTML = '';
                    selectedTests.forEach(function(input) {
                        var row = input.closest('.progressive-service-row');
                        var name = row ? row.querySelector('label strong') : null;
                        var item = document.createElement('div');
                        item.className = 'progressive-selected-item';
                        var label = document.createElement('span');
                        label.textContent = name ? name.textContent : 'Laboratory test';
                        var price = document.createElement('strong');
                        price.textContent = formatPeso(input.getAttribute('data-price'));
                        var remove = document.createElement('button');
                        remove.type = 'button';
                        remove.className = 'progressive-selected-remove';
                        remove.textContent = 'Remove';
                        remove.addEventListener('click', function() {
                            input.checked = false;
                            updateSelectionSummaries();
                            updatePanels();
                        });
                        item.appendChild(label);
                        item.appendChild(price);
                        item.appendChild(remove);
                        individualSelectedItems.appendChild(item);
                    });
                }
                packageRemove.addEventListener('click', function() {
                    var selectedPackage = form.querySelector('input[name="package_id"]:checked');
                    if (!selectedPackage) return;
                    selectedPackage.checked = false;
                    updatePanels();
                });
                function filterServices(searchId, categoryId, listId) {
                    var search = document.getElementById(searchId);
                    var category = document.getElementById(categoryId);
                    var query = (search ? search.value : '').toLowerCase().trim();
                    var selectedCategory = category ? category.value : '';
                    document.querySelectorAll('#' + listId + ' [data-progressive-service]').forEach(function(row) {
                        var matchesQuery = !query || (row.getAttribute('data-search') || '').indexOf(query) !== -1;
                        var matchesCategory = !selectedCategory || row.getAttribute('data-category') === selectedCategory;
                        row.classList.toggle('is-hidden', !(matchesQuery && matchesCategory));
                    });
                }
                function updateDoctorOptions() {
                    var specialty = specialtySelect.value.toLowerCase().trim();
                    var previousDoctor = doctorSelect.value;
                    doctorSelect.disabled = !specialty;
                    var selectedSpecialties = specialty.split('/').map(function(item) {
                        return item.replace(/^\s*(?:and|&)\s+/i, '').trim();
                    }).filter(Boolean);
                    Array.from(doctorSelect.options).forEach(function(option) {
                        if (!option.value) return;
                        var specialties = (option.getAttribute('data-specialty') || '').toLowerCase().split('/').map(function(item) {
                            return item.replace(/^\s*(?:and|&)\s+/i, '').trim();
                        }).filter(Boolean);
                        var exactMatch = selectedSpecialties.length === specialties.length
                            && selectedSpecialties.every(function(selected) { return specialties.indexOf(selected) !== -1; });
                        option.hidden = !specialty || !exactMatch;
                    });
                    var selectedOption = doctorSelect.options[doctorSelect.selectedIndex];
                    doctorSelect.value = previousDoctor && selectedOption && !selectedOption.hidden ? previousDoctor : '';
                }
                function hasSelectedService(type) {
                    if (type === 'package') return !!form.querySelector('input[name="package_id"]:checked');
                    if (type === 'individual') return !!form.querySelector('input[name="service_ids[]"]:checked');
                    if (type === 'consultation') return !!specialtySelect.value && !!doctorSelect.value;
                    return type === 'ultrasound';
                }
                function updatePanels() {
                    var type = typeSelect.value;
                    document.querySelectorAll('[data-progressive-panel]').forEach(function(panel) {
                        panel.classList.toggle('is-active', panel.getAttribute('data-progressive-panel') === type);
                    });
                    specialtySelect.disabled = type !== 'consultation';
                    document.querySelectorAll('input[name="package_id"]').forEach(function(input) { input.disabled = type !== 'package'; });
                    document.querySelectorAll('input[name="service_ids[]"]').forEach(function(input) { input.disabled = type !== 'individual'; });
                    if (type !== 'consultation') {
                        doctorSelect.disabled = true;
                        doctorSelect.value = '';
                    } else {
                        updateDoctorOptions();
                    }
                    var canSchedule = !!type && hasSelectedService(type);
                    schedule.classList.toggle('is-active', canSchedule);
                    dateInput.disabled = !canSchedule;
                    dateInput.required = canSchedule;
                    dateTrigger.disabled = !canSchedule;
                    updateSelectionSummaries();
                    if (!calendarModal.classList.contains('is-open')) renderProgressiveCalendar();
                }
                function focusActivePanel() {
                    var activePanel = document.querySelector('[data-progressive-panel="' + typeSelect.value + '"]');
                    if (!activePanel) return;
                    activePanel.setAttribute('tabindex', '-1');
                    window.setTimeout(function() {
                        activePanel.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        activePanel.focus({ preventScroll: true });
                    }, 40);
                }
                typeSelect.addEventListener('change', function() { setError(''); clearSelectedDate(); updatePanels(); focusActivePanel(); });
                specialtySelect.addEventListener('change', function() { setError(''); clearSelectedDate(); doctorSelect.value = ''; updateDoctorOptions(); updatePanels(); });
                doctorSelect.addEventListener('change', function() { setError(''); clearSelectedDate(); updatePanels(); });
                dateInput.addEventListener('change', updateDateLabel);
                dateTrigger.addEventListener('click', openProgressiveCalendar);
                calendarClose.addEventListener('click', closeProgressiveCalendar);
                calendarCancel.addEventListener('click', closeProgressiveCalendar);
                calendarPrev.addEventListener('click', function() {
                    if (calendarViewDate <= new Date(new Date().getFullYear(), new Date().getMonth(), 1)) return;
                    calendarViewDate.setMonth(calendarViewDate.getMonth() - 1);
                    renderProgressiveCalendar();
                });
                calendarNext.addEventListener('click', function() {
                    calendarViewDate.setMonth(calendarViewDate.getMonth() + 1);
                    renderProgressiveCalendar();
                });
                calendarConfirm.addEventListener('click', function() {
                    if (!calendarDraftValue || isPatientBookedDate(calendarDraftValue)) {
                        setCalendarWarning(true);
                        calendarConfirm.disabled = true;
                        return;
                    }
                    dateInput.value = calendarDraftValue;
                    updateDateLabel();
                    closeProgressiveCalendar();
                });
                calendarModal.addEventListener('click', function(event) {
                    if (event.target === calendarModal) closeProgressiveCalendar();
                });
                document.addEventListener('keydown', function(event) {
                    if (event.key === 'Escape' && calendarModal.classList.contains('is-open')) closeProgressiveCalendar();
                });
                form.querySelectorAll('input[name="package_id"]').forEach(function(input) {
                    input.addEventListener('change', function() {
                        if (input.checked) {
                            form.querySelectorAll('input[name="package_id"]').forEach(function(packageInput) {
                                if (packageInput !== input) packageInput.checked = false;
                            });
                        }
                        updatePanels();
                    });
                });
                form.querySelectorAll('input[name="service_ids[]"]').forEach(function(input) { input.addEventListener('change', updatePanels); });
                [['progressivePackageSearch', 'progressivePackageCategory', 'progressivePackageList'], ['progressiveIndividualSearch', 'progressiveIndividualCategory', 'progressiveIndividualList']].forEach(function(config) {
                    var search = document.getElementById(config[0]);
                    var category = document.getElementById(config[1]);
                    if (search) search.addEventListener('input', function() { filterServices(config[0], config[1], config[2]); });
                    if (category) category.addEventListener('change', function() { filterServices(config[0], config[1], config[2]); });
                });
                form.addEventListener('submit', function(event) {
                    var type = typeSelect.value;
                    var message = '';
                    if (!type) message = 'Please select an appointment type.';
                    else if (type === 'consultation' && !specialtySelect.value) message = 'Please select a doctor specialization.';
                    else if (type === 'consultation' && !doctorSelect.value) message = 'Please select a doctor.';
                    else if (type === 'package' && !form.querySelector('input[name="package_id"]:checked')) message = 'Please select a package.';
                    else if (type === 'individual' && !form.querySelector('input[name="service_ids[]"]:checked')) message = 'Please select at least one laboratory test.';
                    else if (!dateInput.value || dateInput.disabled) message = 'Please select an appointment date.';
                    if (message) { event.preventDefault(); setError(message); errorBox.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
                });
                updateDateLabel();
                updatePanels();
            })();
            </script>
        <?php elseif ($step === 2): ?>
            <div class="info-box">
                <strong>Step 2.</strong>
                <?php
                if ($bk['type'] === 'consultation') {
                    echo 'Choose the doctor specialization for your consultation.';
                } elseif ($bk['type'] === 'package') {
                    echo 'Choose one package. The final payment is made at the clinic.';
                } else {
                    echo 'Choose one or more individual tests. Use search or category filter to find services faster.';
                }
                ?>
            </div>
            <form method="post" action="book_appointment" id="formChooseServices"<?php echo $bk['type'] === 'consultation' ? ' novalidate' : ''; ?>>
                <input type="hidden" name="booking_action" value="choose_services">
                <?php if ($bk['type'] === 'consultation'): ?>
                    <?php if (empty($consultationSpecialties)): ?>
                        <p>No doctor specializations are available yet. Please contact the clinic.</p>
                    <?php else: ?>
                        <div class="doctor-directory">
                            <div class="doctor-directory-head">
                                <div>
                                    <span>Step 2</span>
                                    <strong>Choose specialization</strong>
                                </div>
                                <small>Select the specialty first, then choose your preferred doctor.</small>
                            </div>
                            <div class="selection-grid">
                                <?php foreach ($consultationSpecialties as $idx => $specialty): ?>
                                    <?php
                                    $specialtyId = 'specialty' . $idx;
                                    $doctorCount = count(array_filter(
                                        $bookingDoctors,
                                        static fn (array $doctor): bool => consultationDoctorMatchesSpecialty($doctor, (string) $specialty)
                                    ));
                                    ?>
                                    <div>
                                        <input
                                            class="selection-radio"
                                            type="radio"
                                            name="consultation_specialty"
                                            id="<?php echo htmlspecialchars($specialtyId); ?>"
                                            value="<?php echo htmlspecialchars((string) $specialty, ENT_QUOTES, 'UTF-8'); ?>"
                                            <?php echo $selectedSpecialty === $specialty ? 'checked' : ''; ?>
                                            required
                                        >
                                        <label class="selection-card" for="<?php echo htmlspecialchars($specialtyId); ?>">
                                            <strong><?php echo htmlspecialchars((string) $specialty); ?></strong>
                                            <span><?php echo $doctorCount; ?> doctor<?php echo $doctorCount === 1 ? '' : 's'; ?> available</span>
                                        </label>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <div class="doc-list-actions">
                                <button type="submit" class="btn-primary">Next: choose doctor</button>
                            </div>
                        </div>
                    <?php endif; ?>
                <?php elseif ($bk['type'] === 'package'): ?>
                    <?php if (empty($groupedPackages)): ?>
                        <p>No packages are available yet. Please contact the clinic staff.</p>
                    <?php else: ?>
                        <div class="svc-toolbar">
                            <div>
                                <label for="pkgSearch">Search</label>
                                <input type="search" id="pkgSearch" placeholder="Search package..." autocomplete="off">
                            </div>
                            <div>
                                <label for="pkgCatFilter">Category</label>
                                <select id="pkgCatFilter">
                                    <option value="">All categories</option>
                                    <?php foreach (array_keys($groupedPackages) as $c): ?>
                                        <option value="<?php echo htmlspecialchars($c); ?>"><?php echo htmlspecialchars($c); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="svc-summary" id="pkgSummary" aria-live="polite">
                            <strong>Summary:</strong> <span id="pkgSummaryText">No package selected</span>
                        </div>
                        <div class="service-list" id="pkgListWrap">
                            <?php foreach ($groupedPackages as $catName => $svcs): ?>
                                <div class="cat-block" data-category="<?php echo htmlspecialchars($catName); ?>">
                                    <h3 class="cat-heading"><?php echo htmlspecialchars($catName); ?></h3>
                                    <?php foreach ($svcs as $svc):
                                        $sid = (int) $svc['id'];
                                        $needle = strtolower($svc['name'] . ' ' . $catName . ' ' . ($svc['included_tests'] ?? ''));
                                        ?>
                                        <div class="service-row pkg-row" data-search="<?php echo htmlspecialchars($needle, ENT_QUOTES, 'UTF-8'); ?>" data-cat="<?php echo htmlspecialchars($catName, ENT_QUOTES, 'UTF-8'); ?>">
                                            <input type="checkbox" name="package_id" value="<?php echo $sid; ?>" id="pkg<?php echo $sid; ?>" class="pkg-cb"
                                                data-name="<?php echo htmlspecialchars($svc['name'], ENT_QUOTES, 'UTF-8'); ?>"
                                                data-opd="<?php echo (float) $svc['opd_price']; ?>"
                                                <?php echo (count($bk['service_ids']) === 1 && (int) $bk['service_ids'][0] === $sid) ? 'checked' : ''; ?>>
                                            <label for="pkg<?php echo $sid; ?>">
                                                <strong><?php echo htmlspecialchars($svc['name']); ?></strong>
                                                <?php if (!empty($svc['included_tests'])): ?>
                                                    <br><small style="color:#666;"><?php echo htmlspecialchars($svc['included_tests']); ?></small>
                                                <?php endif; ?>
                                            </label>
                                            <span class="price-tag">PHP <?php echo number_format((float) $svc['opd_price'], 0); ?></span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                <?php else: ?>
                    <?php if (empty($groupedIndividual)): ?>
                        <p>No individual tests are available yet. Please contact the clinic staff.</p>
                    <?php else: ?>
                        <div class="svc-toolbar">
                            <div>
                                <label for="indSearch">Search</label>
                                <input type="search" id="indSearch" placeholder="Search test or category..." autocomplete="off">
                            </div>
                            <div>
                                <label for="indCatFilter">Category</label>
                                <select id="indCatFilter">
                                    <option value="">All categories</option>
                                    <?php foreach (array_keys($groupedIndividual) as $c): ?>
                                        <option value="<?php echo htmlspecialchars($c); ?>"><?php echo htmlspecialchars($c); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="svc-summary" id="indSummary" aria-live="polite">
                            <strong>Summary:</strong> <span id="indCount">0</span> test(s) | Estimated total: <span id="indSubOpd">PHP 0</span>
                        </div>
                        <div class="service-list" id="indListWrap">
                            <?php foreach ($groupedIndividual as $catName => $svcs): ?>
                                <div class="cat-block" data-category="<?php echo htmlspecialchars($catName); ?>">
                                    <h3 class="cat-heading"><?php echo htmlspecialchars($catName); ?></h3>
                                    <?php foreach ($svcs as $svc):
                                        $sid = (int) $svc['id'];
                                        $home = $svc['home_service_price'];
                                        $homeNum = ($home !== null && $home !== '') ? (float) $home : '';
                                        $needle = strtolower($svc['name'] . ' ' . $catName);
                                        ?>
                                        <div class="service-row ind-row" data-search="<?php echo htmlspecialchars($needle, ENT_QUOTES, 'UTF-8'); ?>" data-cat="<?php echo htmlspecialchars($catName, ENT_QUOTES, 'UTF-8'); ?>">
                                            <input type="checkbox" name="service_ids[]" value="<?php echo $sid; ?>" id="t<?php echo $sid; ?>" class="ind-cb"
                                                data-opd="<?php echo (float) $svc['opd_price']; ?>"
                                                data-home="<?php echo $homeNum !== '' ? htmlspecialchars((string) $homeNum, ENT_QUOTES, 'UTF-8') : ''; ?>"
                                                <?php echo in_array($sid, array_map('intval', $bk['service_ids']), true) ? 'checked' : ''; ?>>
                                            <label for="t<?php echo $sid; ?>">
                                                <strong><?php echo htmlspecialchars($svc['name']); ?></strong>
                                            </label>
                                            <div class="price-cols">
                                                <span>PHP <?php echo number_format((float) $svc['opd_price'], 0); ?></span>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if (in_array($bk['type'], ['package', 'individual'], true)): ?>
                    <button type="submit" class="btn-primary">Next: view details</button>
                <?php endif; ?>
            </form>
            <?php if ($bk['type'] === 'consultation'): ?>
                <div class="doctor-required-modal" id="specializationRequiredModal" aria-hidden="true">
                    <div class="doctor-required-dialog" role="dialog" aria-modal="true" aria-labelledby="specializationRequiredTitle">
                        <div class="doctor-required-head">
                            <div class="doctor-required-icon" aria-hidden="true">!</div>
                            <h3 id="specializationRequiredTitle">Choose a specialization first</h3>
                        </div>
                        <div class="doctor-required-body">
                            <p>Please select a doctor specialization before continuing to choose a doctor.</p>
                        </div>
                        <div class="doctor-required-actions">
                            <button type="button" class="doctor-required-close" id="specializationRequiredClose">Close</button>
                            <button type="button" class="doctor-required-choose" id="specializationRequiredChoose">Choose specialization</button>
                        </div>
                    </div>
                </div>
                <script>
                (function() {
                    var form = document.getElementById('formChooseServices');
                    var modal = document.getElementById('specializationRequiredModal');
                    var closeButton = document.getElementById('specializationRequiredClose');
                    var chooseButton = document.getElementById('specializationRequiredChoose');
                    if (!form || !modal) return;
                    function setSpecializationModal(open) {
                        modal.classList.toggle('is-open', open);
                        modal.setAttribute('aria-hidden', open ? 'false' : 'true');
                        document.body.style.overflow = open ? 'hidden' : '';
                        if (open && chooseButton) chooseButton.focus();
                    }
                    form.addEventListener('submit', function(event) {
                        if (!form.querySelector('input[name="consultation_specialty"]:checked')) {
                            event.preventDefault();
                            setSpecializationModal(true);
                        }
                    });
                    if (closeButton) closeButton.addEventListener('click', function() { setSpecializationModal(false); });
                    if (chooseButton) chooseButton.addEventListener('click', function() {
                        setSpecializationModal(false);
                        var firstSpecialty = form.querySelector('input[name="consultation_specialty"]');
                        if (firstSpecialty) {
                            firstSpecialty.closest('div').scrollIntoView({ behavior: 'smooth', block: 'center' });
                            firstSpecialty.focus();
                        }
                    });
                    modal.addEventListener('click', function(event) {
                        if (event.target === modal) setSpecializationModal(false);
                    });
                    document.addEventListener('keydown', function(event) {
                        if (event.key === 'Escape' && modal.classList.contains('is-open')) setSpecializationModal(false);
                    });
                })();
                </script>
            <?php endif; ?>
            <script>
            (function() {
                function norm(s) { return (s || '').toLowerCase().trim(); }
                function filterRows(searchEl, catEl, rowSel, catBlockSel) {
                    var q = norm(searchEl && searchEl.value);
                    var cat = catEl && catEl.value;
                    document.querySelectorAll(rowSel).forEach(function(row) {
                        var ok = true;
                        if (cat && row.getAttribute('data-cat') !== cat) ok = false;
                        if (ok && q && row.getAttribute('data-search').indexOf(q) === -1) ok = false;
                        row.classList.toggle('hidden', !ok);
                    });
                    document.querySelectorAll(catBlockSel).forEach(function(block) {
                        var vis = !!block.querySelector(rowSel + ':not(.hidden)');
                        block.style.display = vis ? '' : 'none';
                    });
                }
                var pkgSearch = document.getElementById('pkgSearch');
                var pkgCat = document.getElementById('pkgCatFilter');
                if (pkgSearch && pkgCat) {
                    function updPkgSummary() {
                        var r = document.querySelector('.pkg-cb:checked');
                        var el = document.getElementById('pkgSummaryText');
                        if (!el) return;
                        if (!r) { el.textContent = 'No package selected'; return; }
                        var opd = r.getAttribute('data-opd');
                        el.textContent = r.getAttribute('data-name') + ' - PHP ' + Number(opd).toLocaleString();
                    }
                    pkgSearch.addEventListener('input', function() { filterRows(pkgSearch, pkgCat, '.pkg-row', '.cat-block'); });
                    pkgCat.addEventListener('change', function() { filterRows(pkgSearch, pkgCat, '.pkg-row', '.cat-block'); });
                    document.querySelectorAll('.pkg-cb').forEach(function(r) {
                        r.addEventListener('change', function() {
                            if (r.checked) {
                                document.querySelectorAll('.pkg-cb').forEach(function(other) {
                                    if (other !== r) other.checked = false;
                                });
                            }
                            updPkgSummary();
                        });
                    });
                    updPkgSummary();
                }
                var indSearch = document.getElementById('indSearch');
                var indCat = document.getElementById('indCatFilter');
                if (indSearch && indCat) {
                    function indTotals() {
                        var opd = 0, home = 0, n = 0;
                        document.querySelectorAll('.ind-cb:checked').forEach(function(cb) {
                            n++;
                            opd += parseFloat(cb.getAttribute('data-opd')) || 0;
                            var h = cb.getAttribute('data-home');
                            if (h !== '') home += parseFloat(h) || 0;
                        });
                        var c = document.getElementById('indCount');
                        var o = document.getElementById('indSubOpd');
                        var hEl = document.getElementById('indSubHome');
                        if (c) c.textContent = n;
                        if (o) o.textContent = 'PHP ' + opd.toLocaleString(undefined, {minimumFractionDigits: 0, maximumFractionDigits: 0});
                        if (hEl) hEl.textContent = 'PHP ' + home.toLocaleString(undefined, {minimumFractionDigits: 0, maximumFractionDigits: 0});
                    }
                    indSearch.addEventListener('input', function() { filterRows(indSearch, indCat, '.ind-row', '.cat-block'); });
                    indCat.addEventListener('change', function() { filterRows(indSearch, indCat, '.ind-row', '.cat-block'); });
                    document.querySelectorAll('.ind-cb').forEach(function(cb) { cb.addEventListener('change', indTotals); });
                    indTotals();
                }
            })();
            </script>
            <a href="book_appointment?step_back=1" class="btn-secondary" style="margin-top:12px;display:inline-block;">Back</a>
            <a href="book_appointment?reset=1" class="btn-secondary" style="margin-top:12px;display:inline-block;">Start over</a>

        <?php elseif ($step === 3): ?>
            <div class="info-box">
                <strong>Step 3.</strong>
                <?php echo $bk['type'] === 'consultation'
                    ? 'Choose a doctor for ' . htmlspecialchars($selectedSpecialty) . '.'
                    : 'Review the selected services and prices. Payment is made at the clinic.'; ?>
            </div>
            <?php if ($bk['type'] === 'consultation'): ?>
                <form method="post" action="book_appointment" id="doctorSelectionForm" novalidate>
                    <input type="hidden" name="booking_action" value="choose_doctor">
                    <?php if (empty($consultationDoctorsForSpecialty)): ?>
                        <p>No doctors are available for this specialization yet. Please choose another specialization.</p>
                    <?php else: ?>
                        <div class="doctor-directory">
                            <div class="doctor-directory-head">
                                <div>
                                    <span>Step 3</span>
                                    <strong>Choose doctor</strong>
                                </div>
                                <small><?php echo htmlspecialchars($selectedSpecialty); ?> schedule will be used in the next step.</small>
                            </div>
                            <div class="doc-grid">
                                <?php foreach ($consultationDoctorsForSpecialty as $doctor): ?>
                                    <?php $doctorInputId = 'doctor' . (int) $doctor['id']; ?>
                                    <div>
                                        <input
                                            class="selection-radio"
                                            type="radio"
                                            name="doctor_id"
                                            id="<?php echo htmlspecialchars($doctorInputId); ?>"
                                            value="<?php echo (int) $doctor['id']; ?>"
                                            <?php echo (int) ($bk['doctor_id'] ?? 0) === (int) $doctor['id'] ? 'checked' : ''; ?>
                                            required
                                        >
                                        <label class="doc-card" for="<?php echo htmlspecialchars($doctorInputId); ?>">
                                            <span class="doc-avatar" aria-hidden="true">
                                                <svg viewBox="0 0 24 24">
                                                    <path d="M12 5v14"></path>
                                                    <path d="M5 12h14"></path>
                                                    <path d="M7 4h10a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2Z"></path>
                                                </svg>
                                            </span>
                                            <span class="doc-copy">
                                                <span class="doc-badge"><?php echo htmlspecialchars((string) ($doctor['specialty'] ?: 'General Doctor')); ?></span>
                                                <span class="doc-card-name"><?php echo htmlspecialchars((string) $doctor['full_name']); ?></span>
                                                <span class="doc-specialty"><?php echo nl2br(htmlspecialchars((string) ($doctor['clinic_hours'] ?? ''))); ?></span>
                                            </span>
                                        </label>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <div class="doc-list-actions">
                                <button type="submit" class="btn-primary">Next: select schedule</button>
                            </div>
                        </div>
                    <?php endif; ?>
                </form>
                <div class="doctor-required-modal" id="doctorRequiredModal" aria-hidden="true">
                    <div class="doctor-required-dialog" role="dialog" aria-modal="true" aria-labelledby="doctorRequiredTitle">
                        <div class="doctor-required-head">
                            <div class="doctor-required-icon" aria-hidden="true">!</div>
                            <h3 id="doctorRequiredTitle">Choose a doctor first</h3>
                        </div>
                        <div class="doctor-required-body">
                            <p>Please select your preferred doctor before continuing to choose an appointment schedule.</p>
                        </div>
                        <div class="doctor-required-actions">
                            <button type="button" class="doctor-required-close" id="doctorRequiredClose">Close</button>
                            <button type="button" class="doctor-required-choose" id="doctorRequiredChoose">Choose a doctor</button>
                        </div>
                    </div>
                </div>
                <script>
                (function() {
                    var form = document.getElementById('doctorSelectionForm');
                    var modal = document.getElementById('doctorRequiredModal');
                    var closeButton = document.getElementById('doctorRequiredClose');
                    var chooseButton = document.getElementById('doctorRequiredChoose');
                    if (!form || !modal) return;
                    function setDoctorModal(open) {
                        modal.classList.toggle('is-open', open);
                        modal.setAttribute('aria-hidden', open ? 'false' : 'true');
                        if (open && chooseButton) chooseButton.focus();
                    }
                    form.addEventListener('submit', function(event) {
                        if (!form.querySelector('input[name="doctor_id"]:checked')) {
                            event.preventDefault();
                            setDoctorModal(true);
                        }
                    });
                    if (closeButton) closeButton.addEventListener('click', function() { setDoctorModal(false); });
                    if (chooseButton) chooseButton.addEventListener('click', function() {
                        setDoctorModal(false);
                        var firstDoctor = form.querySelector('input[name="doctor_id"]');
                        if (firstDoctor) firstDoctor.focus();
                    });
                    modal.addEventListener('click', function(event) {
                        if (event.target === modal) setDoctorModal(false);
                    });
                    document.addEventListener('keydown', function(event) {
                        if (event.key === 'Escape' && modal.classList.contains('is-open')) setDoctorModal(false);
                    });
                })();
                </script>
            <?php else: ?>
                <?php foreach ($selectedServices as $svc): ?>
                    <div class="detail-block">
                        <h4><?php echo htmlspecialchars($svc['name']); ?></h4>
                        <p><?php echo nl2br(htmlspecialchars($svc['description'] ?? '')); ?></p>
                        <?php if (!empty($svc['included_tests'])): ?>
                            <p><strong>Included tests:</strong> <?php echo htmlspecialchars($svc['included_tests']); ?></p>
                        <?php endif; ?>
                        <p class="price-tag">Price: PHP <?php echo number_format((float) $svc['opd_price'], 2); ?></p>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>

            <?php if ($bk['type'] !== 'consultation'): ?>
            <form method="post" action="book_appointment">
                <input type="hidden" name="booking_action" value="set_channel">
                <input type="hidden" name="price_channel" value="opd">
                <?php if ($bk['type'] !== 'ultrasound'): ?>
                    <p style="font-size:1.1rem;margin:16px 0;"><strong>Total:</strong> <span class="price-tag">PHP <?php echo number_format($displayTotal, 2); ?></span></p>
                <?php endif; ?>
                <button type="submit" class="btn-primary">Next: choose date</button>
            </form>
            <?php endif; ?>
            <a href="book_appointment?step_back=1" class="btn-secondary" style="margin-top:12px;display:inline-block;">Back</a>

        <?php elseif ($step === 4): ?>
            <?php
            $selectedSlotsLeft = null;
            $selectedOpenLabel = '';
            if ($bk['appointment_date'] !== '') {
                $selectedDow = (int) date('N', strtotime($bk['appointment_date']));
                if ($bk['type'] === 'consultation') {
                    $selectedDoctorIdForCard = $selectedDoctor ? (int) $selectedDoctor['id'] : 0;
                    $selectedBooked = $selectedDoctorIdForCard > 0
                        ? (int) ($calendarDoctorDayCounts[$selectedDoctorIdForCard][$bk['appointment_date']] ?? 0)
                        : (int) ($calendarConsultationDayCounts[$bk['appointment_date']] ?? 0);
                    $selectedSlotsLeft = max(0, $doctorDailyLimit - $selectedBooked);
                    $selectedOpenLabel = $selectedDoctor && !empty($calendarDoctorSlotsByDow[$selectedDow] ?? []) ? 'Open' : 'Closed';
                } else {
                    $selectedLimit = $bk['type'] === 'ultrasound' ? $ultrasoundDailyLimit : $labDailyLimit;
                    $selectedCounts = $bk['type'] === 'ultrasound' ? $calendarUltrasoundDayCounts : $calendarLabDayCounts;
                    $selectedBooked = (int) ($selectedCounts[$bk['appointment_date']] ?? 0);
                    $selectedSlotsLeft = max(0, $selectedLimit - $selectedBooked);
                    $selectedOpenLabel = ($bk['type'] === 'ultrasound'
                        ? appointment_ultrasound_is_available_date($bk['appointment_date'])
                        : ($selectedDow >= 1 && $selectedDow <= 6)) ? 'Open' : 'Closed';
                }
            }
            ?>
            <div class="schedule-hero">
                <span class="schedule-hero-icon" aria-hidden="true">□</span>
                <div>
                    <strong><?php echo $bk['type'] === 'ultrasound' ? 'Step 2 - Appointment schedule' : 'Step 4 - Appointment schedule'; ?></strong>
                    <p>
                        <?php if ($bk['type'] === 'consultation' && $selectedDoctor): ?>
                            Choose an available schedule for <?php echo htmlspecialchars((string) $selectedDoctor['full_name']); ?>.
                        <?php elseif ($bk['type'] === 'consultation'): ?>
                            Choose an open clinic date for your consultation.
                        <?php elseif ($bk['type'] === 'ultrasound'): ?>
                            Choose an open clinic date for your ultrasound appointment.
                        <?php else: ?>
                            Choose an open clinic date for your laboratory visit.
                        <?php endif; ?>
                    </p>
                </div>
            </div>
            <form method="post" action="book_appointment" id="scheduleForm">
                <input type="hidden" name="booking_action" id="booking_action_field" value="set_schedule">
                <input type="hidden" name="appointment_date" id="appointment_date" value="<?php echo htmlspecialchars($bk['appointment_date']); ?>">
                <div class="schedule-card">
                    <div class="schedule-layout">
                        <button type="button" class="mobile-date-picker-trigger" id="mobileDatePickerOpen" aria-controls="mobileCalendarModal" aria-expanded="false">
                            <span class="mobile-date-picker-copy">
                                <small>Appointment date</small>
                                <strong id="mobileSelectedDateText"><?php echo $bk['appointment_date'] !== '' ? date('F j, Y', strtotime($bk['appointment_date'])) : 'Choose a date'; ?></strong>
                            </span>
                            <span class="mobile-date-picker-action">Choose date</span>
                        </button>
                        <div class="mobile-calendar-modal<?php echo $calendarPickerOpen ? ' is-open' : ''; ?>" id="mobileCalendarModal" aria-hidden="<?php echo $calendarPickerOpen ? 'false' : 'true'; ?>">
                            <div class="mobile-calendar-dialog" role="dialog" aria-modal="true" aria-labelledby="mobileCalendarTitle">
                                <div class="mobile-calendar-dialog-head">
                                    <strong id="mobileCalendarTitle">Choose an appointment date</strong>
                                    <button type="button" class="mobile-calendar-close" id="mobileDatePickerClose" aria-label="Close calendar">&times;</button>
                                </div>
                                <div class="mobile-calendar-dialog-body">
                        <div class="mini-calendar" aria-label="Appointment calendar">
                            <div class="mini-calendar-head">
                                <div class="mini-calendar-title">
                                    <a href="book_appointment?calendar_month=<?php echo urlencode($calendarPrevMonth); ?>&amp;calendar_picker=1" aria-label="Previous month" class="calendar-nav">&lsaquo;</a>
                                    <strong><?php echo htmlspecialchars($calendarMonthLabel); ?></strong>
                                    <a href="book_appointment?calendar_month=<?php echo urlencode($calendarNextMonth); ?>&amp;calendar_picker=1" aria-label="Next month" class="calendar-nav">&rsaquo;</a>
                                </div>
                                <div class="selected-date-card">
                                    <span class="selected-date-icon" aria-hidden="true">□</span>
                                    <div class="selected-date-copy">
                                        <span>Selected Date</span>
                                        <strong id="selectedDateText"><?php echo $bk['appointment_date'] !== '' ? date('F j, Y (D)', strtotime($bk['appointment_date'])) : 'Choose a date'; ?></strong>
                                        <span class="selected-date-pill" id="selectedDateStatus" <?php echo $bk['appointment_date'] === '' ? 'hidden' : ''; ?>><?php echo htmlspecialchars($selectedOpenLabel); ?></span>
                                        <span class="selected-date-slots" id="selectedDateSlots" <?php echo $bk['appointment_date'] === '' ? 'hidden' : ''; ?>><?php echo (int) $selectedSlotsLeft; ?> slots left</span>
                                    </div>
                                </div>
                            </div>
                            <div class="cal-grid" id="appointmentCalendar">
                                <?php foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $dow): ?>
                                    <div class="cal-dow"><?php echo $dow; ?></div>
                                <?php endforeach; ?>
                                <?php for ($blank = 0; $blank < $calendarFirstWeekday; $blank++): ?>
                                    <div class="cal-empty"></div>
                                <?php endfor; ?>
                                <?php for ($day = 1; $day <= $calendarDaysInMonth; $day++): ?>
                                    <?php
                                    $dateValue = $calendarMonthStart->format('Y-m-') . str_pad((string) $day, 2, '0', STR_PAD_LEFT);
                                    $patientAlreadyBooked = isset($calendarPatientBookedDates[$dateValue]);
                                    $dateDayOfWeek = (int) date('N', strtotime($dateValue));
                                    $isConsultationSchedule = $bk['type'] === 'consultation';
                                    $isUltrasoundSchedule = $bk['type'] === 'ultrasound';
                                    $dateBookingCutoffPassed = $dateValue === $calendarToday && $calendarCutoffPassedToday;
                                    $holidayName = appointment_holiday_name($dateValue);
                                    $doctorSlots = $holidayName === null ? ($calendarDoctorSlotsByDow[$dateDayOfWeek] ?? []) : [];
                                    $doctorAvailable = $holidayName === null && $isConsultationSchedule && $selectedDoctor && !empty($doctorSlots);
                                    $clinicOpen = $holidayName === null && ($isConsultationSchedule
                                        ? $doctorAvailable
                                        : ($isUltrasoundSchedule ? appointment_ultrasound_is_available_date($dateValue) : ($dateDayOfWeek >= 1 && $dateDayOfWeek <= 6)));
                                    if ($dateBookingCutoffPassed) {
                                        $clinicOpen = false;
                                    }
                                    $selectedDoctorIdForCalendar = $selectedDoctor ? (int) $selectedDoctor['id'] : 0;
                                    $consultationBooked = $selectedDoctorIdForCalendar > 0
                                        ? (int) ($calendarDoctorDayCounts[$selectedDoctorIdForCalendar][$dateValue] ?? 0)
                                        : (int) ($calendarConsultationDayCounts[$dateValue] ?? 0);
                                    $consultationLimit = $doctorDailyLimit;
                                    $consultationFull = $consultationBooked >= $consultationLimit;
                                    $consultationCapacityRows = [[
                                        'doctor' => $selectedDoctor ? (string) $selectedDoctor['full_name'] : 'Doctor consultations',
                                        'specialty' => $selectedDoctor ? (string) ($selectedDoctor['specialty'] ?: 'General consultation') : 'Doctor consultation',
                                        'booked' => $consultationBooked,
                                        'remaining' => max(0, $consultationLimit - $consultationBooked),
                                        'limit' => $consultationLimit,
                                        'full' => $consultationFull || !$doctorAvailable,
                                    ]];
                                    $capacityServiceLimit = $isUltrasoundSchedule ? $ultrasoundDailyLimit : $labDailyLimit;
                                    $capacityServiceCounts = $isUltrasoundSchedule ? $calendarUltrasoundDayCounts : $calendarLabDayCounts;
                                    $labBooked = (int) ($capacityServiceCounts[$dateValue] ?? 0);
                                    $labFull = $bk['type'] !== 'consultation' && $labBooked >= $capacityServiceLimit;
                                    $labCapacityRows = [[
                                        'doctor' => $bk['type'] === 'ultrasound' ? 'Ultra sound appointment slots' : 'Laboratory appointment slots',
                                        'specialty' => $bk['type'] === 'package'
                                            ? 'Package deals'
                                            : ($bk['type'] === 'ultrasound' ? 'Ultra sound' : 'Individual laboratory tests'),
                                        'booked' => $labBooked,
                                        'remaining' => max(0, $capacityServiceLimit - $labBooked),
                                        'limit' => $capacityServiceLimit,
                                        'full' => (bool) $labFull,
                                    ]];
                                    $capacityRows = $bk['type'] === 'consultation' ? $consultationCapacityRows : $labCapacityRows;
                                    $capacityBooked = $bk['type'] === 'consultation' ? $consultationBooked : $labBooked;
                                    $capacityLimit = $bk['type'] === 'consultation' ? $consultationLimit : $capacityServiceLimit;
                                    $capacityFull = $bk['type'] === 'consultation' ? $consultationFull : $labFull;
                                    $classes = ['cal-day'];
                                    if ($dateValue === $calendarToday) {
                                        $classes[] = 'is-today';
                                    }
                                    if ($dateValue === $calendarSelected) {
                                        $classes[] = 'is-selected';
                                    }
                                    if ($clinicOpen) {
                                        $classes[] = 'is-clinic-open';
                                    }
                                    if ($doctorAvailable) {
                                        $classes[] = 'has-doctor';
                                    }
                                    if (!$clinicOpen) {
                                        $classes[] = 'is-closed';
                                    }
                                    if ($capacityFull) {
                                        $classes[] = 'is-fully-booked';
                                    }
                                    if ($isConsultationSchedule && !$doctorAvailable) {
                                        $classes[] = 'is-unavailable';
                                    }
                                    if ($patientAlreadyBooked && $dateValue >= $calendarToday) {
                                        $classes[] = 'is-patient-booked';
                                    }
                                    $disabled = ($dateValue < $calendarToday || $dateBookingCutoffPassed || ($isConsultationSchedule ? !$doctorAvailable : !$clinicOpen)) && !($patientAlreadyBooked && $dateValue >= $calendarToday);
                                    ?>
                                    <button
                                        type="button"
                                        class="<?php echo implode(' ', $classes); ?>"
                                        data-date="<?php echo htmlspecialchars($dateValue); ?>"
                                        data-selectable="<?php echo ($patientAlreadyBooked || $dateBookingCutoffPassed || !$clinicOpen || $capacityFull || ($isConsultationSchedule && !$doctorAvailable)) ? '0' : '1'; ?>"
                                        data-patient-booked="<?php echo $patientAlreadyBooked ? '1' : '0'; ?>"
                                        data-capacity-date="<?php echo htmlspecialchars($dateValue); ?>"
                                        data-capacity-doctors="<?php echo htmlspecialchars(json_encode($capacityRows, JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8'); ?>"
                                        data-capacity-booked="<?php echo $capacityBooked; ?>"
                                        data-capacity-limit="<?php echo $capacityLimit; ?>"
                                        data-slots-left="<?php echo max(0, $capacityLimit - $capacityBooked); ?>"
                                        data-open-label="<?php echo $clinicOpen && !$capacityFull ? 'Open' : ($capacityFull ? 'Full' : 'Closed'); ?>"
                                        data-capacity-all-full="<?php echo $capacityFull ? '1' : '0'; ?>"
                                        <?php echo $disabled ? ' disabled' : ''; ?>
                                    >
                                        <span class="cal-date-number"><?php echo $day; ?></span>
                                        <div class="calendar-events">
                                            <?php if ($patientAlreadyBooked && $dateValue >= $calendarToday): ?>
                                                <small class="patient-booked-event">Already booked</small>
                                            <?php elseif ($clinicOpen && $dateValue >= $calendarToday): ?>
                                                <small class="clinic-hours-event">
                                                    <span class="clinic-hours-label"><?php echo $bk['type'] === 'consultation' ? 'Doctor schedule' : 'Clinic open'; ?></span>
                                                    <?php if ($bk['type'] === 'consultation' && !empty($doctorSlots[0])): ?>
                                                        <span><?php echo htmlspecialchars($doctorSlots[0]['start'] . ' - ' . $doctorSlots[0]['end']); ?></span>
                                                    <?php endif; ?>
                                                </small>
                                                <?php if ($bk['type'] === 'consultation'): ?>
                                                    <small class="capacity-event<?php echo $consultationFull ? ' is-full' : ''; ?>">
                                                        <strong><?php echo $consultationFull ? 'Fully booked' : $consultationBooked . '/' . $consultationLimit . ' booked'; ?></strong>
                                                        <span><?php echo max(0, $consultationLimit - $consultationBooked); ?> slots remaining</span>
                                                    </small>
                                                <?php else: ?>
                                                <small class="capacity-event<?php echo $labFull ? ' is-full' : ''; ?>">
                                                    <strong><?php echo $labFull ? 'Fully booked' : $labBooked . '/' . $capacityServiceLimit . ' booked'; ?></strong>
                                                    <span><?php echo max(0, $capacityServiceLimit - $labBooked); ?> appointment slots remaining</span>
                                                </small>
                                                <?php endif; ?>
                                            <?php elseif (!$clinicOpen && $dateValue >= $calendarToday): ?>
                                                <small class="clinic-closed-event"><?php echo $dateBookingCutoffPassed ? 'Booking closed after 5:00 PM' : ($holidayName !== null ? 'Holiday: ' . htmlspecialchars($holidayName) : ($bk['type'] === 'consultation' ? 'Doctor not available' : ($bk['type'] === 'ultrasound' ? 'Ultra sound unavailable' : 'Clinic closed'))); ?></small>
                                            <?php endif; ?>
                                        </div>
                                    </button>
                                <?php endfor; ?>
                            </div>
                            <p class="calendar-booked-warning" id="calendarBookedWarning" role="alert" hidden>You already have an appointment on this date. Please choose another date.</p>
                        </div>
                                </div>
                                <div class="mobile-calendar-dialog-actions">
                                    <button type="button" class="mobile-calendar-confirm" id="mobileDatePickerConfirm" disabled>Use this date</button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <button type="submit" class="btn-primary" id="btnScheduleNext"><?php echo $bk['type'] === 'ultrasound' ? 'Next: confirm' : 'Next: review and confirm'; ?></button>
            </form>
            <div class="date-required-modal" id="dateRequiredModal" aria-hidden="true">
                <div class="date-required-dialog" role="dialog" aria-modal="true" aria-labelledby="dateRequiredTitle">
                    <div class="date-required-head">
                        <div class="date-required-icon" aria-hidden="true">!</div>
                        <h3 id="dateRequiredTitle">Choose a date first</h3>
                    </div>
                    <div class="date-required-body">
                        <p>Please select an available appointment date before continuing to review and confirm your request.</p>
                    </div>
                    <div class="date-required-actions">
                        <button type="button" class="date-required-close" id="dateRequiredClose">Close</button>
                        <button type="button" class="date-required-choose" id="dateRequiredChoose">Choose a date</button>
                    </div>
                </div>
            </div>

            <script>
            (function() {
                var form = document.getElementById('scheduleForm');
                var actionField = document.getElementById('booking_action_field');
                var dateInp = document.getElementById('appointment_date');
                var btnNext = document.getElementById('btnScheduleNext');
                var calendar = document.getElementById('appointmentCalendar');
                var selectedDateCard = document.querySelector('.selected-date-card');
                var selectedDateText = document.getElementById('selectedDateText');
                var selectedDateStatus = document.getElementById('selectedDateStatus');
                var selectedDateSlots = document.getElementById('selectedDateSlots');
                var calendarBookedWarning = document.getElementById('calendarBookedWarning');
                var mobilePicker = document.getElementById('mobileCalendarModal');
                var mobilePickerOpen = document.getElementById('mobileDatePickerOpen');
                var mobilePickerClose = document.getElementById('mobileDatePickerClose');
                var mobilePickerConfirm = document.getElementById('mobileDatePickerConfirm');
                var mobileSelectedDateText = document.getElementById('mobileSelectedDateText');
                var dateRequiredModal = document.getElementById('dateRequiredModal');
                var dateRequiredClose = document.getElementById('dateRequiredClose');
                var dateRequiredChoose = document.getElementById('dateRequiredChoose');
                if (!form || !actionField || !dateInp || !calendar) return;

                function formatDateLabel(value) {
                    if (!value) return 'Choose a date';
                    var parts = value.split('-');
                    if (parts.length !== 3) return value;
                    var dt = new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]));
                    return dt.toLocaleDateString('en-US', { month: 'long', day: 'numeric', year: 'numeric', weekday: 'short' }).replace(/^([^,]+), (.+)$/, '$2 ($1)');
                }
                function setMobilePicker(open) {
                    if (!mobilePicker) return;
                    mobilePicker.classList.toggle('is-open', open);
                    mobilePicker.setAttribute('aria-hidden', open ? 'false' : 'true');
                    if (mobilePickerOpen) mobilePickerOpen.setAttribute('aria-expanded', open ? 'true' : 'false');
                    if (open && mobilePickerClose) {
                        mobilePickerClose.focus();
                    } else if (!open && mobilePickerOpen) {
                        mobilePickerOpen.focus();
                    }
                }
                function setDateRequiredModal(open) {
                    if (!dateRequiredModal) return;
                    dateRequiredModal.classList.toggle('is-open', open);
                    dateRequiredModal.setAttribute('aria-hidden', open ? 'false' : 'true');
                    if (open && dateRequiredChoose) {
                        dateRequiredChoose.focus();
                    }
                }
                function setCalendarBookedWarning(show) {
                    if (calendarBookedWarning) calendarBookedWarning.hidden = !show;
                }
                function updateView() {
                    var currentDay = dateInp.value ? calendar.querySelector('.cal-day[data-date="' + dateInp.value + '"]') : null;
                    if (currentDay && currentDay.getAttribute('data-patient-booked') === '1') {
                        dateInp.value = '';
                        currentDay = null;
                        setCalendarBookedWarning(true);
                    }
                    if (selectedDateText) {
                        selectedDateText.textContent = formatDateLabel(dateInp.value);
                    }
                    if (mobileSelectedDateText) {
                        mobileSelectedDateText.textContent = formatDateLabel(dateInp.value);
                    }
                    if (mobilePickerConfirm) {
                        mobilePickerConfirm.disabled = !dateInp.value;
                    }
                    var selectedDay = dateInp.value ? calendar.querySelector('.cal-day[data-date="' + dateInp.value + '"]') : null;
                    if (selectedDateStatus) {
                        selectedDateStatus.hidden = !selectedDay;
                        selectedDateStatus.textContent = selectedDay ? (selectedDay.getAttribute('data-open-label') || 'Open') : '';
                    }
                    if (selectedDateSlots) {
                        selectedDateSlots.hidden = !selectedDay;
                        selectedDateSlots.textContent = selectedDay ? ((selectedDay.getAttribute('data-slots-left') || '0') + ' slots left') : '';
                    }
                    calendar.querySelectorAll('.cal-day').forEach(function(day) {
                        day.classList.toggle('is-selected', day.getAttribute('data-date') === dateInp.value);
                    });
                }

                calendar.querySelectorAll('.cal-day').forEach(function(day) {
                    day.addEventListener('click', function() {
                        if (day.getAttribute('data-patient-booked') === '1') {
                            dateInp.value = '';
                            setCalendarBookedWarning(true);
                            updateView();
                            return;
                        }
                        if (day.disabled) return;
                        if (
                            typeof window.openDoctorCapacity === 'function'
                            && day.hasAttribute('data-capacity-date')
                            && day.getAttribute('data-capacity-all-full') === '1'
                        ) {
                            window.openDoctorCapacity(day);
                            return;
                        }
                        if (day.getAttribute('data-selectable') === '0') {
                            return;
                        }
                        dateInp.value = day.getAttribute('data-date') || '';
                        setCalendarBookedWarning(false);
                        selectedDateCard.classList.remove('is-invalid');
                        updateView();
                    });
                });

                if (mobilePickerOpen) {
                    mobilePickerOpen.addEventListener('click', function() { setMobilePicker(true); });
                }
                if (mobilePickerClose) {
                    mobilePickerClose.addEventListener('click', function() { setMobilePicker(false); });
                }
                if (mobilePickerConfirm) {
                    mobilePickerConfirm.addEventListener('click', function() {
                        if (dateInp.value) setMobilePicker(false);
                    });
                }
                if (mobilePicker) {
                    mobilePicker.addEventListener('click', function(event) {
                        if (event.target === mobilePicker) setMobilePicker(false);
                    });
                    document.addEventListener('keydown', function(event) {
                        if (event.key === 'Escape' && mobilePicker.classList.contains('is-open')) {
                            setMobilePicker(false);
                        }
                    });
                    if (mobilePicker.classList.contains('is-open') && mobilePickerOpen) {
                        mobilePickerOpen.setAttribute('aria-expanded', 'true');
                    }
                }
                if (dateRequiredClose) {
                    dateRequiredClose.addEventListener('click', function() { setDateRequiredModal(false); });
                }
                if (dateRequiredChoose) {
                    dateRequiredChoose.addEventListener('click', function() {
                        setDateRequiredModal(false);
                        setMobilePicker(true);
                    });
                }
                if (dateRequiredModal) {
                    dateRequiredModal.addEventListener('click', function(event) {
                        if (event.target === dateRequiredModal) setDateRequiredModal(false);
                    });
                    document.addEventListener('keydown', function(event) {
                        if (event.key === 'Escape' && dateRequiredModal.classList.contains('is-open')) {
                            setDateRequiredModal(false);
                        }
                    });
                }

                if (btnNext) {
                    btnNext.addEventListener('click', function() {
                        actionField.value = 'set_schedule';
                    });
                }
                form.addEventListener('submit', function(event) {
                    actionField.value = 'set_schedule';
                    if (!dateInp.value) {
                        event.preventDefault();
                        selectedDateCard.classList.add('is-invalid');
                        selectedDateText.textContent = 'Choose a date';
                        setDateRequiredModal(true);
                        return;
                    }
                    var selectedDay = calendar.querySelector('.cal-day[data-date="' + dateInp.value + '"]');
                    if (selectedDay && selectedDay.getAttribute('data-patient-booked') === '1') {
                        event.preventDefault();
                        dateInp.value = '';
                        setCalendarBookedWarning(true);
                        updateView();
                        return;
                    }
                    if (selectedDay && selectedDay.getAttribute('data-selectable') === '0') {
                        event.preventDefault();
                        if (typeof window.openDoctorCapacity === 'function') {
                            window.openDoctorCapacity(selectedDay);
                        }
                    }
                });
                updateView();
            })();
            </script>
            <a href="book_appointment?step_back=1" class="btn-secondary" style="margin-top:12px;display:inline-block;">Back</a>

        <?php elseif ($step === 5): ?>
            <div class="info-box">
                <strong><?php echo $bk['type'] === 'ultrasound' ? 'Step 3 - Confirm.' : 'Step 5 - Visit the clinic.'; ?></strong> Review your appointment summary, verify your request, then visit the clinic on your selected schedule.
            </div>
            <table class="summary-table">
                <tr>
                    <td>Appointment type</td>
                    <td>
                        <?php
                        echo $bk['type'] === 'consultation'
                            ? 'Doctor consultation'
                            : ($bk['type'] === 'package'
                                ? 'Laboratory package'
                                : ($bk['type'] === 'ultrasound' ? 'Ultra sound' : 'Individual laboratory tests'));
                        ?>
                    </td>
                </tr>
                <?php if ($bk['type'] === 'consultation' && $selectedDoctor): ?>
                    <tr><td>Doctor</td><td><?php echo htmlspecialchars((string) $selectedDoctor['full_name']); ?></td></tr>
                    <tr><td>Specialty</td><td><?php echo htmlspecialchars((string) ($selectedDoctor['specialty'] ?: 'General consultation')); ?></td></tr>
                <?php elseif ($bk['type'] === 'consultation'): ?>
                    <tr><td>Doctor</td><td>Please choose a doctor</td></tr>
                <?php endif; ?>
                <tr><td>Date</td><td><?php echo htmlspecialchars($bk['appointment_date']); ?></td></tr>
                <?php if ($bk['type'] === 'consultation'): ?>
                    <tr><td>Payment</td><td>Consultation fee paid at clinic</td></tr>
                <?php elseif ($bk['type'] === 'ultrasound'): ?>
                    <tr><td>Payment</td><td>Ultra sound fee paid at clinic</td></tr>
                <?php else: ?>
                    <tr><td><strong>Total (pay at clinic)</strong></td><td><strong>PHP <?php echo number_format($displayTotal, 2); ?></strong></td></tr>
                <?php endif; ?>
            </table>
            <?php if (in_array($bk['type'], ['package', 'individual'], true)): ?>
                <h4 style="margin:16px 0 8px;color:#023e8a;">Selected services</h4>
                <ul style="margin:0;padding-left:20px;color:#444;">
                    <?php foreach ($selectedServices as $svc): ?>
                        <li><?php echo htmlspecialchars($svc['name']); ?> - PHP <?php echo number_format(serviceUnitPrice($svc, 'opd'), 2); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <form method="post" action="book_appointment" id="appointmentConfirmationForm" style="margin-top:24px;">
                <input type="hidden" name="booking_action" value="confirm_booking">
                <div class="review-check">
                    <input type="checkbox" name="appointment_terms_agreed" value="1" id="appointmentTermsCheckbox">
                    <button type="button" class="review-terms-link" id="appointmentTermsOpen">I have reviewed and agree to the appointment request terms.</button>
                </div>
                <button type="submit" class="btn-primary review-submit" id="appointmentSubmit" disabled>Submit appointment request</button>
            </form>
            <a href="book_appointment?step_back=1" class="btn-secondary" style="margin-top:12px;display:inline-block;">Back</a>
        <?php endif; ?>
        <?php endif; ?>

        <?php if ($step === 5 && !$bookingAccessBlocked): ?>
        <div class="appointment-terms-modal" id="appointmentTermsModal" aria-hidden="true">
            <section class="appointment-terms-dialog" role="dialog" aria-modal="true" aria-labelledby="appointmentTermsTitle">
                <div class="appointment-terms-head">
                    <div>
                        <h3 id="appointmentTermsTitle">Appointment Request Confirmation</h3>
                        <p>Please review the following before submitting your appointment request.</p>
                    </div>
                    <button type="button" class="appointment-terms-close" id="appointmentTermsClose" aria-label="Close appointment request terms">&times;</button>
                </div>
                <div class="appointment-terms-body">
                    <ol>
                        <li><strong>Appointment Review</strong><br>Your appointment request will be reviewed by the clinic or assigned doctor.</li>
                        <li><strong>Appointment Status</strong><br>The request will remain <strong>Pending</strong> until it is confirmed.</li>
                        <li><strong>Correct Information</strong><br>Make sure that the selected service, date, time, and contact information are correct.</li>
                        <li><strong>Notifications</strong><br>You may receive appointment updates and reminders through <strong>Email and SMS</strong>.</li>
                        <li><strong>Changes and Cancellation</strong><br>Pending appointments may be edited or cancelled before confirmation.</li>
                    </ol>
                </div>
                <div class="appointment-terms-actions">
                    <button type="button" class="appointment-terms-cancel" id="appointmentTermsCancel">Cancel</button>
                    <button type="button" class="appointment-terms-confirm" id="appointmentTermsUnderstand">I Understand</button>
                </div>
            </section>
        </div>
        <?php endif; ?>

        <div class="capacity-modal" id="doctorCapacityModal" aria-hidden="true">
            <section class="capacity-dialog" role="dialog" aria-modal="true" aria-labelledby="doctorCapacityTitle">
                <div class="capacity-dialog-head">
                    <div>
                        <span>Appointment capacity</span>
                        <h3 id="doctorCapacityTitle">Appointment availability</h3>
                    </div>
                    <button type="button" class="capacity-modal-close" id="doctorCapacityClose" aria-label="Close appointment availability">&times;</button>
                </div>
                <div class="capacity-dialog-body">
                    <div class="capacity-summary">
                        <div class="capacity-stat"><span>Appointments</span><strong id="capacityBooked">0</strong></div>
                        <div class="capacity-stat"><span>Maximum</span><strong id="capacityLimit"><?php echo $bk['type'] === 'consultation' ? $doctorDailyLimit : ($bk['type'] === 'ultrasound' ? $ultrasoundDailyLimit : $labDailyLimit); ?></strong></div>
                        <div class="capacity-stat"><span>Remaining</span><strong id="capacityRemaining"><?php echo $bk['type'] === 'consultation' ? $doctorDailyLimit : ($bk['type'] === 'ultrasound' ? $ultrasoundDailyLimit : $labDailyLimit); ?></strong></div>
                    </div>
                    <div class="capacity-doctors" id="capacityDoctorRows"></div>
                    <p class="capacity-message" id="capacityMessage">Select an available date to continue.</p>
                </div>
            </section>
        </div>
        <?php if ($bookingAccessBlocked): ?>
        <div class="contact-verification-modal" id="contactVerificationModal" role="dialog" aria-modal="true" aria-labelledby="contactVerificationTitle">
            <section class="contact-verification-dialog">
                <div class="contact-verification-head">
                    <div class="contact-verification-icon" aria-hidden="true">!</div>
                    <h3 id="contactVerificationTitle">Verify your contact details</h3>
                </div>
                <div class="contact-verification-body">
                    <p>Please add and verify your email address or mobile number in My Profile before booking an appointment. This lets the clinic send your appointment updates and reminders.</p>
                    <div class="contact-verification-actions">
                        <a href="patients?profile=1" class="contact-verification-primary">Go to My Profile</a>
                    </div>
                </div>
            </section>
        </div>
        <script>document.body.style.overflow = 'hidden';</script>
        <?php endif; ?>
        <?php if ($step === 5 && !$bookingAccessBlocked): ?>
        <script>
        (function() {
            var termsModal = document.getElementById('appointmentTermsModal');
            var termsOpen = document.getElementById('appointmentTermsOpen');
            var termsClose = document.getElementById('appointmentTermsClose');
            var termsCancel = document.getElementById('appointmentTermsCancel');
            var termsUnderstand = document.getElementById('appointmentTermsUnderstand');
            var termsCheckbox = document.getElementById('appointmentTermsCheckbox');
            var submitButton = document.getElementById('appointmentSubmit');
            if (!termsModal || !termsOpen || !termsCheckbox || !submitButton) return;

            function setModal(open) {
                termsModal.classList.toggle('open', open);
                termsModal.setAttribute('aria-hidden', open ? 'false' : 'true');
                document.body.style.overflow = open ? 'hidden' : '';
            }

            function updateSubmitState() {
                submitButton.disabled = !termsCheckbox.checked;
            }

            termsOpen.addEventListener('click', function() { setModal(true); });
            if (termsClose) termsClose.addEventListener('click', function() { setModal(false); });
            if (termsCancel) termsCancel.addEventListener('click', function() { setModal(false); });
            if (termsUnderstand) {
                termsUnderstand.addEventListener('click', function() {
                    termsCheckbox.checked = true;
                    updateSubmitState();
                    setModal(false);
                });
            }
            termsCheckbox.addEventListener('change', updateSubmitState);
            termsModal.addEventListener('click', function(event) {
                if (event.target === termsModal) setModal(false);
            });
            document.addEventListener('keydown', function(event) {
                if (event.key === 'Escape' && termsModal.classList.contains('open')) setModal(false);
            });
            updateSubmitState();
        })();
        </script>
        <?php endif; ?>
        <script>
        (function() {
            var modal = document.getElementById('doctorCapacityModal');
            var closeButton = document.getElementById('doctorCapacityClose');
            var title = document.getElementById('doctorCapacityTitle');
            var bookedEl = document.getElementById('capacityBooked');
            var limitEl = document.getElementById('capacityLimit');
            var remainingEl = document.getElementById('capacityRemaining');
            var rowsEl = document.getElementById('capacityDoctorRows');
            var messageEl = document.getElementById('capacityMessage');
            if (!modal || !closeButton || !title || !rowsEl) return;

            function safeNumber(value) {
                var number = Number(value);
                return Number.isFinite(number) ? number : 0;
            }
            function dateLabel(value) {
                var parts = (value || '').split('-');
                if (parts.length !== 3) return value || 'Appointment date';
                return new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]))
                    .toLocaleDateString('en-US', { weekday:'long', month:'long', day:'numeric', year:'numeric' });
            }
            function closeModal() {
                modal.classList.remove('open');
                modal.setAttribute('aria-hidden', 'true');
                document.body.style.overflow = '';
            }
            window.openDoctorCapacity = function(day) {
                var allFull = day.getAttribute('data-capacity-all-full') === '1';
                if (!allFull) {
                    return;
                }
                var doctors = [];
                try {
                    doctors = JSON.parse(day.getAttribute('data-capacity-doctors') || '[]');
                } catch (error) {
                    doctors = [];
                }
                var booked = safeNumber(day.getAttribute('data-capacity-booked'));
                var limit = safeNumber(day.getAttribute('data-capacity-limit'));
                var remaining = Math.max(0, limit - booked);

                title.textContent = 'Sorry, this day is fully booked';
                bookedEl.textContent = String(booked);
                limitEl.textContent = String(limit);
                remainingEl.textContent = String(remaining);
                rowsEl.innerHTML = '';

                if (!doctors.length) {
                    var empty = document.createElement('div');
                    empty.className = 'capacity-doctor-row is-full';
                    empty.textContent = 'No appointment slots are available on this date.';
                    rowsEl.appendChild(empty);
                } else {
                    doctors.forEach(function(doctor) {
                        var row = document.createElement('div');
                        row.className = 'capacity-doctor-row' + (doctor.full ? ' is-full' : '');
                        var copy = document.createElement('div');
                        copy.className = 'capacity-doctor-copy';
                        var name = document.createElement('strong');
                        name.textContent = doctor.doctor || 'Appointment slots';
                        var detail = document.createElement('span');
                        detail.textContent = (doctor.specialty || 'Clinic schedule') + ' - ' + safeNumber(doctor.booked) + '/' + safeNumber(doctor.limit) + ' booked';
                        copy.appendChild(name);
                        copy.appendChild(detail);
                        var chip = document.createElement('span');
                        chip.className = 'capacity-chip' + (doctor.full ? ' full' : '');
                        chip.textContent = doctor.full ? 'Fully booked' : safeNumber(doctor.remaining) + ' remaining';
                        row.appendChild(copy);
                        row.appendChild(chip);
                        rowsEl.appendChild(row);
                    });
                }

                messageEl.classList.toggle('full', allFull);
                messageEl.textContent = dateLabel(day.getAttribute('data-capacity-date'))
                    + ' has reached the appointment limit. Please choose another available date.';
                modal.classList.add('open');
                modal.setAttribute('aria-hidden', 'false');
                document.body.style.overflow = 'hidden';
            };

            document.querySelectorAll('#startAppointmentCalendar [data-capacity-date]').forEach(function(day) {
                day.addEventListener('click', function() {
                    if (!day.disabled && day.getAttribute('data-capacity-all-full') === '1') {
                        window.openDoctorCapacity(day);
                    }
                });
            });
            closeButton.addEventListener('click', closeModal);
            modal.addEventListener('click', function(event) {
                if (event.target === modal) closeModal();
            });
            document.addEventListener('keydown', function(event) {
                if (event.key === 'Escape' && modal.classList.contains('open')) closeModal();
            });
        })();
        </script>
    </div>
</div>

<?php include 'includes/footer.php'; ?>
