<?php
require_once 'includes/session.php';
checkRole('patient');

require_once 'config/database.php';
require_once 'includes/patient_profile_photo.php';
require_once 'includes/pwd_id.php';
require_once 'includes/doctor_medical_fields.php';
require_once 'includes/password_reset.php';
require_once 'includes/sms.php';
require_once 'includes/patient_notifications.php';
require_once 'includes/clinic_notifications.php';
require_once 'includes/admin_notifications.php';
require_once 'includes/appointment_booking.php';
require_once 'includes/appointment_reschedule.php';
require_once 'includes/clinic_info.php';

$patientCaviteLocationSource = require __DIR__ . '/includes/cavite_locations.php';
$patientCaviteLocations = [];
if (is_array($patientCaviteLocationSource)) {
    foreach ($patientCaviteLocationSource as $locationCity => $locationBarangays) {
        $cityName = trim((string) $locationCity);
        if ($cityName === '' || !is_array($locationBarangays)) {
            continue;
        }
        $patientCaviteLocations[$cityName] = array_values(array_unique(array_filter(array_map(
            static fn ($barangay): string => trim((string) $barangay),
            $locationBarangays
        ), static fn (string $barangay): bool => $barangay !== '')));
    }
}
$patientCaviteCities = array_keys($patientCaviteLocations);
usort($patientCaviteCities, static fn (string $first, string $second): int => strnatcasecmp($first, $second));
$patientCaviteCityLookup = [];
foreach ($patientCaviteCities as $cityOption) {
    $patientCaviteCityLookup[strtolower($cityOption)] = $cityOption;
}

const PATIENT_PROFILE_NAME_PART_MAX = 15;
const PATIENT_PROFILE_MIDDLE_NAME_MAX = 1;
const PATIENT_PROFILE_SUFFIX_MAX = 3;
const PATIENT_PROFILE_VERIFY_SESSION = 'patient_profile_pending_change';

function patient_profile_mask_email(string $email): string {
    $email = trim($email);
    if ($email === '' || strpos($email, '@') === false) {
        return $email;
    }
    [$name, $domain] = explode('@', $email, 2);
    $prefix = substr($name, 0, 2);
    return $prefix . str_repeat('*', max(3, strlen($name) - 2)) . '@' . $domain;
}

function patient_profile_mask_phone(string $phone): string {
    $digits = preg_replace('/\D+/', '', $phone);
    if ($digits === '') {
        return '';
    }
    return str_repeat('*', max(0, strlen($digits) - 4)) . substr($digits, -4);
}

function patient_profile_count_letters(string $value): int {
    if ($value === '') {
        return 0;
    }
    preg_match_all('/\p{L}/u', $value, $matches);
    return count($matches[0] ?? []);
}

function patient_profile_normalize_name_part(string $value, bool $allowSeparators = false, bool $forceUppercase = false): string {
    $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    if ($value === '') {
        return '';
    }

    $pattern = $allowSeparators ? '/[^\p{L}\s\'-]+/u' : '/[^\p{L}]+/u';
    $value = preg_replace($pattern, '', $value) ?? '';
    $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);

    if ($forceUppercase) {
        $value = function_exists('mb_strtoupper') ? mb_strtoupper($value, 'UTF-8') : strtoupper($value);
    }

    return $value;
}

function patient_profile_guess_name_parts(array $row): array {
    $first = trim((string) ($row['first_name'] ?? ''));
    $middle = trim((string) ($row['middle_name'] ?? ''));
    $last = trim((string) ($row['last_name'] ?? ''));
    $suffix = trim((string) ($row['suffix'] ?? ''));
    $full = trim((string) ($row['full_name'] ?? ''));

    if (($first === '' || $last === '') && $full !== '') {
        $tokens = preg_split('/\s+/u', $full) ?: [];
        $tokens = array_values(array_filter(array_map('trim', $tokens), static fn ($token) => $token !== ''));

        if ($tokens !== []) {
            $knownSuffixes = ['JR', 'SR', 'II', 'III', 'IV', 'V', 'VI'];
            $lastToken = strtoupper(preg_replace('/[^\p{L}]/u', '', (string) end($tokens)) ?? '');
            if ($suffix === '' && $lastToken !== '' && in_array($lastToken, $knownSuffixes, true)) {
                $suffix = array_pop($tokens) ?: '';
            }

            if ($first === '' && isset($tokens[0])) {
                $first = (string) $tokens[0];
            }

            if ($last === '' && count($tokens) > 1) {
                $last = (string) array_pop($tokens);
            }

            if ($middle === '' && count($tokens) > 2) {
                $middleTokens = array_slice($tokens, 1, max(0, count($tokens) - 2));
                $middleCandidate = trim(implode(' ', $middleTokens));
                if ($middleCandidate !== '' && preg_match('/\p{L}/u', $middleCandidate, $middleMatch)) {
                    $middle = $middleMatch[0] ?? '';
                }
            }
        }
    }

    return [
        'first_name' => function_exists('mb_convert_case')
            ? mb_convert_case(patient_profile_normalize_name_part($first, true, false), MB_CASE_TITLE, 'UTF-8')
            : ucwords(strtolower(patient_profile_normalize_name_part($first, true, false))),
        'middle_name' => function_exists('mb_strtoupper')
            ? mb_strtoupper(patient_profile_normalize_name_part($middle, false, true), 'UTF-8')
            : strtoupper(patient_profile_normalize_name_part($middle, false, true)),
        'last_name' => function_exists('mb_convert_case')
            ? mb_convert_case(patient_profile_normalize_name_part($last, true, false), MB_CASE_TITLE, 'UTF-8')
            : ucwords(strtolower(patient_profile_normalize_name_part($last, true, false))),
        'suffix' => function_exists('mb_strtoupper')
            ? mb_strtoupper(patient_profile_normalize_name_part($suffix, false, true), 'UTF-8')
            : strtoupper(patient_profile_normalize_name_part($suffix, false, true)),
    ];
}

function patient_profile_build_name_from_parts(array $parts): string {
    return trim(implode(' ', array_filter([
        patientProfileTitleCaseNamePart((string) ($parts['first_name'] ?? ''), true),
        patientProfileUppercaseNamePart((string) ($parts['middle_name'] ?? ''), false),
        patientProfileTitleCaseNamePart((string) ($parts['last_name'] ?? ''), true),
        patientProfileUppercaseNamePart((string) ($parts['suffix'] ?? ''), false),
    ], static fn ($part) => $part !== '')));
}

function patient_profile_pending_change(): ?array {
    $pending = $_SESSION[PATIENT_PROFILE_VERIFY_SESSION] ?? null;
    if (!is_array($pending)) {
        return null;
    }
    if ((int) ($pending['expires_at'] ?? 0) <= time()) {
        unset($_SESSION[PATIENT_PROFILE_VERIFY_SESSION]);
        return null;
    }
    return $pending;
}

function patient_profile_sensitive_delivery(array $currentUserRow, string $newEmail, string $newPhone, bool $emailChanged, bool $phoneChanged): array {
    $currentEmail = trim((string) ($currentUserRow['email'] ?? ''));
    $currentPhone = trim((string) ($currentUserRow['phone'] ?? ''));
    $newEmail = trim($newEmail);
    $newPhone = trim($newPhone);

    if ($phoneChanged) {
        if (clinic_sms_normalize_phone($newPhone) === null) {
            return ['ok' => false, 'error' => 'Enter a valid Philippine mobile number before changing your phone number.'];
        }
        return [
            'ok' => true,
            'channel' => 'sms',
            'email' => '',
            'phone' => $newPhone,
            'masked' => patient_profile_mask_phone($newPhone),
        ];
    }

    if ($emailChanged && $newEmail !== '') {
        return [
            'ok' => true,
            'channel' => 'email',
            'email' => $newEmail,
            'phone' => $newPhone,
            'masked' => patient_profile_mask_email($newEmail),
        ];
    }

    if (filter_var($currentEmail, FILTER_VALIDATE_EMAIL)) {
        return [
            'ok' => true,
            'channel' => 'email',
            'email' => $currentEmail,
            'phone' => $currentPhone,
            'masked' => patient_profile_mask_email($currentEmail),
        ];
    }

    $phoneForSms = clinic_sms_normalize_phone($currentPhone) !== null ? $currentPhone : $newPhone;
    if (clinic_sms_normalize_phone($phoneForSms) !== null) {
        return [
            'ok' => true,
            'channel' => 'sms',
            'email' => '',
            'phone' => $phoneForSms,
            'masked' => patient_profile_mask_phone($phoneForSms),
        ];
    }

    return ['ok' => false, 'error' => 'Add a valid email address or Philippine mobile number before changing your email, phone, or password.'];
}

function patient_profile_email_is_taken(mysqli $conn, int $patientId, string $email): bool {
    $email = clinic_email_canonical($email);
    if ($email === '') {
        return false;
    }
    $stmt = $conn->prepare("SELECT id FROM users WHERE email_canonical = ? AND id <> ? LIMIT 1");
    $stmt->bind_param('si', $email, $patientId);
    $stmt->execute();
    $exists = (bool) $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $exists;
}

function patient_profile_send_sensitive_code(array $delivery, string $name, array $payload): array {
    $code = (string) random_int(100000, 999999);
    $sent = clinic_send_verification_code_with_fallback(
        (string) $delivery['channel'],
        (string) ($delivery['email'] ?? ''),
        (string) ($delivery['phone'] ?? ''),
        $name,
        $code,
        'profile_update'
    );
    if (empty($sent['ok'])) {
        return ['ok' => false, 'error' => $sent['error'] ?? 'Could not send the verification code.'];
    }

    $actualChannel = (string) ($sent['channel'] ?? $delivery['channel']);
    $actualEmail = (string) ($sent['email'] ?? $delivery['email'] ?? '');
    $actualPhone = (string) ($sent['phone'] ?? $delivery['phone'] ?? '');
    $actualMasked = (string) ($sent['masked'] ?? $delivery['masked'] ?? '');
    $_SESSION[PATIENT_PROFILE_VERIFY_SESSION] = [
        'user_id' => (int) ($_SESSION['user_id'] ?? 0),
        'payload' => $payload,
        'code_hash' => password_hash($code, PASSWORD_DEFAULT),
        'expires_at' => time() + 600,
        'attempts' => 0,
        'channel' => $actualChannel,
        'email' => $actualEmail,
        'phone' => $actualPhone,
        'masked' => $actualMasked,
    ];

    return ['ok' => true, 'masked' => $actualMasked];
}

function patient_profile_apply_sensitive_changes(mysqli $conn, int $patientId, array $payload): array {
    if (array_key_exists('email', $payload)) {
        $email = clinic_email_canonical((string) $payload['email']);
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'The pending email address is invalid.'];
        }
        if (patient_profile_email_is_taken($conn, $patientId, $email)) {
            return ['ok' => false, 'error' => 'That email address is already used by another account.'];
        }
        $emailCanonical = $email === '' ? null : $email;
        $emailVerificationSql = $email === '' ? 'email_verified_at = NULL' : 'email_verified_at = NOW()';
        $stmt = $conn->prepare("UPDATE users SET email = ?, email_canonical = ?, {$emailVerificationSql}, profile_updated_at = NOW() WHERE id = ? AND role = 'patient'");
        $stmt->bind_param('ssi', $email, $emailCanonical, $patientId);
        if (!$stmt->execute()) {
            $stmt->close();
            return ['ok' => false, 'error' => 'Could not update the email address.'];
        }
        $stmt->close();
    }

    if (array_key_exists('phone', $payload)) {
        $phone = trim((string) $payload['phone']);
        if (clinic_sms_normalize_phone($phone) === null) {
            return ['ok' => false, 'error' => 'The pending phone number is invalid.'];
        }
        $stmt = $conn->prepare("UPDATE users SET phone = ?, phone_verified_at = NOW(), profile_updated_at = NOW() WHERE id = ? AND role = 'patient'");
        $stmt->bind_param('si', $phone, $patientId);
        if (!$stmt->execute()) {
            $stmt->close();
            return ['ok' => false, 'error' => 'Could not update the phone number.'];
        }
        $stmt->close();
    }

    if (!empty($payload['password_hash'])) {
        $stmt = $conn->prepare("UPDATE users SET password = ? WHERE id = ? AND role = 'patient'");
        $stmt->bind_param('si', $payload['password_hash'], $patientId);
        if (!$stmt->execute()) {
            $stmt->close();
            return ['ok' => false, 'error' => 'Could not update the password.'];
        }
        $stmt->close();
    }

    return ['ok' => true, 'error' => ''];
}

$patientClinicInfo = clinic_info_defaults();
$pageTitle = "Patient Dashboard | " . $patientClinicInfo['clinic_name'];
$currentUser = getCurrentUser();
$pageMessage = $_SESSION['patient_dashboard_message'] ?? '';
$pageError = $_SESSION['patient_dashboard_error'] ?? '';
unset($_SESSION['patient_dashboard_message'], $_SESSION['patient_dashboard_error']);
$profileMessage = '';
$profileError = '';
$profileNoChanges = false;

$conn = getDBConnection();
appointment_init_queue_schema($conn);
appointment_init_cancellation_audit_schema($conn);
$patientClinicInfo = clinic_info_get($conn);
$pageTitle = "Patient Dashboard | " . $patientClinicInfo['clinic_name'];
ensurePatientProfilePhotoColumn($conn);
pwd_id_cleanup_old_pending_files();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['patient_action'] ?? '') === 'cancel_appointment') {
    $wantsJson = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
        || strpos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
    $cancelOk = false;
    $cancelMessage = '';
    $appointmentId = (int) ($_POST['appointment_id'] ?? 0);
    $cancellationReason = trim((string) ($_POST['cancellation_reason'] ?? ''));
    $cancellationDetails = trim((string) ($_POST['cancellation_details'] ?? ''));
    $cancellationDetails = preg_replace('/\s+/', ' ', $cancellationDetails) ?? '';
    if (strlen($cancellationDetails) > 1000) {
        $cancellationDetails = substr($cancellationDetails, 0, 1000);
    }
    if ($appointmentId <= 0) {
        $cancelMessage = 'Invalid appointment.';
        $_SESSION['patient_dashboard_error'] = $cancelMessage;
    } elseif ($cancellationReason === '') {
        $cancelMessage = 'Please add a cancellation reason.';
        $_SESSION['patient_dashboard_error'] = $cancelMessage;
    } elseif (!appointment_cancellation_reason_is_valid($cancellationReason, 'patient')) {
        $cancelMessage = 'Please select a valid cancellation reason.';
        $_SESSION['patient_dashboard_error'] = $cancelMessage;
    } else {
        if ($cancellationReason !== 'Other reason') {
            $cancellationDetails = '';
        }
        $cancelStatus = 'cancelled';
        $cancelledByRole = 'patient';
        $cancelledByUserId = (int) ($currentUser['id'] ?? 0);
        $cancel = $conn->prepare("UPDATE appointments
            SET status = ?, cancellation_reason = ?, cancellation_details = ?, cancelled_by_role = ?,
                cancelled_by_user_id = ?, cancelled_at = NOW()
            WHERE id = ? AND patient_id = ? AND status IN ('pending', 'confirmed')
              AND NOT EXISTS (
                  SELECT 1
                  FROM clinic_queue q
                  WHERE q.appointment_id = appointments.id
                    AND q.status IN ('serving', 'completed')
              )");
        $cancel->bind_param('ssssiii', $cancelStatus, $cancellationReason, $cancellationDetails, $cancelledByRole, $cancelledByUserId, $appointmentId, $currentUser['id']);
        if ($cancel->execute() && $cancel->affected_rows > 0) {
            $cancelOk = true;
            $cancelMessage = 'Appointment cancelled.';
            $queueCancel = $conn->prepare("UPDATE clinic_queue
                SET status = 'cancelled', completed_at = NULL
                WHERE appointment_id = ? AND status IN ('waiting', 'serving')");
            if ($queueCancel) {
                $queueCancel->bind_param('i', $appointmentId);
                $queueCancel->execute();
                $queueCancel->close();
            }
            create_patient_appointment_notification($conn, $appointmentId, 'cancelled');
            create_clinic_appointment_notification($conn, $appointmentId, 'cancelled');
            create_admin_appointment_notification($conn, $appointmentId, 'cancelled');
            appointment_send_cancellation_email($conn, $appointmentId);
            appointment_send_cancellation_sms($conn, $appointmentId);
        } else {
            $cancelMessage = 'This appointment cannot be cancelled.';
            $_SESSION['patient_dashboard_error'] = $cancelMessage;
        }
        $cancel->close();
    }
    $conn->close();
    if ($wantsJson) {
        header('Content-Type: application/json');
        echo json_encode([
            'ok' => $cancelOk,
            'message' => $cancelMessage,
        ]);
        exit();
    }
    header('Location: patients');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['patient_action'] ?? '') === 'mark_notifications_read') {
    mark_patient_notifications_read($conn, (int) $currentUser['id']);
    header('Location: patients?notifications=1');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['profile_verify_submit'])) {
    $verifyAction = (string) ($_POST['profile_verify_submit'] ?? 'verify');
    $pending = patient_profile_pending_change();

    if ($verifyAction === 'cancel') {
        unset($_SESSION[PATIENT_PROFILE_VERIFY_SESSION]);
        $_SESSION['patient_profile_message'] = 'Pending email, phone, or password change cancelled.';
        $conn->close();
        header('Location: patients?profile=1');
        exit;
    }

    if (!$pending || (int) ($pending['user_id'] ?? 0) !== (int) $currentUser['id']) {
        unset($_SESSION[PATIENT_PROFILE_VERIFY_SESSION]);
        $_SESSION['patient_profile_error'] = 'No active verification request was found. Please save your profile again.';
        $conn->close();
        header('Location: patients?profile=1');
        exit;
    }

    if ($verifyAction === 'resend') {
        $delivery = [
            'channel' => (string) ($pending['channel'] ?? 'email'),
            'email' => (string) ($pending['email'] ?? ''),
            'phone' => (string) ($pending['phone'] ?? ''),
            'masked' => (string) ($pending['masked'] ?? ''),
        ];
        $sent = patient_profile_send_sensitive_code($delivery, (string) $currentUser['full_name'], (array) ($pending['payload'] ?? []));
        $_SESSION[$sent['ok'] ? 'patient_profile_message' : 'patient_profile_error'] = $sent['ok']
            ? 'A new verification code was sent to ' . ($sent['masked'] ?: 'your contact') . '.'
            : ($sent['error'] ?? 'Could not resend the verification code.');
        $conn->close();
        header('Location: patients?profile=verify');
        exit;
    }

    $code = preg_replace('/\D+/', '', (string) ($_POST['profile_verification_code'] ?? ''));
    if (!preg_match('/^\d{6}$/', $code)) {
        $_SESSION['patient_profile_error'] = 'Enter the complete 6-digit verification code.';
        $conn->close();
        header('Location: patients?profile=verify');
        exit;
    }

    if ((int) ($pending['attempts'] ?? 0) >= 5) {
        unset($_SESSION[PATIENT_PROFILE_VERIFY_SESSION]);
        $_SESSION['patient_profile_error'] = 'Too many incorrect attempts. Please save your profile again to request a new code.';
        $conn->close();
        header('Location: patients?profile=1');
        exit;
    }

    if (!password_verify($code, (string) ($pending['code_hash'] ?? ''))) {
        $_SESSION[PATIENT_PROFILE_VERIFY_SESSION]['attempts'] = (int) ($pending['attempts'] ?? 0) + 1;
        $_SESSION['patient_profile_error'] = 'Incorrect verification code. Please check the latest code sent to ' . ((string) ($pending['masked'] ?? 'your contact')) . '.';
        $conn->close();
        header('Location: patients?profile=verify');
        exit;
    }

    $applied = patient_profile_apply_sensitive_changes($conn, (int) $currentUser['id'], (array) ($pending['payload'] ?? []));
    if (!$applied['ok']) {
        $_SESSION['patient_profile_error'] = $applied['error'] ?? 'Could not finish the verified profile change.';
        $conn->close();
        header('Location: patients?profile=verify');
        exit;
    }

    unset($_SESSION[PATIENT_PROFILE_VERIFY_SESSION]);
    $_SESSION['patient_profile_message'] = 'Verified. Your email, phone, or password change has been completed.';
    $conn->close();
    header('Location: patients?saved=1');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['profile_action'] ?? '') === 'change_password') {
    $currentPassword = (string) ($_POST['current_password'] ?? '');
    $newPassword = (string) ($_POST['new_password'] ?? '');
    $confirmNewPassword = (string) ($_POST['confirm_new_password'] ?? '');
    $currentProfileStmt = $conn->prepare("SELECT * FROM users WHERE id = ? AND role = 'patient' LIMIT 1");
    $currentProfileStmt->bind_param('i', $currentUser['id']);
    $currentProfileStmt->execute();
    $currentProfileRow = $currentProfileStmt->get_result()->fetch_assoc() ?: [];
    $currentProfileStmt->close();

    if ($currentPassword === '' || $newPassword === '' || $confirmNewPassword === '') {
        $profileError = 'Complete the current password, new password, and confirmation fields.';
    } elseif ($newPassword !== $confirmNewPassword) {
        $profileError = 'New password and confirmation do not match.';
    } elseif (empty($currentProfileRow['password']) || !password_verify($currentPassword, (string) $currentProfileRow['password'])) {
        $profileError = 'Current password is incorrect.';
    } else {
        $passwordErrors = pw_reset_validate_password($newPassword);
        if ($passwordErrors !== []) {
            $profileError = implode(' ', $passwordErrors);
        }
    }

    if ($profileError === '') {
        $pendingSensitivePayload = ['password_hash' => password_hash($newPassword, PASSWORD_DEFAULT)];
        $currentEmail = trim((string) ($currentProfileRow['email'] ?? ''));
        $currentPhone = trim((string) ($currentProfileRow['phone'] ?? ''));
        $delivery = patient_profile_sensitive_delivery($currentProfileRow, $currentEmail, $currentPhone, false, false);
        if (empty($delivery['ok'])) {
            $profileError = $delivery['error'] ?? 'Add a valid email address or mobile number before changing your password.';
        } else {
            $sent = patient_profile_send_sensitive_code($delivery, (string) $currentUser['full_name'], $pendingSensitivePayload);
            if (empty($sent['ok'])) {
                $profileError = $sent['error'] ?? 'Could not send the password verification code.';
            } else {
                $_SESSION['patient_profile_message'] = 'A verification code was sent to ' . ($sent['masked'] ?: 'your contact') . ' to finish changing your password.';
                $conn->close();
                header('Location: patients?profile=verify');
                exit;
            }
        }
    }

    if ($profileError !== '') {
        $_SESSION['patient_profile_error'] = $profileError;
        $conn->close();
        header('Location: patients?profile=1');
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['profile_action'] ?? '') === 'update_profile') {
    $firstName = patient_profile_normalize_name_part((string) ($_POST['first_name'] ?? ''), true, false);
    $middleName = patient_profile_normalize_name_part((string) ($_POST['middle_name'] ?? ''), false, true);
    $lastName = patient_profile_normalize_name_part((string) ($_POST['last_name'] ?? ''), true, false);
    $suffix = patient_profile_normalize_name_part((string) ($_POST['suffix'] ?? ''), false, true);
    $displayName = patientProfileBuildFullNameFromParts([
        'first_name' => $firstName,
        'middle_name' => $middleName,
        'last_name' => $lastName,
        'suffix' => $suffix,
    ]);
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $gender = trim($_POST['gender'] ?? '');
    $dateOfBirth = trim($_POST['date_of_birth'] ?? '');
    $civilStatus = trim($_POST['civil_status'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $province = trim((string) ($_POST['province'] ?? ''));
    $barangay = trim($_POST['barangay'] ?? '');
    $city = trim($_POST['city'] ?? '');
    if ($province === '' && ($city !== '' || $barangay !== '')) {
        $province = 'Cavite';
    }
    $emergencyName = trim($_POST['emergency_contact_name'] ?? '');
    $emergencyRelationship = trim($_POST['emergency_contact_relationship'] ?? '');
    $emergencyNumber = trim($_POST['emergency_contact_number'] ?? '');
    $currentPassword = $_POST['current_password'] ?? '';
    $newPassword = $_POST['new_password'] ?? '';
    $confirmNewPassword = $_POST['confirm_new_password'] ?? '';
    $allowedGenders = ['', 'Male', 'Female'];
    $allowedCivilStatuses = ['', 'Single', 'Married', 'Widowed', 'Separated'];
    $computedAge = '';
    $parsedBirthDate = null;
    $birthDateIsValid = true;
    $currentProfileStmt = $conn->prepare('SELECT * FROM users WHERE id = ? AND role = ? LIMIT 1');
    $patientRole = 'patient';
    $currentProfileStmt->bind_param('is', $currentUser['id'], $patientRole);
    $currentProfileStmt->execute();
    $currentProfileRow = $currentProfileStmt->get_result()->fetch_assoc() ?: [];
    $currentProfileStmt->close();
    // Registered name parts are fixed after account creation.
    $firstName = patient_profile_normalize_name_part((string) ($currentProfileRow['first_name'] ?? ''), true, false);
    $middleName = patient_profile_normalize_name_part((string) ($currentProfileRow['middle_name'] ?? ''), false, true);
    $lastName = patient_profile_normalize_name_part((string) ($currentProfileRow['last_name'] ?? ''), true, false);
    $suffix = patient_profile_normalize_name_part((string) ($currentProfileRow['suffix'] ?? ''), false, true);
    $displayName = patientProfileBuildFullNameFromParts([
        'first_name' => $firstName,
        'middle_name' => $middleName,
        'last_name' => $lastName,
        'suffix' => $suffix,
    ]);
    $currentProfileGenderRaw = trim((string) ($currentProfileRow['gender'] ?? ''));
    $currentProfileGenderValue = strtolower($currentProfileGenderRaw);
    $currentProfileGender = match ($currentProfileGenderValue) {
        'male', 'm', '1' => 'Male',
        'female', 'f', '2' => 'Female',
        default => '',
    };
    // Date of birth is recorded during registration and is not editable from My Profile.
    $dateOfBirth = trim((string) ($currentProfileRow['date_of_birth'] ?? ''));
    $currentEmail = trim((string) ($currentProfileRow['email'] ?? ''));
    $currentPhone = trim((string) ($currentProfileRow['phone'] ?? ''));
    $currentEmailVerified = trim((string) ($currentProfileRow['email_verified_at'] ?? '')) !== '';
    $currentPhoneVerified = trim((string) ($currentProfileRow['phone_verified_at'] ?? '')) !== '';
    $emailChanged = strtolower($email) !== strtolower($currentEmail);
    $phoneChanged = preg_replace('/\D+/', '', $phone) !== preg_replace('/\D+/', '', $currentPhone);
    $passwordChangeRequested = $newPassword !== '' || $confirmNewPassword !== '' || $currentPassword !== '';
    $pendingSensitivePayload = [];
    $removePhoto = ($_POST['remove_profile_photo'] ?? '') === '1';
    $croppedPhoto = trim($_POST['profile_photo_cropped'] ?? '');
    $pwdIdUpload = $_FILES['profile_pwd_id'] ?? null;
    $pwdIdReplacementPendingPath = null;
    $promotedPwdIdPath = null;
    $currentPwdType = trim((string) ($currentProfileRow['pwd_type'] ?? ''));
    $currentPwdIdPath = trim((string) ($currentProfileRow['pwd_id_path'] ?? ''));
    $pwdIdUploadProvided = is_array($pwdIdUpload)
        && (int) ($pwdIdUpload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

    if ($pwdIdUploadProvided) {
        if ($currentPwdType === '') {
            $profileError = 'PWD ID replacement is only available for patients with recorded PWD information.';
        } else {
            $pwdUploadValidation = pwd_id_validate_upload($pwdIdUpload);
            if (!$pwdUploadValidation['ok']) {
                $profileError = (string) ($pwdUploadValidation['error'] ?? 'Please upload a valid PWD ID.');
            } else {
                $pwdIdReplacementPendingPath = pwd_id_store_uploaded_file(
                    $pwdIdUpload,
                    (string) ($pwdUploadValidation['extension'] ?? 'jpg')
                );
                if ($pwdIdReplacementPendingPath === null) {
                    $profileError = 'The new PWD ID could not be saved. Please choose the image again.';
                }
            }
        }
    }

    if ($dateOfBirth !== '') {
        $parsedBirthDate = DateTime::createFromFormat('!Y-m-d', $dateOfBirth);
        $birthDateErrors = DateTime::getLastErrors();
        $birthDateIsValid = $parsedBirthDate instanceof DateTime
            && ($birthDateErrors === false || ($birthDateErrors['warning_count'] === 0 && $birthDateErrors['error_count'] === 0))
            && $parsedBirthDate->format('Y-m-d') === $dateOfBirth;
    }

    if ($firstName === '' || $lastName === '') {
        $profileError = 'First name and last name are required.';
    } elseif (patient_profile_count_letters($firstName) > PATIENT_PROFILE_NAME_PART_MAX) {
        $profileError = 'First name must not exceed ' . PATIENT_PROFILE_NAME_PART_MAX . ' letters.';
    } elseif (patient_profile_count_letters($lastName) > PATIENT_PROFILE_NAME_PART_MAX) {
        $profileError = 'Last name must not exceed ' . PATIENT_PROFILE_NAME_PART_MAX . ' letters.';
    } elseif ($middleName !== '' && patient_profile_count_letters($middleName) !== PATIENT_PROFILE_MIDDLE_NAME_MAX) {
        $profileError = 'Middle name must be exactly ' . PATIENT_PROFILE_MIDDLE_NAME_MAX . ' letter.';
    } elseif ($suffix !== '' && patient_profile_count_letters($suffix) > PATIENT_PROFILE_SUFFIX_MAX) {
        $profileError = 'Suffix must not exceed ' . PATIENT_PROFILE_SUFFIX_MAX . ' letters.';
    } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $profileError = 'Please enter a valid email address.';
    } elseif ($currentEmailVerified && $emailChanged) {
        $profileError = 'Your verified email address cannot be changed.';
    } elseif ($emailChanged && $email !== '' && patient_profile_email_is_taken($conn, (int) $currentUser['id'], $email)) {
        $profileError = 'That email address is already used by another account.';
    } elseif ($phoneChanged && clinic_sms_normalize_phone($phone) === null) {
        $profileError = 'Please enter a valid Philippine mobile number before changing your phone number.';
    } elseif ($currentPhoneVerified && $phoneChanged) {
        $profileError = 'Your verified contact number cannot be changed.';
    } elseif (!in_array($gender, $allowedGenders, true)) {
        $profileError = 'Please choose a valid sex.';
    } elseif ($currentProfileGender !== '' && $gender !== $currentProfileGender) {
        $profileError = 'Your sex cannot be changed after it has been recorded.';
    } elseif ($currentProfileGender === '' && $gender === '') {
        $profileError = 'Please select your sex to complete your profile.';
    } elseif (!in_array($civilStatus, $allowedCivilStatuses, true)) {
        $profileError = 'Please choose a valid civil status.';
    } elseif ($province !== '' && $province !== 'Cavite') {
        $profileError = 'Only Cavite is available as the province.';
    } elseif (($city === '') !== ($barangay === '')) {
        $profileError = 'Please select both city or municipality and barangay.';
    } elseif ($city !== '' && !array_key_exists($city, $patientCaviteLocations)) {
        $profileError = 'Please choose a valid Cavite city or municipality.';
    } elseif ($barangay !== '' && !in_array($barangay, $patientCaviteLocations[$city] ?? [], true)) {
        $profileError = 'Please choose a valid barangay for the selected city or municipality.';
    } elseif (!$birthDateIsValid) {
        $profileError = 'Please enter a valid date of birth.';
    } elseif ($parsedBirthDate instanceof DateTime && $parsedBirthDate > new DateTime('today')) {
        $profileError = 'Date of birth cannot be in the future.';
    } else {
        if ($passwordChangeRequested) {
            if ($newPassword === '' || $confirmNewPassword === '') {
                $profileError = 'Enter and confirm your new password, or leave all password fields blank.';
            } elseif ($currentPassword === '') {
                $profileError = 'Enter your current password to change it.';
            } elseif ($newPassword !== $confirmNewPassword) {
                $profileError = 'New password and confirmation do not match.';
            } elseif (empty($currentProfileRow['password']) || !password_verify($currentPassword, $currentProfileRow['password'])) {
                $profileError = 'Current password is incorrect.';
            } else {
                $passwordErrors = pw_reset_validate_password($newPassword);
                if ($passwordErrors !== []) {
                    $profileError = implode(' ', $passwordErrors);
                }
            }
        }

        if ($profileError === '' && $emailChanged) {
            $pendingSensitivePayload['email'] = $email;
        }
        if ($profileError === '' && $phoneChanged) {
            $pendingSensitivePayload['phone'] = $phone;
        }
        if ($profileError === '' && $passwordChangeRequested) {
            $pendingSensitivePayload['password_hash'] = password_hash($newPassword, PASSWORD_DEFAULT);
        }

        if ($profileError === '') {
            if ($dateOfBirth !== '') {
                $todayDate = new DateTime('today');
                $computedAge = (string) $parsedBirthDate->diff($todayDate)->y;
            }

            $currentFirstName = patient_profile_normalize_name_part((string) ($currentProfileRow['first_name'] ?? ''), true, false);
            $currentMiddleName = patient_profile_normalize_name_part((string) ($currentProfileRow['middle_name'] ?? ''), false, true);
            $currentLastName = patient_profile_normalize_name_part((string) ($currentProfileRow['last_name'] ?? ''), true, false);
            $currentSuffix = patient_profile_normalize_name_part((string) ($currentProfileRow['suffix'] ?? ''), false, true);
            $sameProfileDetails = $firstName === $currentFirstName
                && $middleName === $currentMiddleName
                && $lastName === $currentLastName
                && $suffix === $currentSuffix
                && trim($gender) === trim((string) ($currentProfileRow['gender'] ?? ''))
                && $dateOfBirth === trim((string) ($currentProfileRow['date_of_birth'] ?? ''))
                && $civilStatus === trim((string) ($currentProfileRow['civil_status'] ?? ''))
                && $address === trim((string) ($currentProfileRow['address'] ?? ''))
                && $barangay === trim((string) ($currentProfileRow['barangay'] ?? ''))
                && $city === trim((string) ($currentProfileRow['city'] ?? ''))
                && $emergencyName === trim((string) ($currentProfileRow['emergency_contact_name'] ?? ''))
                && $emergencyRelationship === trim((string) ($currentProfileRow['emergency_contact_relationship'] ?? ''))
                && $emergencyNumber === trim((string) ($currentProfileRow['emergency_contact_number'] ?? ''));

            if ($sameProfileDetails && !$passwordChangeRequested && !$emailChanged && !$phoneChanged && !$removePhoto && $croppedPhoto === '' && $pwdIdReplacementPendingPath === null) {
                $_SESSION['patient_profile_message'] = 'No changes were made to your profile.';
                $_SESSION['patient_profile_no_changes'] = true;
                $conn->close();
                header('Location: patients?saved=1');
                exit;
            }

        $currentPhotoPath = $currentProfileRow['profile_photo'] ?? null;
        $newPhotoPath = $currentPhotoPath;
        $savedPhotoPath = null;

        if ($removePhoto) {
            $newPhotoPath = null;
        } elseif ($croppedPhoto !== '') {
            $savedPhoto = savePatientProfilePhotoFromBase64((int) $currentUser['id'], $croppedPhoto, $currentPhotoPath);
            if ($savedPhoto === null) {
                $profileError = 'Could not save profile photo. Please try a JPG, PNG, or WebP under 3 MB.';
            } else {
                $newPhotoPath = $savedPhoto;
                $savedPhotoPath = $savedPhoto;
            }
        }

        if ($profileError === '') {
            $conn->begin_transaction();
            $result = updatePatientUserProfile($conn, (int) $currentUser['id'], [
                'first_name' => $firstName,
                'middle_name' => $middleName,
                'last_name' => $lastName,
                'suffix' => $suffix,
                'email' => array_key_exists('email', $pendingSensitivePayload) ? $currentEmail : $email,
                'phone' => array_key_exists('phone', $pendingSensitivePayload) ? $currentPhone : $phone,
                'gender' => $gender,
                'date_of_birth' => $dateOfBirth,
                'age' => $computedAge,
                'civil_status' => $civilStatus,
                'address' => $address,
                'barangay' => $barangay,
                'city' => $city,
                'emergency_contact_name' => $emergencyName,
                'emergency_contact_relationship' => $emergencyRelationship,
                'emergency_contact_number' => $emergencyNumber,
            ], $newPhotoPath, $removePhoto);

            if ($result['ok'] && $pwdIdReplacementPendingPath !== null) {
                $promotedPwdIdPath = pwd_id_promote_pending_file($pwdIdReplacementPendingPath);
                if ($promotedPwdIdPath === null) {
                    $result = ['ok' => false, 'error' => 'The new PWD ID could not be finalized. Please choose the image again.'];
                } else {
                    $pwdPathStmt = $conn->prepare("UPDATE users SET pwd_id_path = ?, profile_updated_at = NOW() WHERE id = ? AND role = 'patient'");
                    if (!$pwdPathStmt) {
                        $result = ['ok' => false, 'error' => 'Could not prepare the PWD ID update.'];
                    } else {
                        $pwdPathStmt->bind_param('si', $promotedPwdIdPath, $currentUser['id']);
                        if (!$pwdPathStmt->execute() || $pwdPathStmt->affected_rows < 1) {
                            $result = ['ok' => false, 'error' => 'Could not save the new PWD ID.'];
                        }
                        $pwdPathStmt->close();
                    }
                }
            }

            if ($result['ok'] && $profileError === '') {
                if (!$conn->commit()) {
                    $result = ['ok' => false, 'error' => 'Could not finish saving your profile. Please try again.'];
                }
            }

            if ($result['ok'] && $profileError === '') {
                $savedDisplayName = patientProfileBuildFullNameFromParts([
                    'first_name' => $firstName,
                    'middle_name' => $middleName,
                    'last_name' => $lastName,
                    'suffix' => $suffix,
                ]);
                if ($currentPhotoPath !== $newPhotoPath) {
                    patientDeleteProfilePhotoFile($currentPhotoPath);
                }
                if ($promotedPwdIdPath !== null && $currentPwdIdPath !== '' && $currentPwdIdPath !== $promotedPwdIdPath) {
                    pwd_id_delete_file($currentPwdIdPath);
                }
                $_SESSION['full_name'] = $savedDisplayName !== '' ? $savedDisplayName : $displayName;
                if ($pendingSensitivePayload !== []) {
                    $delivery = patient_profile_sensitive_delivery(
                        $currentProfileRow,
                        $email,
                        $phone,
                        array_key_exists('email', $pendingSensitivePayload),
                        array_key_exists('phone', $pendingSensitivePayload)
                    );
                    if (empty($delivery['ok'])) {
                        $_SESSION['patient_profile_error'] = $delivery['error'] ?? 'Could not prepare profile verification.';
                        $conn->close();
                        header('Location: patients?profile=1');
                        exit;
                    }
                    $sent = patient_profile_send_sensitive_code($delivery, $displayName, $pendingSensitivePayload);
                    if (empty($sent['ok'])) {
                        $_SESSION['patient_profile_error'] = 'Profile details were saved, but the verification code could not be sent. ' . ($sent['error'] ?? 'Please try again.');
                        $conn->close();
                        header('Location: patients?profile=1');
                        exit;
                    }
                    $_SESSION['patient_profile_message'] = 'Profile details saved. Enter the verification code sent to ' . ($sent['masked'] ?: 'your contact') . ' to finish the email, phone, or password change.';
                    $conn->close();
                    header('Location: patients?profile=verify');
                    exit;
                }

                unset($_SESSION[PATIENT_PROFILE_VERIFY_SESSION]);
                $_SESSION['patient_profile_message'] = 'Profile updated successfully.';
                $conn->close();
                header('Location: patients?saved=1');
                exit;
            }
            if (!$result['ok'] || $profileError !== '') {
                $conn->rollback();
                if ($promotedPwdIdPath !== null) {
                    pwd_id_delete_file($promotedPwdIdPath);
                }
                pwd_id_cleanup_pending_file($pwdIdReplacementPendingPath);
                if ($savedPhotoPath !== null) {
                    patientDeleteProfilePhotoFile($savedPhotoPath);
                }
                if ($profileError === '') {
                    $profileError = $result['error'];
                }
            }
        }
        }
    }

    if ($profileError !== '') {
        pwd_id_cleanup_pending_file($pwdIdReplacementPendingPath);
        $_SESSION['patient_profile_error'] = $profileError;
        $conn->close();
        header('Location: patients?profile=1');
        exit;
    }
}

if (!empty($_SESSION['patient_profile_message'])) {
    $profileMessage = (string) $_SESSION['patient_profile_message'];
    unset($_SESSION['patient_profile_message']);
}
if (!empty($_SESSION['patient_profile_no_changes'])) {
    $profileNoChanges = true;
    unset($_SESSION['patient_profile_no_changes']);
}
if (!empty($_SESSION['patient_profile_error'])) {
    $profileError = (string) $_SESSION['patient_profile_error'];
    unset($_SESSION['patient_profile_error']);
}
$pendingProfileChange = patient_profile_pending_change();

$stmt = $conn->prepare("SELECT * FROM users WHERE id = ?");
$stmt->bind_param("i", $currentUser['id']);
$stmt->execute();
$userDetails = $stmt->get_result()->fetch_assoc() ?: [];
$stmt->close();
$storedProfileCity = trim((string) ($userDetails['city'] ?? ''));
$selectedProfileCity = $patientCaviteCityLookup[strtolower($storedProfileCity)] ?? '';
$storedProfileBarangay = trim((string) ($userDetails['barangay'] ?? ''));
$selectedProfileBarangay = $storedProfileBarangay;
if ($selectedProfileCity !== '') {
    foreach ($patientCaviteLocations[$selectedProfileCity] as $barangayOption) {
        if (strcasecmp($barangayOption, $storedProfileBarangay) === 0) {
            $selectedProfileBarangay = $barangayOption;
            break;
        }
    }
}
$selectedProfileBarangays = $patientCaviteLocations[$selectedProfileCity] ?? [];

$profileNameParts = patient_profile_guess_name_parts($userDetails);
$profileGenderRaw = trim((string) ($userDetails['gender'] ?? ''));
if ($profileGenderRaw === '' && isset($userDetails['sex'])) {
    $profileGenderRaw = trim((string) $userDetails['sex']);
}
$profileGenderValue = strtolower($profileGenderRaw);
$profileGender = match ($profileGenderValue) {
    'male', 'm', '1' => 'Male',
    'female', 'f', '2' => 'Female',
    default => '',
};
if ($profileGender === '' && $profileGenderRaw !== '') {
    $profileGender = $profileGenderRaw;
}
appointment_init_queue_schema($conn);
appointment_reschedule_init_schema($conn);

function patient_dashboard_queue_order(array $rows, string $phaseType, int $phaseCount): array {
    $phaseType = $phaseType === 'online' ? 'online' : 'walk_in';
    $phaseCount = max(0, $phaseCount);
    $servingRows = [];
    $waitingRows = [];
    foreach ($rows as $row) {
        if (($row['status'] ?? '') === 'serving') {
            $servingRows[] = $row;
        } else {
            $waitingRows[] = $row;
        }
    }

    $sortRows = static function (array &$queueRows): void {
        usort($queueRows, static function (array $left, array $right): int {
            $leftPriority = trim((string) ($left['priority_type'] ?? '')) === '' ? 1 : 0;
            $rightPriority = trim((string) ($right['priority_type'] ?? '')) === '' ? 1 : 0;
            return [$leftPriority, (string) ($left['time_added'] ?? ''), (int) ($left['id'] ?? 0)]
                <=> [$rightPriority, (string) ($right['time_added'] ?? ''), (int) ($right['id'] ?? 0)];
        });
    };

    $sortRows($servingRows);
    $sortRows($waitingRows);
    $orderedRows = $servingRows;
    $waitingGroups = [
        array_values(array_filter($waitingRows, static fn(array $row): bool => empty($row['time_called']))),
        array_values(array_filter($waitingRows, static fn(array $row): bool => !empty($row['time_called']))),
    ];

    foreach ($waitingGroups as $groupIndex => $waitingGroup) {
        if ($waitingGroup === []) {
            // Call Next resets a fully idle cycle to walk-in priority.
            if ($groupIndex === 0) {
                $phaseType = 'walk_in';
                $phaseCount = 0;
            }
            continue;
        }
        $byType = ['walk_in' => [], 'online' => []];
        foreach ($waitingGroup as $row) {
            $type = ($row['queue_type'] ?? '') === 'online' ? 'online' : 'walk_in';
            $byType[$type][] = $row;
        }

        while ($byType['walk_in'] !== [] || $byType['online'] !== []) {
            if ($phaseCount >= 5) {
                $phaseType = $phaseType === 'online' ? 'walk_in' : 'online';
                $phaseCount = 0;
            }
            if ($byType[$phaseType] === []) {
                $phaseType = $phaseType === 'online' ? 'walk_in' : 'online';
                $phaseCount = 0;
                continue;
            }
            $orderedRows[] = array_shift($byType[$phaseType]);
            $phaseCount++;
        }
    }

    return $orderedRows;
}

function patient_dashboard_queue_snapshot(mysqli $conn, int $patientId): array {
    $empty = [
        'active' => false,
        'queue_number' => '--',
        'now_serving' => '--',
        'position_label' => 'No active queue',
        'message' => 'No active queue',
    ];
    if ($patientId <= 0) {
        return $empty;
    }

    $activePatientStmt = $conn->prepare("SELECT q.id, q.queue_type, q.queue_number, q.priority_type, q.status, q.time_added
        FROM clinic_queue q
        LEFT JOIN appointments a ON a.id = q.appointment_id
        WHERE q.queue_date = CURDATE()
          AND q.patient_id = ?
          AND q.status IN ('waiting', 'serving')
          AND (q.queue_type = 'walk_in' OR a.status = 'confirmed')
        ORDER BY CASE WHEN q.status = 'serving' THEN 0 ELSE 1 END, q.time_added ASC, q.id ASC
        LIMIT 1");
    if (!$activePatientStmt) {
        return $empty;
    }
    $activePatientStmt->bind_param('i', $patientId);
    $activePatientStmt->execute();
    $patientQueue = $activePatientStmt->get_result()->fetch_assoc() ?: null;
    $activePatientStmt->close();
    if (!$patientQueue) {
        return $empty;
    }

    $queueType = (string) ($patientQueue['queue_type'] ?? 'walk_in');
    $queueStmt = $conn->prepare("SELECT q.id, q.queue_type, q.queue_number, q.priority_type, q.status, q.time_added, q.time_called
        FROM clinic_queue q
        LEFT JOIN appointments a ON a.id = q.appointment_id
        WHERE q.queue_date = CURDATE()
          AND q.status IN ('waiting', 'serving')
          AND (q.queue_type = 'walk_in' OR a.status = 'confirmed')
        ORDER BY q.time_added ASC, q.id ASC");
    if (!$queueStmt) {
        return $empty;
    }
    $queueStmt->execute();
    $activeQueue = $queueStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $queueStmt->close();
    if (!$activeQueue) {
        return $empty;
    }

    $walkInCountStmt = $conn->prepare("SELECT COUNT(*) AS total
        FROM clinic_queue
        WHERE queue_date = CURDATE()
          AND queue_type = 'walk_in'
          AND status = 'waiting'
          AND time_called IS NULL");
    $walkInActiveCount = 0;
    if ($walkInCountStmt) {
        $walkInCountStmt->execute();
        $walkInActiveCount = (int) (($walkInCountStmt->get_result()->fetch_assoc()['total'] ?? 0));
        $walkInCountStmt->close();
    }
    $allActiveQueueWaiting = count(array_filter(
        $activeQueue,
        static fn (array $queueRow): bool => ($queueRow['status'] ?? '') === 'waiting'
    )) === count($activeQueue);

    $phaseType = 'walk_in';
    $phaseCount = 0;
    $priorityStateStmt = $conn->prepare("SELECT phase_type, phase_count
        FROM clinic_queue_priority
        WHERE queue_date = ?
        LIMIT 1");
    if ($priorityStateStmt) {
        $today = date('Y-m-d');
        $priorityStateStmt->bind_param('s', $today);
        $priorityStateStmt->execute();
        $priorityState = $priorityStateStmt->get_result()->fetch_assoc() ?: [];
        $priorityStateStmt->close();
        $phaseType = (string) ($priorityState['phase_type'] ?? 'walk_in');
        $phaseCount = (int) ($priorityState['phase_count'] ?? 0);
    }
    $activeQueue = patient_dashboard_queue_order($activeQueue, $phaseType, $phaseCount);

    $nowServing = '--';
    foreach ($activeQueue as $queueRow) {
        if (($queueRow['status'] ?? '') === 'serving') {
            $nowServing = (string) ($queueRow['queue_number'] ?? '--');
            break;
        }
    }

    $patientIndex = null;
    foreach ($activeQueue as $index => $queueRow) {
        if ((int) ($queueRow['id'] ?? 0) === (int) ($patientQueue['id'] ?? 0)) {
            $patientIndex = $index;
            break;
        }
    }
    if ($patientIndex === null) {
        return $empty;
    }

    $position = $patientIndex + 1;
    $patientStatus = (string) ($patientQueue['status'] ?? 'waiting');
    if ($patientStatus === 'serving') {
        $positionLabel = "It's your turn!";
        $message = "It's your turn!";
    } else {
        $waitingAhead = 0;
        foreach (array_slice($activeQueue, 0, $patientIndex) as $queueRow) {
            if (($queueRow['status'] ?? '') === 'waiting') {
                $waitingAhead++;
            }
        }
        if ($allActiveQueueWaiting && ($queueType === 'online' || $walkInActiveCount === 0)) {
            $positionLabel = 'Waiting queue';
            $message = 'Waiting queue';
        } elseif ($waitingAhead <= 1) {
            $positionLabel = "You're next!";
            $message = "You're next!";
        } else {
            $suffix = 'th';
            if ($position % 100 < 11 || $position % 100 > 13) {
                $suffix = match ($position % 10) {
                    1 => 'st',
                    2 => 'nd',
                    3 => 'rd',
                    default => 'th',
                };
            }
            $positionLabel = $position . $suffix . ' in line';
            $message = 'Please wait for your turn.';
        }
    }

    return [
        'active' => true,
        'queue_number' => (string) ($patientQueue['queue_number'] ?? '--'),
        'now_serving' => $nowServing,
        'position_label' => $positionLabel,
        'message' => $message,
    ];
}

if (($_GET['queue_status'] ?? '') === '1') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(patient_dashboard_queue_snapshot($conn, (int) ($currentUser['id'] ?? 0)));
    $conn->close();
    exit();
}

$doctorNameSql = dbUsersNameExpression('d');
$pendingRescheduleJoin = appointment_reschedule_pending_join_sql();
$rejectedRescheduleJoin = appointment_reschedule_rejected_join_sql();
$adminRescheduleJoin = appointment_reschedule_admin_join_sql();
$stmt = $conn->prepare("SELECT a.*, {$doctorNameSql} AS doctor_name, q.queue_number, q.status AS queue_status,
        rr.id AS reschedule_request_id,
        rr.original_date AS reschedule_original_date,
        rr.original_time AS reschedule_original_time,
        rr.requested_date AS reschedule_requested_date,
        rr.requested_time AS reschedule_requested_time,
        rr.reason AS reschedule_reason,
        rr.reason_details AS reschedule_reason_details,
        rr.requested_by_role AS reschedule_requested_by_role,
        rr.status AS reschedule_request_status,
        rrh.id AS rejected_reschedule_request_id, rrh.original_date AS rejected_reschedule_original_date,
        rrh.original_time AS rejected_reschedule_original_time, rrh.requested_date AS rejected_reschedule_requested_date,
        rrh.requested_time AS rejected_reschedule_requested_time, rrh.rejection_reason AS rejected_reschedule_reason,
        rrh.rejection_details AS rejected_reschedule_rejection_details, rrh.reason AS rejected_reschedule_reason_text,
        rrh.reason_details AS rejected_reschedule_reason_details,
        rra.id AS admin_reschedule_request_id, rra.reason AS admin_reschedule_reason, rra.reason_details AS admin_reschedule_reason_details,
        rra.requested_by_role AS admin_reschedule_requested_by_role
    FROM appointments a
    LEFT JOIN users d ON d.id = a.doctor_id AND d.role = 'doctor'
    LEFT JOIN clinic_queue q ON q.appointment_id = a.id
    {$pendingRescheduleJoin}
        {$rejectedRescheduleJoin}
        {$adminRescheduleJoin}
    WHERE a.patient_id = ?
      AND a.status IN ('pending', 'confirmed')
      AND a.appointment_date >= CURDATE()
    ORDER BY a.appointment_date ASC, a.appointment_time ASC
    LIMIT 3");
$stmt->bind_param("i", $currentUser['id']);
$stmt->execute();
$upcomingAppointments = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$nextAppointment = $upcomingAppointments[0] ?? null;
$stmt->close();

$appointmentsPerPage = 5;
$appointmentsPage = max(1, (int) ($_GET['upcoming_page'] ?? 1));
$appointmentsOffset = ($appointmentsPage - 1) * $appointmentsPerPage;

$stmt = $conn->prepare("SELECT a.*, {$doctorNameSql} AS doctor_name, q.queue_number, q.status AS queue_status,
        rr.id AS reschedule_request_id,
        rr.original_date AS reschedule_original_date,
        rr.original_time AS reschedule_original_time,
        rr.requested_date AS reschedule_requested_date,
        rr.requested_time AS reschedule_requested_time,
        rr.reason AS reschedule_reason,
        rr.reason_details AS reschedule_reason_details,
        rr.requested_by_role AS reschedule_requested_by_role,
        rr.status AS reschedule_request_status,
        rrh.id AS rejected_reschedule_request_id, rrh.original_date AS rejected_reschedule_original_date,
        rrh.original_time AS rejected_reschedule_original_time, rrh.requested_date AS rejected_reschedule_requested_date,
        rrh.requested_time AS rejected_reschedule_requested_time, rrh.rejection_reason AS rejected_reschedule_reason,
        rrh.rejection_details AS rejected_reschedule_rejection_details, rrh.reason AS rejected_reschedule_reason_text,
        rrh.reason_details AS rejected_reschedule_reason_details,
        rra.id AS admin_reschedule_request_id, rra.reason AS admin_reschedule_reason, rra.reason_details AS admin_reschedule_reason_details,
        rra.requested_by_role AS admin_reschedule_requested_by_role
    FROM appointments a
    LEFT JOIN users d ON d.id = a.doctor_id AND d.role = 'doctor'
    LEFT JOIN clinic_queue q ON q.appointment_id = a.id
    {$pendingRescheduleJoin}
    {$rejectedRescheduleJoin}
    {$adminRescheduleJoin}
    WHERE a.patient_id = ?
      AND a.status IN ('pending', 'confirmed')
      AND a.appointment_date >= CURDATE()
    ORDER BY a.appointment_date ASC, a.appointment_time ASC
    LIMIT ? OFFSET ?");
$stmt->bind_param("iii", $currentUser['id'], $appointmentsPerPage, $appointmentsOffset);
$stmt->execute();
$appointments = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$stmt = $conn->prepare("SELECT
        SUM(CASE WHEN status IN ('pending', 'confirmed') AND appointment_date >= CURDATE() THEN 1 ELSE 0 END) AS upcoming_count,
        SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed_count,
        COUNT(*) AS total_count
    FROM appointments
    WHERE patient_id = ?");
$stmt->bind_param("i", $currentUser['id']);
$stmt->execute();
$summary = $stmt->get_result()->fetch_assoc() ?: [];
$stmt->close();

$appointmentHistory = [];
$stmt = $conn->prepare("SELECT appointment_date, appointment_time, booking_type, status
    FROM appointments
    WHERE patient_id = ?
      AND status IN ('completed', 'cancelled')
    ORDER BY appointment_date DESC, appointment_time DESC, id DESC
    LIMIT 3");
$stmt->bind_param("i", $currentUser['id']);
$stmt->execute();
$appointmentHistory = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$queueHistory = [];
$stmt = $conn->prepare("SELECT queue_number, queue_type, service, queue_date, status
    FROM clinic_queue
    WHERE patient_id = ?
      AND status = 'completed'
    ORDER BY completed_at DESC, id DESC
    LIMIT 3");
$stmt->bind_param("i", $currentUser['id']);
$stmt->execute();
$queueHistory = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$myQueueSnapshot = patient_dashboard_queue_snapshot($conn, (int) ($currentUser['id'] ?? 0));

$patientNotifications = [];
$patientUnreadNotificationCount = 0;

$patientNotifications = fetch_patient_notifications($conn, (int) $currentUser['id'], 20);
$patientUnreadNotificationCount = count_unread_patient_notifications($conn, (int) $currentUser['id']);

$conn->close();

$profileDisplayName = patientProfileBuildFullNameFromParts($userDetails);
if ($profileDisplayName === '') {
    $profileDisplayName = trim((string) ($userDetails['full_name'] ?? $currentUser['full_name']));
}
if ($profileDisplayName === '') {
    $profileDisplayName = 'Patient';
}

$firstName = trim(explode(' ', $profileDisplayName)[0] ?? 'Patient');
$profilePhotoUrl = patientProfilePhotoUrl($userDetails['profile_photo'] ?? null, $userDetails['profile_updated_at'] ?? null);
$profilePwdType = trim((string) ($userDetails['pwd_type'] ?? ''));
$profilePwdIdPath = trim((string) ($userDetails['pwd_id_path'] ?? ''));
$profilePwdIdFile = $profilePwdType !== '' ? pwd_id_file_path($profilePwdIdPath) : null;
$profilePwdIdUrl = null;
if ($profilePwdIdFile !== null) {
    $profilePwdIdVersion = @filemtime($profilePwdIdFile);
    $profilePwdIdUrl = 'pwd_id?patient_id=' . (int) $currentUser['id']
        . ($profilePwdIdVersion ? '&v=' . (int) $profilePwdIdVersion : '');
}
$profileInitials = patientProfileInitials($profileDisplayName);
$headerPatientPhotoUrl = $profilePhotoUrl;
$headerPatientInitials = $profileInitials;
$headerPatientDisplayName = $profileDisplayName;
$showProfileSuccessPopup = $profileMessage !== '' && $pendingProfileChange === null;
$showProfileErrorPopup = $profileError !== '' && $pendingProfileChange === null;
$showProfileVerificationPopup = $pendingProfileChange !== null;
$openProfileModal = isset($_GET['profile']) && $_GET['profile'] === '1' && !$showProfileSuccessPopup && !$showProfileErrorPopup;
$showNotificationsPage = isset($_GET['notifications']) && $_GET['notifications'] === '1';
$upcomingCount = (int) ($summary['upcoming_count'] ?? 0);
$completedCount = (int) ($summary['completed_count'] ?? 0);
$totalCount = (int) ($summary['total_count'] ?? 0);
$appointmentsTotalPages = max(1, (int) ceil($upcomingCount / $appointmentsPerPage));
$appointmentsShowingFrom = $upcomingCount > 0 ? $appointmentsOffset + 1 : 0;
$appointmentsShowingTo = min($appointmentsOffset + count($appointments), $upcomingCount);

$patientTourUserId = (int) ($currentUser['id'] ?? 0);
$patientTourSeenUserId = (int) ($_SESSION['patient_tour_seen_user_id'] ?? 0);
$patientTourSeen = $patientTourUserId > 0 && $patientTourSeenUserId === $patientTourUserId;
$isNewPatientWelcome = !$patientTourSeen && !empty($_SESSION['patient_welcome_new']);
unset($_SESSION['patient_welcome_new']);

if (!$isNewPatientWelcome && !$patientTourSeen && $totalCount === 0) {
    $createdAt = trim((string) ($userDetails['created_at'] ?? ''));
    if ($createdAt !== '' && ($createdStamp = strtotime($createdAt)) !== false && $createdStamp >= time() - (24 * 3600)) {
        $isNewPatientWelcome = true;
    }
}

if ($isNewPatientWelcome && $patientTourUserId > 0) {
    $_SESSION['patient_tour_seen_user_id'] = $patientTourUserId;
}

$welcomeTitle = $isNewPatientWelcome
    ? 'Welcome, ' . $firstName . '!'
    : 'Welcome back, ' . $firstName;
$welcomeSubtitle = $isNewPatientWelcome
    ? 'Book your first appointment below'
    : 'Book appointments, check your upcoming schedule, and keep your contact details ready for clinic updates.';

$profileFields = [
    'First name' => $profileNameParts['first_name'] ?? '',
    'Last name' => $profileNameParts['last_name'] ?? '',
    'Email' => $userDetails['email'] ?? '',
    'Phone' => $userDetails['phone'] ?? '',
    'Sex' => $userDetails['gender'] ?? '',
    'Date of birth' => $userDetails['date_of_birth'] ?? '',
    'Civil status' => $userDetails['civil_status'] ?? '',
    'Address' => $userDetails['address'] ?? '',
    'Barangay' => $userDetails['barangay'] ?? '',
    'City' => $userDetails['city'] ?? '',
    'Contact person' => $userDetails['emergency_contact_number'] ?? '',
];
$filledProfileFields = count(array_filter($profileFields, static fn ($v) => trim((string) $v) !== ''));
$profileScore = count($profileFields) > 0 ? (int) round(($filledProfileFields / count($profileFields)) * 100) : 0;
$profileEmailMissing = trim((string) ($userDetails['email'] ?? '')) === '';
$profilePhoneMissing = trim((string) ($userDetails['phone'] ?? '')) === '';
$profileEmailVerified = !$profileEmailMissing && trim((string) ($userDetails['email_verified_at'] ?? '')) !== '';
$profilePhoneVerified = !$profilePhoneMissing && trim((string) ($userDetails['phone_verified_at'] ?? '')) !== '';
$profileVerificationNeeds = [];
if ($profileEmailMissing) {
    $profileVerificationNeeds[] = 'email address';
}
if ($profilePhoneMissing) {
    $profileVerificationNeeds[] = 'contact number';
}
$readinessItems = [
    [
        'label' => 'Email reminders',
        'detail' => !$profileEmailMissing ? (string) $userDetails['email'] : 'Need to verify email address',
        'ready' => !$profileEmailMissing,
    ],
    [
        'label' => 'SMS/contact calls',
        'detail' => !$profilePhoneMissing ? (string) $userDetails['phone'] : 'Need to verify contact number',
        'ready' => !$profilePhoneMissing,
    ],
    [
        'label' => 'Contact person',
        'detail' => trim((string) ($userDetails['emergency_contact_number'] ?? '')) !== '' ? (string) $userDetails['emergency_contact_number'] : 'Add contact number',
        'ready' => trim((string) ($userDetails['emergency_contact_number'] ?? '')) !== '',
    ],
    [
        'label' => 'Complete address',
        'detail' => trim((string) ($userDetails['address'] ?? '')) !== '' ? 'Address saved' : 'Add your current address',
        'ready' => trim((string) ($userDetails['address'] ?? '')) !== '',
    ],
];

function patient_format_date(?string $date): string {
    if (!$date) {
        return 'Not set';
    }
    $dt = DateTime::createFromFormat('Y-m-d', $date);
    return $dt ? $dt->format('F d, Y') : $date;
}

function patient_format_time(?string $time): string {
    if (!$time) {
        return 'Not set';
    }
    $dt = DateTime::createFromFormat('H:i:s', $time) ?: DateTime::createFromFormat('H:i', $time);
    return $dt ? $dt->format('g:i A') : substr($time, 0, 5);
}

function patient_booking_label(?string $type): string {
    if ($type === 'consultation') {
        return 'Doctor consultation';
    }
    if ($type === 'package') {
        return 'Laboratory package';
    }
    if ($type === 'individual') {
        return 'Laboratory tests';
    }
    if ($type === 'ultrasound') {
        return 'Ultra sound';
    }
    return 'Clinic visit';
}

function patient_appointment_services_text(array $appointment): string {
    $bookingType = strtolower((string) ($appointment['booking_type'] ?? ''));
    if ($bookingType === 'consultation') {
        return 'Doctor consultation';
    }
    if ($bookingType === 'ultrasound') {
        return 'Ultra sound';
    }
    $notes = trim((string) ($appointment['notes'] ?? ''));
    if (preg_match('/Services:\s*(.*?)(?:\s*\|\s*(?:Channel:|(?:Est\.\s*)?Total:)|\s*$)/i', $notes, $matches)) {
        $services = trim((string) ($matches[1] ?? ''));
        if ($services !== '') {
            return $services;
        }
    }
    return patient_booking_label($bookingType);
}

function patient_status_class(?string $status): string {
    $safe = strtolower((string) $status);
    return in_array($safe, ['pending', 'confirmed', 'completed', 'cancelled'], true) ? $safe : 'pending';
}

function patient_table_exists(mysqli $conn, string $table): bool {
    $safeTable = $conn->real_escape_string($table);
    $result = $conn->query("SHOW TABLES LIKE '{$safeTable}'");
    return $result && $result->num_rows > 0;
}

function patient_format_datetime(?string $dateTime): string {
    if (!$dateTime) {
        return 'Not set';
    }
    $stamp = strtotime($dateTime);
    return $stamp ? date('M d, Y g:i A', $stamp) : $dateTime;
}

function patient_short_text(?string $text, int $limit = 90): string {
    $text = trim((string) $text);
    if ($text === '') {
        return 'No details posted.';
    }
    return strlen($text) > $limit ? substr($text, 0, $limit) . '...' : $text;
}

function patient_notification_meta(array $notification): array {
    $type = strtolower((string) ($notification['notification_type'] ?? ''));
    if (strpos($type, 'confirmed') !== false || strpos($type, 'approved') !== false) {
        return ['label' => 'Approved', 'class' => 'approved', 'icon' => 'M9 12l2 2 4-5M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0z'];
    }
    if (strpos($type, 'cancelled') !== false) {
        return ['label' => 'Cancelled', 'class' => 'cancelled', 'icon' => 'M18 6 6 18M6 6l12 12'];
    }
    if (strpos($type, 'completed') !== false) {
        return ['label' => 'Completed', 'class' => 'completed', 'icon' => 'M9 12l2 2 4-5M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0z'];
    }
    if (strpos($type, 'rescheduled') !== false) {
        return ['label' => 'Rescheduled', 'class' => 'rescheduled', 'icon' => 'M21 12a9 9 0 1 1-3-6.7M21 3v6h-6'];
    }
    if (strpos($type, 'booked') !== false) {
        return ['label' => 'Pending', 'class' => 'pending', 'icon' => 'M8 2v4M16 2v4M3 10h18 M5 4h14a2 2 0 0 1 2 2v14H3V6a2 2 0 0 1 2-2z'];
    }
    return ['label' => 'Update', 'class' => 'update', 'icon' => 'M8 2v4M16 2v4M3 10h18 M5 4h14a2 2 0 0 1 2 2v14H3V6a2 2 0 0 1 2-2z'];
}

$additionalStyles = '
    body {
        background: #f4f8fb;
        min-height: 100vh;
        color: #1f343d;
    }

    .patient-shell {
        max-width: 1180px;
        margin: 0 auto;
        padding: 28px 20px 42px;
    }

    .dashboard-layout section {
        padding-top: 0;
        padding-bottom: 0;
    }

    .patient-shell > .clinic-tips-bar {
        padding-top: 0;
        padding-bottom: 0;
    }

    .patient-hero {
        display: grid;
        grid-template-columns: auto minmax(0, 1fr) auto;
        gap: 28px;
        align-items: center;
        background: #073b4c;
        color: #fff;
        border-radius: 8px;
        padding: 26px 30px;
        margin-bottom: 18px;
        box-shadow: 0 14px 34px rgba(7, 59, 76, 0.18);
    }

    .patient-hero > div:not(.hero-actions) {
        min-width: 0;
        padding: 3px 0;
    }

    .patient-kicker {
        display: inline-flex;
        align-items: center;
        color: #a9edf2;
        font-size: 0.86rem;
        font-weight: 700;
        margin-bottom: 8px;
    }

    .patient-hero h2 {
        margin: 0 0 10px;
        font-size: clamp(1.7rem, 3vw, 2.5rem);
        line-height: 1.14;
        color: #fff;
    }

    .patient-hero p {
        margin: 0;
        max-width: 720px;
        color: rgba(255, 255, 255, 0.82);
        line-height: 1.55;
    }

    .patient-hero.is-new-welcome {
        background: linear-gradient(135deg, #0077b6 0%, #073b4c 100%);
    }

    .new-welcome-badge {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        margin-bottom: 10px;
        padding: 6px 12px;
        border-radius: 20px;
        background: rgba(255, 255, 255, 0.16);
        color: #caf0f8;
        font-size: 0.8rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.4px;
    }

    .clinic-tips-bar {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 10px;
        margin-bottom: 18px;
    }

    .clinic-procedure-head {
        grid-column: 1 / -1;
        display: flex;
        align-items: end;
        justify-content: space-between;
        gap: 16px;
        margin-bottom: 2px;
    }

    .clinic-procedure-head h3 {
        margin: 0 0 4px;
        color: #073b4c;
        font-size: 1.15rem;
    }

    .clinic-procedure-head p {
        margin: 0;
        color: #60727d;
        font-size: 0.88rem;
        line-height: 1.45;
    }

    .clinic-tip-card {
        display: flex;
        align-items: center;
        gap: 10px;
        min-height: 58px;
        background: #fff;
        border: 1px solid #dceef2;
        border-radius: 10px;
        padding: 12px;
        box-shadow: 0 8px 18px rgba(7, 59, 76, 0.05);
    }

    .clinic-step-number {
        display: inline-grid;
        place-items: center;
        flex: 0 0 30px;
        width: 30px;
        height: 30px;
        margin-bottom: 0;
        border-radius: 50%;
        background: #e5f5fb;
        color: #006b9f;
        font-size: 0.86rem;
        font-weight: 900;
    }

    .clinic-tip-card strong {
        display: block;
        color: #073b4c;
        font-size: 0.88rem;
        line-height: 1.25;
        margin-bottom: 0;
    }

    .clinic-tip-card p {
        display: none;
    }

    .get-started-panel {
        background: linear-gradient(135deg, #e8f8fc 0%, #f0faf9 100%);
        border: 1px solid rgba(72, 202, 228, 0.45);
        border-radius: 12px;
        padding: 20px 22px;
        margin-bottom: 18px;
    }

    .get-started-panel h3 {
        margin: 0 0 8px;
        color: #073b4c;
        font-size: 1.1rem;
    }

    .get-started-panel > p {
        margin: 0 0 16px;
        color: #566872;
        font-size: 0.92rem;
        line-height: 1.55;
    }

    .get-started-steps {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 12px;
        margin: 0;
        padding: 0;
        list-style: none;
    }

    .get-started-steps li {
        background: #fff;
        border: 1px solid #d0ebf2;
        border-radius: 10px;
        padding: 14px;
        font-size: 0.88rem;
        color: #435761;
        line-height: 1.5;
    }

    .get-started-steps li strong {
        display: block;
        color: #0077b6;
        margin-bottom: 4px;
    }

    .get-started-steps a {
        color: #0077b6;
        font-weight: 700;
        text-decoration: none;
    }

    .get-started-steps a:hover {
        text-decoration: underline;
    }

    .hero-actions {
        display: flex;
        flex-wrap: wrap;
        gap: 12px;
        justify-content: flex-end;
        align-items: center;
    }

    .primary-btn,
    .secondary-btn,
    .plain-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        min-height: 42px;
        padding: 10px 16px;
        border-radius: 8px;
        font-weight: 700;
        text-decoration: none;
        border: 1px solid transparent;
        transition: background 0.2s ease, border-color 0.2s ease, transform 0.2s ease;
    }

    .primary-btn {
        background: #0f7cc2;
        color: #fff;
        box-shadow: 0 10px 20px rgba(15, 124, 194, 0.24);
    }

    .primary-btn:hover {
        background: #0b4f80;
        transform: translateY(-1px);
    }

    .secondary-btn {
        background: #fff;
        color: #0b4f80;
        border-color: rgba(255, 255, 255, 0.45);
    }

    .secondary-btn:hover {
        border-color: #90e0ef;
        transform: translateY(-1px);
    }

    .plain-btn {
        background: #eef7ff;
        color: #0b4f80;
        border-color: #d4e6f5;
    }

    .plain-btn:hover {
        background: #dff1ff;
    }

    .summary-grid {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 12px;
        margin-bottom: 18px;
    }

    .summary-tile {
        background: #fff;
        border: 1px solid #e0ebf3;
        border-radius: 8px;
        padding: 16px;
    }

    .summary-label {
        display: block;
        color: #60727d;
        font-size: 0.84rem;
        font-weight: 700;
        margin-bottom: 8px;
    }

    .summary-value {
        color: #073b4c;
        font-size: 1.55rem;
        font-weight: 800;
        line-height: 1;
    }

    .dashboard-layout {
        display: grid;
        grid-template-columns: minmax(0, 1.45fr) minmax(280px, 0.75fr);
        gap: 16px;
        align-items: start;
    }

    .dashboard-layout > div,
    .dashboard-layout > aside {
        min-width: 0;
        display: grid;
        gap: 16px;
    }

    .panel {
        min-width: 0;
        box-sizing: border-box;
        background: #fff;
        border: 1px solid #e0ebf3;
        border-radius: 8px;
        padding: 20px;
        box-shadow: 0 10px 24px rgba(25, 76, 110, 0.06);
    }

    .dashboard-layout section.panel {
        padding: 20px;
    }

    .panel + .panel {
        margin-top: 0;
    }

    .panel-header {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 12px;
        margin-bottom: 16px;
    }

    .panel-header > div {
        min-width: 0;
    }

    .panel-header h3 {
        margin: 0;
        color: #073b4c;
        font-size: 1.24rem;
    }

    .panel-header p {
        margin: 4px 0 0;
        color: #60727d;
        font-size: 0.92rem;
        line-height: 1.45;
    }

    .panel-header .plain-btn {
        flex: 0 0 auto;
        width: auto;
        min-width: 78px;
        min-height: 40px;
        padding: 8px 14px;
        white-space: nowrap;
    }

    .patient-notifications-page {
        max-width: 920px;
        margin: 0 auto;
    }

    .patient-notifications-hero {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 18px;
        padding: 24px 26px;
        margin-bottom: 16px;
        border: 1px solid #cde8f3;
        border-radius: 18px;
        background:
            radial-gradient(circle at 88% 10%, rgba(72, 202, 228, 0.22), transparent 32%),
            linear-gradient(135deg, #ffffff 0%, #f3fbff 100%);
        box-shadow: 0 18px 42px rgba(2, 62, 138, 0.08);
    }

    .patient-notifications-kicker {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        margin-bottom: 9px;
        color: #0077b6;
        font-weight: 950;
    }

    .patient-notifications-kicker svg,
    .patient-notification-card-icon svg {
        width: 18px;
        height: 18px;
        fill: none;
        stroke: currentColor;
        stroke-width: 2.3;
        stroke-linecap: round;
        stroke-linejoin: round;
    }

    .patient-notifications-hero h3 {
        margin: 0;
        color: #10233f;
        font-size: 1.55rem;
    }

    .patient-notifications-hero p {
        margin: 8px 0 0;
        color: #60727d;
        line-height: 1.45;
    }

    .patient-notifications-count {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 86px;
        min-height: 38px;
        padding: 0 14px;
        border-radius: 999px;
        background: #eaf8fc;
        color: #0077b6;
        font-weight: 950;
        white-space: nowrap;
    }

    .patient-notifications-actions {
        display: flex;
        align-items: center;
        gap: 10px;
        flex-wrap: wrap;
        justify-content: flex-end;
    }

    .patient-notification-list {
        display: grid;
        gap: 12px;
        max-height: 620px;
        overflow-y: auto;
        padding-right: 6px;
        scrollbar-width: thin;
        scrollbar-color: #9bd2e9 #eef8fc;
    }

    .patient-notification-card {
        display: grid;
        grid-template-columns: 48px minmax(0, 1fr) auto;
        gap: 14px;
        align-items: center;
        padding: 18px;
        border: 1px solid #cde8f3;
        border-radius: 16px;
        background: linear-gradient(135deg, #f8fdff 0%, #ffffff 100%);
        color: #344357;
        text-decoration: none;
        box-shadow: 0 12px 28px rgba(2, 62, 138, 0.06);
        transition: transform 0.15s ease, box-shadow 0.15s ease, border-color 0.15s ease;
    }

    .patient-notification-card:hover {
        transform: translateY(-1px);
        border-color: #8fd6ee;
        box-shadow: 0 16px 32px rgba(2, 62, 138, 0.10);
    }

    .patient-notification-card.unread {
        border-color: #7fd0e8;
        background: linear-gradient(135deg, #eefaff 0%, #ffffff 100%);
    }

    .patient-notification-card-icon {
        display: inline-grid;
        place-items: center;
        width: 42px;
        height: 42px;
        border-radius: 14px;
        background: #dff6ff;
        color: #0077b6;
    }

    .patient-notification-card.completed .patient-notification-card-icon,
    .patient-notification-card.approved .patient-notification-card-icon {
        background: #e6f8ef;
        color: #0f7a48;
    }

    .patient-notification-card.cancelled .patient-notification-card-icon {
        background: #fff1f2;
        color: #be123c;
    }

    .patient-notification-card.rescheduled .patient-notification-card-icon {
        background: #fff7db;
        color: #8a5b00;
    }

    .patient-notification-card h4 {
        margin: 0 0 5px;
        color: #10233f;
        font-size: 1rem;
    }

    .patient-notification-card p {
        margin: 0;
        color: #53677a;
        font-size: 0.9rem;
        line-height: 1.45;
    }

    .patient-notification-meta {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        align-items: center;
        margin-top: 10px;
        color: #8b99aa;
        font-size: 0.78rem;
        font-weight: 800;
    }

    .patient-notification-status {
        display: inline-flex;
        padding: 4px 9px;
        border-radius: 999px;
        background: #eaf8fc;
        color: #0077b6;
        font-size: 0.72rem;
        font-weight: 950;
        text-transform: uppercase;
    }

    .patient-notification-card-action {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-height: 36px;
        padding: 0 14px;
        border-radius: 11px;
        background: #eaf8fc;
        color: #0077b6;
        font-size: 0.82rem;
        font-weight: 950;
        white-space: nowrap;
    }

    .patient-notification-card:hover .patient-notification-card-action {
        background: #0077b6;
        color: #ffffff;
    }

    .next-card {
        border: 1px solid #d4e6f5;
        background: linear-gradient(180deg, #ffffff 0%, #f8fcff 100%);
        border-radius: 10px;
        padding: 14px 16px;
        margin-bottom: 14px;
        display: grid;
        grid-template-columns: 44px minmax(0, 1fr);
        gap: 12px;
        align-items: center;
    }

    .next-card-title {
        color: #0b4f80;
        font-size: 1rem;
        font-weight: 900;
        margin-bottom: 5px;
    }

    .next-card-icon {
        display: inline-grid;
        place-items: center;
        width: 44px;
        height: 44px;
        border-radius: 50%;
        background: #eaf8fc;
        color: #0077b6;
    }

    .next-card-icon svg {
        width: 22px;
        height: 22px;
        fill: none;
        stroke: currentColor;
        stroke-width: 2;
        stroke-linecap: round;
        stroke-linejoin: round;
    }

    .appointment-list {
        display: grid;
        overflow: hidden;
        border: 1px solid #dceaf2;
        border-radius: 10px;
        background: #fff;
    }

    .appointment-row {
        display: grid;
        grid-template-columns: 86px minmax(0, 1fr) 96px 160px;
        gap: 10px;
        align-items: center;
        border-bottom: 1px solid #e6eef5;
        padding: 11px 14px;
    }

    .appointment-row:last-child {
        border-bottom: 0;
    }

    .date-box {
        text-align: center;
        background: linear-gradient(180deg, #f3fbff 0%, #eaf5fb 100%);
        border: 1px solid #d4e6f5;
        border-radius: 8px;
        padding: 7px 6px;
        color: #0b4f80;
        font-weight: 900;
        line-height: 1.1;
        font-size: .92rem;
    }

    .date-box small {
        display: block;
        color: #60727d;
        font-size: 0.72rem;
        font-weight: 700;
        margin-top: 2px;
    }

    .appointment-main strong {
        display: block;
        color: #023e8a;
        font-size: 1rem;
        font-weight: 900;
        margin-bottom: 4px;
    }

    .appointment-meta {
        display: flex;
        flex-wrap: wrap;
        gap: 5px 10px;
        color: #60727d;
        font-size: 0.86rem;
        font-weight: 600;
    }

    .appointment-ref {
        color: #0b4f80;
        font-weight: 900;
    }

    .appointment-side {
        display: flex;
        align-items: center;
        justify-content: center;
        min-width: 0;
    }
    .appointment-status {
        display: flex;
        align-items: center;
        justify-content: center;
        min-width: 0;
        text-align: center;
    }

    .appointment-status .status-badge {
        box-sizing: border-box;
        width: 96px;
        min-width: 0;
        padding: 6px 5px;
        font-size: .68rem;
        white-space: nowrap;
    }
    .appointment-status .status-stack {
        display:flex;
        flex-direction:column;
        align-items:center;
        gap:6px;
    }
    .appointment-status .status-badge.reschedule {
        background:#fff6df;
        color:#9a5b00;
    }

    .appointment-action-stack {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        align-items: center;
        gap: 5px;
        width: min(160px, 100%);
        margin-inline: auto;
    }

    .appointment-action-stack form {
        margin: 0;
        width: 100%;
        min-width: 0;
        grid-column: 2;
        grid-row: 1;
    }

    .patient-details-inline {
        grid-column: 1;
        grid-row: 1;
        width: 100%;
    }

    .cancel-inline {
        border: 1px solid #f1b8bf;
        border-radius: 8px;
        background: #fff5f5;
        color: #b42335;
        cursor: pointer;
        font-weight: 800;
        min-width: 0;
        min-height: 26px;
        padding: 3px 2px;
        font-size: .6rem;
        line-height: 1.05;
        white-space: nowrap;
        width: 100%;
        transition: background .15s ease, border-color .15s ease, color .15s ease, box-shadow .15s ease, transform .15s ease;
    }

    .patient-reschedule-btn {
        grid-column: 1 / -1;
        grid-row: 2;
        min-width: 0;
        min-height: 26px;
        width: 110px;
        justify-self: center;
        padding: 3px 2px;
        border-radius: 8px;
        cursor: pointer;
        font-size: .6rem;
        font-weight: 800;
        line-height: 1.05;
        white-space: nowrap;
    }

    .appointment-action-stack.no-cancel .patient-reschedule-btn {
        grid-column: 2;
        grid-row: 1;
        justify-self: center;
    }

    .patient-details-inline {
        min-height: 26px;
        padding: 3px 2px;
        border: 1px solid #cbd5e1;
        border-radius: 8px;
        background: #fff;
        border-color: #cde1ed;
        color: #0066cc;
        cursor: pointer;
        font: inherit;
        font-size: .6rem;
        font-weight: 800;
        line-height: 1.05;
        white-space: nowrap;
    }

    .patient-details-inline:hover {
        background: #f3faff;
        border-color: #0f7cc2;
        color: #0066cc;
    }

    @media (min-width: 901px) {
        .appointment-row {
            grid-template-columns: 86px minmax(0, 1fr) 96px 230px;
        }

        .appointment-action-stack {
            width: 220px;
            gap: 8px;
        }

        .appointment-action-stack.no-cancel .patient-details-inline,
        .appointment-action-stack.no-cancel .patient-reschedule-btn {
            width: 100%;
            min-height: 40px;
            height: 40px;
            box-sizing: border-box;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0 8px;
        }
    }

    .appointment-pagination {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        margin-top: 14px;
        color: #60727d;
        font-size: 0.9rem;
    }

    .pagination-controls {
        display: inline-flex;
        align-items: center;
        gap: 8px;
    }

    .pagination-btn,
    .pagination-page {
        display: inline-grid;
        place-items: center;
        min-width: 38px;
        height: 38px;
        border: 1px solid #d4e6f5;
        border-radius: 8px;
        background: #fff;
        color: #0b4f80;
        font-weight: 850;
        text-decoration: none;
    }

    .pagination-page {
        background: #0077b6;
        color: #fff;
        border-color: #0077b6;
        box-shadow: 0 8px 18px rgba(0, 119, 182, 0.18);
    }

    .pagination-btn.is-disabled {
        color: #a9bdc9;
        pointer-events: none;
        background: #f8fbfd;
    }

    .appointment-row[data-appointment] {
        cursor: pointer;
        transition: background .18s ease;
    }

    .appointment-row[data-appointment]:hover {
        background: #fbfdff;
    }

    .patient-appointment-modal {
        position: fixed;
        inset: 0;
        z-index: 3200;
        display: none;
        align-items: center;
        justify-content: center;
        padding: 18px;
        background: rgba(3, 18, 30, .50);
        backdrop-filter: blur(4px);
        box-sizing: border-box;
    }

    .patient-appointment-modal.is-open {
        display: flex;
    }

    .patient-appointment-dialog {
        width: min(720px, 100%);
        max-height: calc(100vh - 36px);
        overflow: hidden;
        display: flex;
        flex-direction: column;
        border: 1px solid #cde8f3;
        border-radius: 22px;
        background: #fff;
        box-shadow: 0 24px 70px rgba(2, 62, 138, .2);
        box-sizing: border-box;
    }

    .patient-appointment-head {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 16px;
        padding: 24px 26px;
        border-bottom: 1px solid #d8eef7;
        background: radial-gradient(circle at 90% 12%, rgba(72, 202, 228, .24), transparent 34%), linear-gradient(135deg, #ffffff 0%, #eefaff 100%);
    }

    .patient-appointment-head h3 {
        margin: 0;
        color: #10233f;
        font-size: 1.28rem;
        line-height: 1.2;
    }

    .patient-appointment-head p {
        display: inline-flex;
        align-items: center;
        margin: 8px 0 0;
        padding: 7px 11px;
        border-radius: 999px;
        background: #eaf8fc;
        color: #0077b6;
        font-size: .86rem;
        font-weight: 850;
    }

    .patient-modal-close {
        display: inline-grid;
        place-items: center;
        width: 40px;
        height: 40px;
        border: 0;
        border-radius: 13px;
        background: #eaf8fc;
        color: #0077b6;
        cursor: pointer;
        font-size: 1.45rem;
        font-weight: 950;
        line-height: 1;
    }

    .patient-modal-close:hover {
        background: #d8f2fb;
    }

    .patient-appointment-body {
        min-height: 0;
        flex: 1 1 auto;
        overflow-y: auto;
        padding: 22px 24px;
    }

    .patient-detail-summary {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 10px;
        margin-bottom: 18px;
    }

    .patient-detail-pill,
    .patient-detail-grid,
    .patient-detail-notes {
        border: 1px solid #d8eef7;
        border-radius: 14px;
        background: #f8fdff;
    }

    .patient-detail-pill {
        padding: 14px;
    }

    .patient-detail-pill span,
    .patient-detail-grid dt {
        color: #60758a;
        font-size: .75rem;
        font-weight: 800;
        text-transform: uppercase;
        letter-spacing: .04em;
    }

    .patient-detail-pill strong {
        display: block;
        margin-top: 4px;
        color: #10233f;
        font-size: 1rem;
        overflow-wrap: anywhere;
    }

    .patient-detail-grid {
        display: grid;
        grid-template-columns: 150px minmax(0, 1fr);
        gap: 12px 16px;
        padding: 16px;
        margin: 0;
        background: #fff;
    }

    .patient-detail-grid dt,
    .patient-detail-grid dd {
        margin: 0;
        padding: 0;
        color: #315f75;
        line-height: 1.45;
    }

    .patient-detail-grid dd {
        font-size: 1rem;
    }

    .patient-detail-notes {
        margin-top: 16px;
        padding: 16px;
        color: #315f75;
        line-height: 1.55;
    }

    .patient-detail-notes strong,
    .patient-cancel-reason label {
        display: block;
        margin-bottom: 6px;
        color: #10233f;
        font-weight: 800;
    }

    .patient-detail-notes span {
        display: block;
        line-height: 1.5;
    }

    .patient-appointment-actions {
        display: flex;
        justify-content: flex-end;
        gap: 10px;
        flex: 0 0 auto;
        padding: 0 24px 24px;
    }

    .patient-appointment-actions .plain-btn {
        min-height: 42px;
        padding: 10px 18px;
        border: 1px solid #cfe3f2;
        border-radius: 9px;
        background: #fff;
        color: #0b4f80;
        font-size: .86rem;
        font-weight: 800;
        cursor: pointer;
        transition: background .15s ease, border-color .15s ease, color .15s ease, box-shadow .15s ease, transform .15s ease;
    }

    .patient-appointment-actions .plain-btn:hover {
        background: #eef8ff;
        border-color: #8ec7e2;
        box-shadow: 0 4px 10px rgba(15, 124, 194, .10);
        transform: translateY(-1px);
    }

    .patient-appointment-actions .plain-btn:focus-visible {
        outline: 3px solid rgba(15, 124, 194, .24);
        outline-offset: 2px;
    }

    .patient-appointment-actions .plain-btn:active {
        transform: translateY(0);
        box-shadow: none;
    }

    .patient-cancel-reason {
        display: none;
        padding: 0 22px 4px;
    }

    .patient-cancel-dialog .patient-cancel-reason {
        display: block;
    }

    .patient-cancel-reason textarea,
    .patient-cancel-reason select {
        width: 100%;
        min-height: 96px;
        resize: vertical;
        border: 1px solid #d4e6f5;
        border-radius: 8px;
        padding: 12px;
        color: #203b4a;
        font: inherit;
        line-height: 1.45;
        box-sizing: border-box;
        background: #fbfdff;
    }

    .patient-cancel-error {
        display: none;
        margin-top: 7px;
        color: #b4232d;
        font-size: .86rem;
        font-weight: 800;
    }

    .patient-cancel-error.is-open {
        display: block;
    }

    .patient-cancel-dialog {
        width: min(720px, 100%);
    }

    .patient-cancel-dialog .patient-appointment-head {
        min-height: 0;
        padding: 24px 26px;
    }

    .patient-cancel-dialog .patient-appointment-head h3 {
        color: #10233f;
        font-size: 1.28rem;
        line-height: 1.2;
    }

    .patient-cancel-dialog .patient-appointment-head p {
        margin-top: 8px;
        padding: 7px 11px;
        background: #eaf8fc;
        color: #0077b6;
        font-size: .86rem;
        line-height: normal;
        font-weight: 850;
    }

    .patient-cancel-dialog .patient-modal-close {
        width: 40px;
        height: 40px;
        font-size: 1.35rem;
    }

    .patient-cancel-dialog .patient-cancel-reason {
        padding: 0 22px 4px;
    }

    .patient-cancel-dialog .patient-cancel-reason label {
        margin: 0 0 8px;
        color: #10233f;
        font-size: 1rem;
        line-height: normal;
        font-weight: 800;
    }

    .patient-cancel-dialog .patient-cancel-reason textarea,
    .patient-cancel-dialog .patient-cancel-reason select {
        min-height: 96px;
        border-color: #d4e6f5;
        border-radius: 8px;
        padding: 12px;
        color: #203b4a;
        font-size: inherit;
        line-height: 1.45;
        font-weight: 400;
    }

    .patient-cancel-dialog .patient-cancel-reason textarea:focus,
    .patient-cancel-dialog .patient-cancel-reason select:focus {
        border-color: #0f7cc2;
        box-shadow: 0 0 0 4px rgba(15, 124, 194, .1);
    }

    .patient-cancel-dialog .patient-cancel-reason select {
        min-height: 46px;
        resize: none;
    }

    .patient-cancel-dialog .patient-cancel-reason textarea::placeholder {
        color: #707b83;
    }

    .patient-cancel-dialog .patient-appointment-actions {
        padding: 20px 24px 24px;
    }

    .patient-cancel-back,
    .patient-cancel-continue {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-height: 0;
        border: 1px solid transparent;
        border-radius: 8px;
        padding: 8px 14px;
        cursor: pointer;
        font: inherit;
        font-size: .82rem;
        font-weight: 700;
        transition: background .15s ease, border-color .15s ease, color .15s ease;
    }

    .patient-cancel-back {
        background: #eef5fb;
        color: #023e8a;
        border-color: #cfe3f2;
    }

    .patient-cancel-back:hover {
        background: #e1f1fc;
        border-color: #afd2e8;
    }

    .patient-cancel-continue {
        background: #28a745;
        color: #fff;
        border-color: #28a745;
        min-width: 118px;
    }

    .patient-cancel-continue:hover {
        background: #218838;
        border-color: #218838;
    }

    .patient-cancel-success-dialog {
        width: min(420px, calc(100vw - 44px));
        border-radius: 18px;
        text-align: center;
    }

    .patient-cancel-success-body {
        padding: 30px 28px 28px;
    }

    .patient-cancel-success-icon {
        display: inline-grid;
        place-items: center;
        width: 66px;
        height: 66px;
        margin-bottom: 16px;
        border-radius: 50%;
        background: #dff6e9;
        color: #137342;
        font-size: 2rem;
        font-weight: 950;
    }

    .patient-cancel-success-body h3 {
        margin: 0 0 8px;
        color: #073b4c;
        font-size: 1.35rem;
        font-weight: 950;
    }

    .patient-cancel-success-body p {
        margin: 0 0 20px;
        color: #526176;
        font-size: .95rem;
        line-height: 1.45;
    }

    .cancel-inline:hover {
        background: #dc3545;
        border-color: #dc3545;
        color: #fff;
        box-shadow: 0 4px 10px rgba(197, 32, 53, .20);
        transform: translateY(-1px);
    }

    .cancel-inline:focus-visible {
        outline: 3px solid rgba(197, 32, 53, .24);
        outline-offset: 2px;
    }

    .cancel-inline:active {
        transform: translateY(0);
        box-shadow: none;
    }

    .status-badge {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 92px;
        border-radius: 999px;
        padding: 7px 12px;
        font-size: 0.78rem;
        font-weight: 800;
        text-transform: uppercase;
    }

    .status-badge.pending {
        background: #fff7e3;
        color: #8a5a00;
    }

    .status-badge.confirmed {
        background: #e7f7ed;
        color: #17643a;
    }

    .status-badge.completed {
        background: #e8f4f8;
        color: #0b4f80;
    }

    .status-badge.cancelled {
        background: #fff0f0;
        color: #9d1c2c;
    }

    .empty-state {
        text-align: center;
        border: 1px dashed #bdd7ea;
        border-radius: 8px;
        padding: 28px 18px;
        background: #f8fbff;
    }

    .empty-state h3 {
        margin: 0 0 8px;
        color: #073b4c;
    }

    .empty-state p {
        margin: 0 0 16px;
        color: #60727d;
    }

    .profile-list {
        display: grid;
        gap: 10px;
    }

    .profile-alert {
        border-radius: 8px;
        padding: 11px 12px;
        margin-bottom: 14px;
        font-weight: 700;
        font-size: 0.9rem;
    }

    .profile-alert.success {
        background: #e7f7ed;
        color: #17643a;
        border: 1px solid #bfe6ce;
    }

    .profile-alert.error {
        background: #fff0f0;
        color: #9d1c2c;
        border: 1px solid #ffd0d5;
    }

    .profile-verify-reminder {
        display: flex;
        align-items: flex-start;
        gap: 10px;
        margin: 12px 0 14px;
        padding: 12px 13px;
        border-radius: 12px;
        background: #eef8ff;
        border: 1px solid #cfe6f6;
        color: #0b4f80;
        font-size: 0.86rem;
        line-height: 1.45;
    }

    .profile-verify-reminder strong {
        display: block;
        margin-bottom: 2px;
        color: #073b4c;
        font-size: 0.9rem;
    }

    .profile-verify-reminder svg {
        width: 20px;
        height: 20px;
        flex: 0 0 20px;
        fill: none;
        stroke: currentColor;
        stroke-width: 2.2;
        stroke-linecap: round;
        stroke-linejoin: round;
    }

    .profile-verification-overlay {
        position: fixed;
        inset: 0;
        background: rgba(7, 59, 76, .52);
        z-index: 1300;
        display: none;
        align-items: center;
        justify-content: center;
        padding: 18px;
    }

    .profile-verification-overlay.active {
        display: flex;
    }

    .profile-verification-card {
        width: min(520px, 100%);
        background: #fff;
        border-radius: 14px;
        border: 1px solid #cfe2f2;
        box-shadow: 0 22px 60px rgba(7, 59, 76, .25);
        padding: 24px;
        display: grid;
        gap: 14px;
    }

    .profile-verification-card h3 {
        margin: 0;
        color: #073b4c;
        font-size: 1.45rem;
    }

    .profile-verification-card p {
        margin: 0;
        color: #526b78;
        line-height: 1.5;
    }

    .profile-verification-alert {
        border-radius: 8px;
        padding: 10px 12px;
        font-weight: 800;
        font-size: .9rem;
    }

    .profile-verification-alert.success {
        background: #e7f7ed;
        color: #17643a;
        border: 1px solid #bfe6ce;
    }

    .profile-verification-alert.error {
        background: #fff0f0;
        color: #9d1c2c;
        border: 1px solid #ffd0d5;
    }

    .profile-verification-code {
        width: 100%;
        min-height: 62px;
        border: 1px solid #cfe2f2;
        border-radius: 10px;
        padding: 12px 14px;
        font: inherit;
        font-size: 1.35rem;
        font-weight: 900;
        letter-spacing: 10px;
        text-align: center;
        color: #073b4c;
        box-sizing: border-box;
    }

    .profile-verification-actions {
        display: flex;
        flex-wrap: wrap;
        gap: 10px;
    }

    .profile-verification-actions button {
        min-height: 46px;
        padding-inline: 18px;
    }

    .field-hint {
        color: #6b7e89;
        font-size: .82rem;
        font-weight: 700;
    }

    .profile-form {
        display: grid;
        gap: 12px;
    }

    .profile-form-grid {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 12px;
    }

    .profile-location-grid {
        grid-template-columns: repeat(3, minmax(0, 1fr));
        grid-column: 1 / -1;
    }

    .profile-field {
        display: grid;
        gap: 6px;
    }

    .profile-field.full {
        grid-column: 1 / -1;
    }

    .profile-field label {
        color: #60727d;
        font-size: 0.84rem;
        font-weight: 800;
    }

    .profile-field input,
    .profile-field select,
    .profile-field textarea {
        width: 100%;
        box-sizing: border-box;
        border: 1px solid #d4e6f5;
        border-radius: 8px;
        color: #1f343d;
        font: inherit;
        min-height: 42px;
        padding: 10px 11px;
        background: #fff;
    }

    .profile-field textarea {
        min-height: 74px;
        resize: vertical;
    }

    .profile-field input:focus,
    .profile-field select:focus,
    .profile-field textarea:focus {
        border-color: #0f7cc2;
        box-shadow: 0 0 0 4px rgba(15, 124, 194, 0.1);
        outline: none;
    }

    .profile-field input[readonly] {
        background: #eef8fd;
        border-color: #9ed4eb;
        color: #496775;
        box-shadow: inset 4px 0 0 #48bfdc;
        cursor: not-allowed;
        pointer-events: none;
    }

    .profile-password-input-wrap {
        position: relative;
    }

    .profile-password-input-wrap input {
        padding-right: 48px;
    }

    .profile-password-toggle {
        position: absolute;
        top: 50%;
        right: 8px;
        display: grid;
        place-items: center;
        width: 34px;
        height: 34px;
        padding: 0;
        transform: translateY(-50%);
        border: 0;
        border-radius: 7px;
        background: transparent;
        color: #607d8b;
        cursor: pointer;
    }

    .profile-password-toggle:hover,
    .profile-password-toggle:focus-visible {
        background: #eef8fd;
        color: #0878b5;
        outline: none;
    }

    .profile-password-toggle svg {
        width: 19px;
        height: 19px;
        fill: none;
        stroke: currentColor;
        stroke-width: 2;
        stroke-linecap: round;
        stroke-linejoin: round;
    }

    .profile-password-card {
        grid-column: 2;
        grid-row: 2;
        width: 100%;
        box-sizing: border-box;
        margin-top: 0;
        padding: 20px;
        border: 1px solid #cfe5f1;
        border-radius: 12px;
        background: linear-gradient(180deg, #fbfeff 0%, #f4fbfe 100%);
        box-shadow: 0 10px 24px rgba(7, 59, 76, 0.08);
    }

    .profile-password-card-header {
        display: flex;
        align-items: flex-start;
        gap: 12px;
        margin-bottom: 16px;
    }

    .profile-password-card-icon {
        display: grid;
        flex: 0 0 38px;
        place-items: center;
        width: 38px;
        height: 38px;
        border-radius: 10px;
        background: #e8f7fc;
        color: #0878b5;
    }

    .profile-password-card-icon svg {
        width: 21px;
        height: 21px;
        fill: none;
        stroke: currentColor;
        stroke-width: 2;
        stroke-linecap: round;
        stroke-linejoin: round;
    }

    .profile-password-card h4 {
        margin: 0 0 4px;
        color: #073b4c;
        font-size: 1.05rem;
    }

    .profile-password-card-header p {
        margin: 0 0 14px;
        color: #60727d;
        font-size: 0.86rem;
        line-height: 1.5;
    }

    .profile-password-actions {
        display: flex;
        justify-content: flex-start;
        margin-top: 16px;
    }

    .profile-password-actions .primary-btn {
        min-width: 0;
    }

    .record-grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 12px;
    }

    .record-column {
        min-width: 0;
    }

    .record-column h4 {
        margin: 0 0 10px;
        color: #073b4c;
        font-size: 1rem;
    }

    .record-list {
        display: grid;
        gap: 10px;
    }

    .record-card {
        border: 1px solid #e0ebf3;
        border-left: 3px solid #0f7cc2;
        border-radius: 8px;
        background: #f8fbff;
        padding: 12px;
    }

    .record-card strong {
        display: block;
        color: #073b4c;
        margin-bottom: 4px;
    }

    .record-card small {
        display: block;
        color: #60727d;
        font-weight: 700;
        margin-bottom: 6px;
    }

    .record-card p {
        margin: 0;
        color: #364d58;
        line-height: 1.45;
        font-size: 0.92rem;
    }

    .readiness-list {
        display: grid;
        gap: 9px;
    }

    .readiness-item {
        display: grid;
        grid-template-columns: minmax(0, 1fr) auto;
        align-items: center;
        gap: 12px;
        border: 1px solid #e0ebf3;
        border-radius: 8px;
        padding: 11px 12px;
        background: #fff;
    }

    .readiness-item strong {
        display: block;
        color: #073b4c;
        line-height: 1.35;
        margin-bottom: 3px;
    }

    .readiness-item span {
        display: block;
        color: #60727d;
        font-size: 0.88rem;
        line-height: 1.4;
        overflow-wrap: anywhere;
    }

    .readiness-status {
        align-self: center;
        color: #17643a;
        font-weight: 900;
        white-space: nowrap;
    }

    .readiness-status.missing {
        color: #9d1c2c;
    }

    .profile-item {
        display: grid;
        grid-template-columns: 112px minmax(0, 1fr);
        gap: 10px;
        color: #263f4a;
        font-size: 0.92rem;
    }

    .profile-item span {
        color: #60727d;
        font-weight: 700;
    }

    .progress-track {
        width: 100%;
        height: 8px;
        background: #e7f0f7;
        border-radius: 999px;
        overflow: hidden;
        margin: 10px 0 8px;
    }

    .progress-bar {
        height: 100%;
        width: var(--value);
        background: #0f7cc2;
    }

    .action-list {
        display: grid;
        gap: 10px;
    }

    .action-link {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 14px;
        border: 1px solid #e0ebf3;
        border-radius: 8px;
        padding: 13px 14px;
        text-decoration: none;
        color: #073b4c;
        font-weight: 700;
        background: #fff;
    }

    .action-link:hover {
        background: #f7fbff;
        border-color: #bdd7ea;
    }

    .action-link small {
        display: block;
        color: #60727d;
        font-weight: 500;
        margin-top: 3px;
    }

    .patient-profile-trigger {
        background: transparent;
        padding: 0;
        border-radius: 50%;
        position: relative;
        flex-shrink: 0;
    }

    .patient-profile-avatar {
        width: 88px;
        height: 88px;
        border-radius: 50%;
        object-fit: cover;
        border: 3px solid rgba(255, 255, 255, 0.85);
        box-shadow: 0 10px 24px rgba(0, 0, 0, 0.2);
        display: block;
        background: linear-gradient(135deg, #48cae4 0%, #0077b6 100%);
        color: #fff;
        font-size: 1.6rem;
        font-weight: 800;
        line-height: 88px;
        text-align: center;
    }

    .profile-card-mini {
        display: flex;
        align-items: center;
        gap: 14px;
        border: 1px solid #d4e6f5;
        background: #f7fbff;
        border-radius: 8px;
        padding: 14px;
        margin-bottom: 14px;
        cursor: pointer;
        text-align: left;
        width: 100%;
        font: inherit;
        color: inherit;
        transition: border-color 0.2s ease, background 0.2s ease;
    }

    .profile-card-mini:hover {
        border-color: #0f7cc2;
        background: #eef7ff;
    }

    .profile-card-mini .patient-profile-avatar {
        width: 64px;
        height: 64px;
        line-height: 64px;
        font-size: 1.2rem;
    }

    .profile-card-mini strong {
        display: block;
        color: #073b4c;
        margin-bottom: 4px;
    }

    .profile-card-mini span {
        color: #60727d;
        font-size: 0.88rem;
    }

    .profile-modal-overlay {
        display: none;
        position: fixed;
        inset: 0;
        background: rgba(7, 59, 76, 0.55);
        z-index: 4000;
        align-items: center;
        justify-content: center;
        padding: 20px;
    }

    .profile-modal-overlay.active {
        display: flex;
    }

    .profile-modal {
        width: min(1080px, calc(100vw - 32px));
        max-height: 92vh;
        overflow: auto;
        background: #fff;
        border-radius: 10px;
        box-shadow: 0 24px 60px rgba(7, 59, 76, 0.28);
        border: 1px solid #e0ebf3;
    }

    .profile-modal-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 18px 20px;
        border-bottom: 1px solid #e0ebf3;
        background: #f7fbff;
    }

    .profile-modal-header h3 {
        margin: 0;
        color: #073b4c;
        font-size: 1.2rem;
    }

    .profile-modal-close {
        border: none;
        background: #eef7ff;
        color: #0b4f80;
        width: 36px;
        height: 36px;
        border-radius: 8px;
        font-size: 1.4rem;
        cursor: pointer;
        line-height: 1;
    }

    .profile-modal-body {
        padding: 20px;
        display: grid;
        grid-template-columns: minmax(260px, 320px) minmax(0, 1fr);
        column-gap: 24px;
        row-gap: 12px;
        align-items: start;
    }

    .profile-main-form {
        display: contents;
    }

    .profile-main-form > .photo-editor-panel {
        grid-column: 1;
        grid-row: 1;
    }

    .profile-main-form > div:not(.photo-editor-panel) {
        grid-column: 2;
        grid-row: 1;
        min-width: 0;
    }

    .photo-editor-panel {
        width: 100%;
        box-sizing: border-box;
        border: 1px solid #d7e6f0;
        border-radius: 10px;
        padding: 16px;
        background: #fff;
        box-shadow: 0 14px 34px rgba(7, 59, 76, 0.08);
    }

    .photo-editor-panel h4 {
        margin: 0 0 6px;
        color: #073b4c;
        font-size: 1rem;
    }

    .photo-help-text {
        margin: 0 0 14px;
        color: #60727d;
        font-size: 0.84rem;
        line-height: 1.45;
    }

    .photo-preview-wrap,
    .crop-stage {
        width: 100%;
        max-width: 100%;
        box-sizing: border-box;
        aspect-ratio: 1;
        border-radius: 10px;
        overflow: hidden;
        margin-bottom: 12px;
        position: relative;
    }

    .photo-preview-wrap {
        display: flex;
        align-items: center;
        justify-content: center;
        background: #edf5fb;
        border: 1px solid #cfe0ec;
        cursor: pointer;
    }

    .photo-preview-wrap:hover .photo-preview-overlay {
        background: rgba(7, 59, 76, 0.94);
        transform: translateY(-2px);
    }

    .photo-preview-wrap img {
        width: 100%;
        height: 100%;
        object-fit: cover;
        display: block;
    }

    .photo-preview-wrap .patient-profile-avatar {
        width: 100%;
        height: 100%;
        line-height: 1;
        display: flex;
        align-items: center;
        justify-content: center;
        border: none;
        border-radius: 0;
        box-shadow: none;
        font-size: 2.2rem;
    }

    .photo-preview-wrap.has-photo .photo-fallback {
        display: none;
    }

    .photo-preview-overlay {
        position: absolute;
        left: 10px;
        right: 10px;
        bottom: 10px;
        display: flex;
        align-items: center;
        gap: 10px;
        padding: 10px;
        border-radius: 8px;
        background: rgba(7, 59, 76, 0.88);
        color: #fff;
        text-align: left;
        box-sizing: border-box;
        transition: transform 0.2s ease, background 0.2s ease;
    }

    .photo-preview-icon {
        width: 34px;
        height: 34px;
        flex: 0 0 34px;
        border-radius: 50%;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        background: #fff;
        color: #0077b6;
        font-size: 1.35rem;
        font-weight: 800;
    }

    .photo-preview-copy,
    .photo-preview-overlay strong,
    .photo-preview-copy span {
        display: block;
    }

    .photo-preview-overlay strong {
        font-size: 0.86rem;
        margin-bottom: 2px;
    }

    .photo-preview-copy span {
        font-size: 0.74rem;
        line-height: 1.35;
        color: #d9f5ff;
    }

    .crop-stage {
        display: none;
        background: #0f2730;
        border: 2px solid #0077b6;
        box-shadow: 0 10px 24px rgba(0, 119, 182, 0.18);
    }

    .crop-stage.active {
        display: block;
    }

    .crop-stage > img {
        display: block;
        max-width: none;
        width: 100%;
    }

    .photo-crop-tip {
        display: none;
        margin: 0 0 10px;
        padding: 9px 10px;
        box-sizing: border-box;
        border-radius: 8px;
        border: 1px solid #bce7f5;
        background: #f0fbff;
        color: #335d6b;
        font-size: 0.8rem;
        line-height: 1.4;
    }

    .photo-crop-tip.active {
        display: block;
    }

    .photo-file-name {
        display: none;
        margin: 0 0 10px;
        padding: 8px 10px;
        box-sizing: border-box;
        border-radius: 8px;
        background: #eef7ff;
        color: #0b4f80;
        font-size: 0.8rem;
        font-weight: 700;
        overflow-wrap: anywhere;
    }

    .photo-file-name.active {
        display: block;
    }

    .photo-zoom-control {
        display: none;
        margin: 0 0 10px;
        padding: 10px;
        box-sizing: border-box;
        border-radius: 8px;
        background: #f8fbff;
        border: 1px solid #d4e6f5;
    }

    .photo-zoom-control.active {
        display: block;
    }

    .photo-zoom-control label {
        display: flex;
        justify-content: space-between;
        gap: 10px;
        color: #0b4f80;
        font-size: 0.82rem;
        font-weight: 800;
        margin-bottom: 8px;
    }

    .photo-zoom-control input[type="range"] {
        width: 100%;
        accent-color: #0077b6;
    }

    .photo-toolbar {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 8px;
        margin-bottom: 10px;
        width: 100%;
    }

    .photo-toolbar button,
    .photo-upload-label {
        width: 100%;
        box-sizing: border-box;
        border: 1px solid #d4e6f5;
        border-radius: 8px;
        padding: 10px 12px;
        font-size: 0.82rem;
        font-weight: 800;
        cursor: pointer;
        text-align: center;
        transition: transform 0.2s ease, background 0.2s ease, border-color 0.2s ease;
    }

    .photo-toolbar button {
        background: #fff;
        color: #0b4f80;
    }

    #resetCropBtn {
        grid-column: 1 / -1;
    }

    .photo-upload-label {
        display: flex;
        align-items: center;
        justify-content: center;
        width: 100%;
        min-height: 42px;
        background: #0077b6;
        border-color: #0077b6;
        color: #fff;
    }

    .photo-upload-label input {
        display: none;
    }

    .photo-toolbar button:hover,
    .photo-upload-label:hover {
        transform: translateY(-1px);
    }

    .photo-toolbar button:hover {
        background: #eef7ff;
        border-color: #0f7cc2;
    }

    .photo-upload-label:hover {
        background: #005f93;
        border-color: #005f93;
    }

    .photo-remove-row {
        margin-top: 10px;
        padding: 9px 10px;
        box-sizing: border-box;
        border: 1px solid #ffd5d5;
        border-radius: 8px;
        background: #fff8f8;
        font-size: 0.82rem;
        color: #7a4141;
        display: flex;
        align-items: center;
        gap: 8px;
    }

    .photo-remove-row input {
        width: 16px;
        height: 16px;
        accent-color: #c1121f;
    }

    .pwd-profile-editor {
        margin-top: 16px;
        padding-top: 16px;
        border-top: 1px solid #d7e6f0;
    }

    .pwd-profile-editor h4 {
        margin-bottom: 5px;
    }

    .pwd-profile-help {
        margin: 0 0 10px;
        color: #60727d;
        font-size: .8rem;
        line-height: 1.45;
    }

    .pwd-profile-editor-row {
        display: grid;
        grid-template-columns: minmax(0, 1fr) auto;
        align-items: center;
        gap: 12px;
    }

    .pwd-profile-preview-wrap {
        min-width: 0;
        min-height: 150px;
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 8px;
        box-sizing: border-box;
        border: 1px solid #cfe0ec;
        border-radius: 8px;
        background: #f8fcfe;
        overflow: hidden;
    }

    .pwd-profile-preview-wrap img {
        display: block;
        width: 100%;
        height: 220px;
        object-fit: contain;
        object-position: center;
        border-radius: 5px;
        background: #fff;
    }

    .pwd-profile-change-actions {
        display: grid;
        gap: 7px;
        min-width: 112px;
    }

    .pwd-profile-change-button {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-height: 42px;
        padding: 0 18px;
        box-sizing: border-box;
        border: 1px solid #0077b6;
        border-radius: 8px;
        background: #0077b6;
        color: #fff;
        cursor: pointer;
        font-size: .84rem;
        font-weight: 800;
        text-align: center;
        transition: background .2s ease, transform .2s ease;
    }

    .pwd-profile-change-button:hover {
        background: #005f93;
        transform: translateY(-1px);
    }

    .pwd-profile-change-button input {
        display: none;
    }

    .pwd-profile-file-name {
        max-width: 150px;
        color: #60727d;
        font-size: .74rem;
        line-height: 1.35;
        overflow-wrap: anywhere;
        text-align: center;
    }

    .pwd-profile-error {
        display: none;
        margin-top: 8px;
        color: #b42318;
        font-size: .78rem;
        font-weight: 700;
        line-height: 1.4;
    }

    .pwd-profile-error.is-visible {
        display: block;
    }

    .profile-modal-actions {
        display: flex;
        flex-wrap: wrap;
        gap: 10px;
        margin-top: 14px;
    }

    @media (max-width: 900px) {
        .patient-hero,
        .dashboard-layout,
        .summary-grid,
        .record-grid,
        .clinic-tips-bar,
        .get-started-steps {
            grid-template-columns: 1fr;
        }

        .clinic-tips-bar {
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }

        .patient-notifications-hero {
            flex-direction: column;
        }

        .patient-notification-card {
            grid-template-columns: 44px minmax(0, 1fr);
            align-items: flex-start;
        }

        .patient-notification-card-action {
            grid-column: 2;
            width: fit-content;
        }

        .hero-actions {
            justify-content: flex-start;
        }

        .appointment-row {
            grid-template-columns: 1fr;
        }

        .appointment-side {
            align-items: center;
            width: 100%;
        }
        .patient-detail-summary {
            grid-template-columns: 1fr;
        }

        .patient-detail-grid {
            grid-template-columns: 1fr;
        }

        .status-badge {
            width: fit-content;
        }

        .appointment-action-stack {
            grid-template-columns: repeat(3, minmax(0, 1fr));
            width: 100%;
            gap: 8px;
        }

        .appointment-action-stack form,
        .appointment-action-stack .patient-details-inline,
        .appointment-action-stack .patient-reschedule-btn,
        .appointment-action-stack.no-cancel .patient-reschedule-btn {
            grid-column: auto;
            grid-row: auto;
            width: 100%;
            min-width: 0;
            height: 40px;
            min-height: 40px;
            box-sizing: border-box;
            justify-self: stretch;
        }

        .appointment-action-stack form {
            display: flex;
            align-items: stretch;
        }

        .appointment-action-stack .cancel-inline,
        .appointment-action-stack .patient-details-inline,
        .appointment-action-stack .patient-reschedule-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            height: 40px;
            min-height: 40px;
            box-sizing: border-box;
            padding: 0 8px;
            border-radius: 9px;
            font-size: .74rem;
            line-height: 1.1;
            white-space: nowrap;
        }

        .patient-appointment-modal {
            padding: 10px;
        }

        .patient-appointment-dialog {
            width: 100%;
            max-height: calc(100dvh - 20px);
            border-radius: 16px;
        }

        .patient-appointment-head {
            padding: 18px;
        }

        .patient-appointment-body {
            padding: 16px;
        }

        .patient-appointment-actions {
            padding: 12px 16px calc(12px + env(safe-area-inset-bottom));
        }

    }

    @media (max-width: 900px) {
        /* Keep the profile editor above the fixed mobile navigation and let the
           form scroll independently so its action buttons remain reachable. */
        .profile-modal-overlay.active {
            z-index: 4000;
            align-items: stretch;
            justify-content: stretch;
            padding: 0;
        }

        .profile-modal {
            width: 100%;
            max-width: none;
            height: 100vh;
            height: 100dvh;
            max-height: none;
            min-height: 0;
            border-radius: 0;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }

        .profile-modal-header {
            flex: 0 0 auto;
        }

        .profile-modal-body {
            min-height: 0;
            flex: 1 1 auto;
            overflow-y: auto;
            overscroll-behavior: contain;
            padding: 16px 14px 28px;
        }

        .profile-modal-body {
            grid-template-columns: 1fr;
        }

        .profile-main-form > .photo-editor-panel,
        .profile-main-form > div:not(.photo-editor-panel),
        .profile-password-card {
            grid-column: 1;
        }

        .profile-main-form > .photo-editor-panel {
            grid-row: 1;
        }

        .profile-main-form > div:not(.photo-editor-panel) {
            grid-row: 2;
        }

        .profile-password-card {
            grid-row: 3;
        }

        .profile-modal-actions {
            position: sticky;
            bottom: 0;
            z-index: 1;
            flex-direction: column;
            padding: 12px 0 max(12px, env(safe-area-inset-bottom));
            margin-top: 14px;
            background: #fff;
        }

        .profile-modal-actions button {
            width: 100%;
        }

        .profile-password-card {
            padding: 16px;
        }

        .profile-password-actions {
            justify-content: stretch;
        }

        .profile-password-actions button {
            width: 100%;
        }

        .pwd-profile-editor-row {
            grid-template-columns: 1fr;
        }

        .pwd-profile-change-actions {
            min-width: 0;
        }

        .pwd-profile-change-button {
            width: 100%;
        }

        .pwd-profile-file-name {
            max-width: none;
        }

        body.profile-modal-open nav {
            visibility: hidden !important;
            pointer-events: none !important;
        }
    }

    @media (max-width: 560px) {
        body.app-role-patient {
            overflow-x: hidden;
        }

        .patient-shell {
            width: 100%;
            max-width: 100%;
            padding: 18px 12px 34px;
            box-sizing: border-box;
            overflow-x: hidden;
        }

        .clinic-tips-bar {
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 8px;
        }

        .clinic-procedure-head h3 {
            font-size: 1rem;
            line-height: 1.25;
        }

        .clinic-procedure-head p {
            font-size: .78rem;
            line-height: 1.35;
        }

        .clinic-tip-card {
            display: flex;
            align-items: center;
            gap: 8px;
            min-height: 52px;
            padding: 10px;
        }

        .clinic-step-number {
            flex: 0 0 28px;
            width: 28px;
            height: 28px;
            margin-bottom: 0;
            font-size: .82rem;
        }

        .clinic-tip-card strong {
            font-size: .8rem;
            line-height: 1.2;
        }

        .patient-hero,
        .panel {
            padding: 18px;
        }

        .hero-actions,
        .primary-btn,
        .secondary-btn,
        .plain-btn {
            width: 100%;
        }

        .profile-item {
            grid-template-columns: 1fr;
            gap: 2px;
        }

        .profile-form-grid {
            grid-template-columns: 1fr;
        }

        .profile-modal-body {
            grid-template-columns: 1fr;
        }

        .patient-hero {
            grid-template-columns: 1fr;
            text-align: center;
            max-width: 100%;
            box-sizing: border-box;
        }

        .patient-hero > .patient-profile-trigger {
            margin: 0 auto;
            display: inline-grid;
            place-items: center;
            width: 88px;
            height: 88px;
            min-height: 0;
            background: transparent;
            border: 0;
            box-shadow: none;
            padding: 0;
        }
    }

    .profile-feedback-overlay {
        display: none;
        position: fixed;
        inset: 0;
        background: rgba(7, 59, 76, 0.55);
        z-index: 5000;
        align-items: center;
        justify-content: center;
        padding: 20px;
        animation: profileFadeIn 0.25s ease;
    }
    .profile-feedback-overlay.active {
        display: flex;
    }
    @keyframes profileFadeIn {
        from { opacity: 0; }
        to { opacity: 1; }
    }
    .profile-feedback-box {
        background: #fff;
        border-radius: 16px;
        padding: 32px 28px;
        max-width: 420px;
        width: 100%;
        text-align: center;
        box-shadow: 0 24px 60px rgba(7, 59, 76, 0.28);
        animation: profilePopIn 0.3s ease;
        border-top: 4px solid #48cae4;
    }
    @keyframes profilePopIn {
        from { opacity: 0; transform: scale(0.92) translateY(10px); }
        to { opacity: 1; transform: scale(1) translateY(0); }
    }
    .profile-feedback-box.success { border-top-color: #28a745; }
    .profile-feedback-box.error { border-top-color: #dc3545; }
    .profile-feedback-icon {
        width: 56px;
        height: 56px;
        margin: 0 auto 16px;
        border-radius: 50%;
        display: flex;
        align-items: center;
        justify-content: center;
        color: #fff;
    }
    .profile-feedback-icon.success {
        background: linear-gradient(135deg, #51cf66 0%, #40c057 100%);
    }
    .profile-feedback-icon.error {
        background: linear-gradient(135deg, #ff6b6b 0%, #ee5a6f 100%);
    }
    .profile-feedback-icon svg { width: 28px; height: 28px; }
    .profile-feedback-title {
        font-size: 1.25rem;
        font-weight: 700;
        color: #073b4c;
        margin: 0 0 10px;
    }
    .profile-feedback-message {
        color: #60727d;
        font-size: 0.95rem;
        margin: 0 0 24px;
        line-height: 1.5;
    }
    .profile-feedback-btn {
        width: 100%;
        padding: 12px 20px;
        border: none;
        border-radius: 10px;
        font-size: 0.95rem;
        font-weight: 700;
        cursor: pointer;
        font-family: inherit;
        transition: all 0.2s ease;
    }
    .profile-feedback-btn.success {
        background: linear-gradient(135deg, #48cae4 0%, #0077b6 100%);
        color: #fff;
        box-shadow: 0 4px 12px rgba(72, 202, 228, 0.4);
    }
    .profile-feedback-btn.error {
        background: linear-gradient(135deg, #ff6b6b 0%, #ee5a6f 100%);
        color: #fff;
    }

    /* Globalife blue dashboard palette */
    body.app-role-patient {
        background:
            radial-gradient(circle at 80% 8%, rgba(72, 202, 228, 0.16), transparent 28%),
            linear-gradient(135deg, #f4fbff 0%, #f8fcff 54%, #eef8fc 100%);
    }
    body.app-role-patient .patient-shell {
        width: calc(100% - 40px);
        max-width: 1360px;
        box-sizing: border-box;
    }
    body.app-role-patient .patient-hero,
    body.app-role-patient .patient-hero.is-new-welcome {
        background:
            radial-gradient(circle at 88% 16%, rgba(202, 240, 248, 0.20), transparent 28%),
            linear-gradient(135deg, #0077b6 0%, #005fa8 42%, #023e8a 100%);
        border: 1px solid rgba(202, 240, 248, 0.28);
        box-shadow: 0 18px 42px rgba(2, 62, 138, 0.18);
    }
    body.app-role-patient .patient-kicker {
        color: #caf0f8;
        font-weight: 800;
    }
    body.app-role-patient .patient-hero p {
        color: rgba(255, 255, 255, 0.88);
    }
    body.app-role-patient .patient-hero .primary-btn,
    body.app-role-patient .primary-btn {
        background: linear-gradient(135deg, #48cae4 0%, #0077b6 100%);
        color: #ffffff;
        box-shadow: 0 12px 24px rgba(0, 119, 182, 0.22);
    }
    body.app-role-patient .patient-hero .secondary-btn,
    body.app-role-patient .secondary-btn,
    body.app-role-patient .plain-btn {
        background: #ffffff;
        color: #023e8a;
        border-color: #cde8f3;
        box-shadow: 0 10px 20px rgba(2, 62, 138, 0.06);
    }
    body.app-role-patient .clinic-step-number {
        background: linear-gradient(135deg, #48cae4 0%, #0077b6 100%);
        color: #ffffff;
    }
    body.app-role-patient .clinic-tip-card,
    body.app-role-patient .panel,
    body.app-role-patient .appointment-row,
    body.app-role-patient .profile-card-mini,
    body.app-role-patient .readiness-item,
    body.app-role-patient .record-card,
    body.app-role-patient .next-card,
    body.app-role-patient .empty-state {
        border-color: #d7eaf3;
        box-shadow: 0 12px 28px rgba(2, 62, 138, 0.06);
    }
    body.app-role-patient .clinic-procedure-head h3,
    body.app-role-patient .panel-header h3,
    body.app-role-patient .appointment-main strong,
    body.app-role-patient .profile-card-mini strong {
        color: #023e8a;
    }
    body.app-role-patient .date-box {
        background: #eaf8fc;
        border-color: #cde8f3;
        color: #0077b6;
    }

    .patient-tour-overlay {
        position: fixed;
        inset: 0;
        z-index: 5200;
        background: transparent;
        opacity: 0;
        pointer-events: none;
        transition: opacity .2s ease;
    }

    .patient-tour-overlay.is-open {
        opacity: 1;
        pointer-events: auto;
    }

    .patient-tour-focus {
        position: fixed;
        z-index: 5203;
        pointer-events: none;
        background: transparent;
        border: 2px solid rgba(72, 202, 228, .95);
        border-radius: 12px;
        box-shadow: 0 0 0 3px #48cae4, 0 0 0 8px rgba(72, 202, 228, .24), 0 0 28px rgba(72, 202, 228, .42), 0 0 0 9999px rgba(3, 35, 53, .42);
        transition: top .18s ease, left .18s ease, width .18s ease, height .18s ease;
        animation: patientTourPulse 1.8s ease-in-out infinite;
    }

    @keyframes patientTourPulse {
        0%, 100% { box-shadow: 0 0 0 3px #48cae4, 0 0 0 8px rgba(72, 202, 228, .24), 0 0 24px rgba(72, 202, 228, .38), 0 0 0 9999px rgba(3, 35, 53, .42); }
        50% { box-shadow: 0 0 0 3px #48cae4, 0 0 0 9px rgba(72, 202, 228, .18), 0 0 30px rgba(72, 202, 228, .5), 0 0 0 9999px rgba(3, 35, 53, .42); }
    }

    .patient-tour-tooltip {
        position: fixed;
        z-index: 5210;
        width: min(420px, calc(100vw - 20px));
        box-sizing: border-box;
        padding: 16px 16px 15px;
        border: 1px solid #cde8f3;
        border-radius: 14px;
        background: #fff;
        color: #10233f;
        box-shadow: 0 18px 48px rgba(2, 62, 138, .28);
    }

    .patient-tour-tooltip::before {
        content: "";
        position: absolute;
        width: 12px;
        height: 12px;
        background: #fff;
        border-left: 1px solid #cde8f3;
        border-top: 1px solid #cde8f3;
        opacity: 0;
    }

    .patient-tour-tooltip[data-placement="top"]::before {
        bottom: -7px;
        left: 50%;
        margin-left: -6px;
        transform: rotate(225deg);
        opacity: 1;
    }

    .patient-tour-tooltip[data-placement="bottom"]::before {
        top: -7px;
        left: 50%;
        margin-left: -6px;
        transform: rotate(45deg);
        opacity: 1;
    }

    .patient-tour-tooltip[data-placement="left"]::before {
        right: -7px;
        top: 50%;
        margin-top: -6px;
        transform: rotate(135deg);
        opacity: 1;
    }

    .patient-tour-tooltip[data-placement="right"]::before {
        left: -7px;
        top: 50%;
        margin-top: -6px;
        transform: rotate(-45deg);
        opacity: 1;
    }

    .patient-tour-head,
    .patient-tour-actions {
        display: flex;
        align-items: center;
    }

    .patient-tour-head {
        justify-content: space-between;
        gap: 10px;
        margin-bottom: 8px;
    }

    .patient-tour-badge {
        display: inline-flex;
        align-items: center;
        padding: 4px 10px;
        border-radius: 999px;
        background: #eaf8fc;
        color: #0b4f80;
        font-size: .75rem;
        font-weight: 800;
    }

    .patient-tour-close {
        width: 28px;
        height: 28px;
        border: 0;
        border-radius: 8px;
        background: transparent;
        color: #60727d;
        font-size: 1.1rem;
        line-height: 1;
        cursor: pointer;
    }

    .patient-tour-close:hover {
        background: #f1f8fb;
        color: #023e8a;
    }

    .patient-tour-progress {
        width: 100%;
        height: 6px;
        margin-bottom: 10px;
        overflow: hidden;
        border-radius: 999px;
        background: #dbeff6;
    }

    .patient-tour-progress > span {
        display: block;
        height: 100%;
        border-radius: 999px;
        background: linear-gradient(135deg, #48cae4 0%, #0077b6 100%);
        transition: width .2s ease;
    }

    .patient-tour-tooltip h3 {
        margin: 0 0 6px;
        color: #023e8a;
        font-size: 1.05rem;
        font-weight: 800;
    }

    .patient-tour-tooltip p {
        margin: 0;
        color: #60727d;
        font-size: .92rem;
        line-height: 1.5;
    }

    .patient-tour-actions {
        justify-content: space-between;
        gap: 10px;
        margin-top: 15px;
    }

    .patient-tour-actions .left-actions,
    .patient-tour-actions .right-actions {
        display: flex;
        align-items: center;
        gap: 8px;
    }

    .patient-tour-btn {
        min-height: 38px;
        padding: 8px 13px;
        border: 0;
        border-radius: 9px;
        font-family: inherit;
        font-size: .84rem;
        font-weight: 800;
        cursor: pointer;
    }

    .patient-tour-btn.skip {
        background: #f1f8fb;
        color: #60727d;
    }

    .patient-tour-btn.back {
        background: #eaf8fc;
        color: #0b4f80;
    }

    .patient-tour-btn.next {
        background: linear-gradient(135deg, #48cae4 0%, #0077b6 100%);
        color: #fff;
    }

    .patient-tour-btn:disabled {
        cursor: not-allowed;
        opacity: .45;
    }

    .patient-tour-highlight {
        position: relative;
        z-index: 5202 !important;
        border-radius: 10px !important;
        box-shadow: 0 0 0 3px #48cae4, 0 0 0 8px rgba(72, 202, 228, .18), 0 14px 28px rgba(2, 62, 138, .2) !important;
        pointer-events: none !important;
    }

    body.patient-tour-nav-visible #mainNav .patient-tour-highlight {
        background: #ffffff !important;
        border-color: rgba(72, 202, 228, .78) !important;
        color: #023e8a !important;
        opacity: 1 !important;
        filter: none !important;
        box-shadow: 0 0 0 3px #48cae4, 0 0 0 8px rgba(72, 202, 228, .24), 0 12px 24px rgba(2, 62, 138, .24) !important;
    }

    body.patient-tour-nav-visible #mainNav .patient-tour-highlight .nav-ui-icon,
    body.patient-tour-nav-visible #mainNav .patient-tour-highlight .nav-chevron {
        color: #023e8a !important;
    }

    .patient-tour-history-open {
        position: relative !important;
        z-index: 5202 !important;
    }

    .patient-tour-history-open .nav-submenu,
    .patient-tour-history-open .nav-subitem {
        z-index: 5202 !important;
    }

    body.patient-tour-history-visible #mainNav,
    body.patient-tour-history-visible .patient-history-group,
    body.patient-tour-history-visible .patient-history-group .nav-submenu {
        z-index: 5202 !important;
    }

    body.patient-tour-nav-visible header,
    body.patient-tour-nav-visible #mainNav {
        z-index: 5202 !important;
    }

    @media (min-width: 901px) {
        body.patient-tour-history-visible header {
            z-index: 5202 !important;
        }

        body.patient-tour-history-visible .patient-history-group .nav-submenu {
            display: grid !important;
            grid-template-rows: 1fr !important;
        }

        body.patient-tour-history-visible .patient-history-group .nav-submenu-inner {
            overflow: visible !important;
        }

        body.patient-tour-history-visible .patient-history-group .nav-subitem {
            display: flex !important;
            visibility: visible !important;
            opacity: 1 !important;
        }
    }

    @media (max-width: 900px) {
        body.patient-tour-nav-visible header {
            z-index: 5206 !important;
        }

        body.patient-tour-nav-visible #mainNav {
            z-index: 5207 !important;
        }

        body.patient-tour-nav-visible .patient-tour-focus {
            z-index: 5209 !important;
        }

        body.patient-tour-nav-visible #mainNav .patient-tour-highlight {
            position: relative !important;
            z-index: 5208 !important;
            background: #ffffff !important;
            border-color: rgba(72, 202, 228, .78) !important;
            color: #023e8a !important;
            opacity: 1 !important;
            filter: none !important;
            box-shadow: 0 0 0 3px #48cae4, 0 0 0 8px rgba(72, 202, 228, .24), 0 12px 24px rgba(2, 62, 138, .24) !important;
        }

        body.patient-tour-nav-visible #mainNav .patient-tour-highlight .nav-ui-icon,
        body.patient-tour-nav-visible #mainNav .patient-tour-highlight .nav-chevron {
            color: #023e8a !important;
        }

        body.patient-tour-history-visible #mainNav .patient-history-group .nav-submenu {
            display: block !important;
            position: fixed !important;
            right: 18px !important;
            bottom: 106px !important;
            z-index: 5208 !important;
            width: min(220px, calc(100vw - 38px)) !important;
            max-width: none !important;
        }

        body.patient-tour-history-visible #mainNav .patient-history-group .nav-submenu-inner {
            display: flex !important;
            flex-direction: column !important;
            gap: 6px !important;
            overflow: visible !important;
        }

        body.patient-tour-history-visible #mainNav .patient-history-group .nav-subitem {
            display: flex !important;
            visibility: visible !important;
            opacity: 1 !important;
        }

        .patient-tour-focus {
            border-radius: 10px;
        }

        .patient-tour-tooltip {
            left: 10px !important;
            right: 10px !important;
            top: 10px !important;
            bottom: auto !important;
            width: auto;
            max-height: min(31vh, 250px);
            overflow: auto;
            border-radius: 12px;
            padding: 10px 12px;
        }

        .patient-tour-tooltip::before {
            display: none;
        }

        .patient-tour-actions {
            flex-direction: row;
            align-items: center;
            gap: 6px;
            margin-top: 8px;
        }

        .patient-tour-actions .left-actions,
        .patient-tour-actions .right-actions {
            width: auto;
            gap: 6px;
        }

        .patient-tour-actions .patient-tour-btn {
            min-height: 32px;
            padding: 6px 10px;
            font-size: .74rem;
        }

        .patient-tour-head {
            margin-bottom: 5px;
        }

        .patient-tour-badge {
            padding: 3px 8px;
            font-size: .68rem;
        }

        .patient-tour-close {
            width: 24px;
            height: 24px;
            font-size: 1rem;
        }

        .patient-tour-progress {
            height: 4px;
            margin-bottom: 7px;
        }

        .patient-tour-tooltip h3 {
            margin-bottom: 3px;
            font-size: .95rem;
        }

        .patient-tour-tooltip p {
            display: -webkit-box;
            margin: 0;
            overflow: hidden;
            font-size: .78rem;
            line-height: 1.3;
            -webkit-box-orient: vertical;
            -webkit-line-clamp: 3;
        }
    }

    /* Patient dashboard refresh */
    .patient-dashboard {
        display: grid;
        gap: 18px;
    }

    .dashboard-welcome-banner {
        display: grid;
        grid-template-columns: auto minmax(0, 1fr) minmax(330px, .95fr);
        gap: 16px;
        align-items: center;
        min-height: 168px;
        padding: 18px 26px;
        overflow: hidden;
        border: 1px solid rgba(202, 240, 248, .55);
        border-radius: 18px;
        background: linear-gradient(115deg, #24c9d2 0%, #32afea 52%, #79d9f3 100%);
        box-shadow: 0 16px 34px rgba(2, 62, 138, .16);
        color: #fff;
    }

    .dashboard-welcome-banner .patient-profile-avatar {
        width: 86px;
        height: 86px;
        line-height: 86px;
        border-color: rgba(255, 255, 255, .9);
        background: #e3f4ff;
        color: #0568c3;
        font-size: 1.85rem;
    }

    .dashboard-welcome-copy {
        min-width: 0;
    }

    .dashboard-welcome-copy .new-welcome-badge {
        display: none;
    }

    .dashboard-welcome-copy h2 {
        margin: 0 0 8px;
        color: #fff !important;
        font-size: 1.85rem;
        line-height: 1.12;
    }

    .dashboard-welcome-copy p {
        max-width: 520px;
        margin: 0;
        color: #fff !important;
        font-size: .95rem;
        line-height: 1.5;
    }

    .dashboard-welcome-actions {
        margin-top: 14px;
    }

    .dashboard-welcome-actions .primary-btn {
        background: #fff !important;
        color: #0568c3 !important;
        box-shadow: 0 10px 20px rgba(1, 57, 105, .18);
    }

    .dashboard-welcome-art {
        display: grid;
        place-items: center;
        min-height: 136px;
        color: #0b78bf;
    }

    .dashboard-welcome-art svg {
        width: min(100%, 350px);
        height: auto;
        overflow: visible;
    }

    .dashboard-main-grid {
        display: grid;
        grid-template-columns: minmax(0, 1.55fr) minmax(290px, .8fr);
        gap: 18px;
        align-items: stretch;
    }

    .dashboard-main-column {
        display: grid;
        gap: 18px;
        min-width: 0;
    }

    .dashboard-main-grid > aside {
        display: flex;
        min-width: 0;
    }

    .dashboard-card {
        min-width: 0;
        padding: 20px;
        border: 1px solid #d5e9f2;
        border-radius: 14px;
        background: #fff;
        box-shadow: 0 10px 26px rgba(25, 76, 110, .08);
    }

    .dashboard-queue-card {
        display: grid;
        grid-template-columns: minmax(170px, 1.05fr) minmax(145px, 1fr) minmax(145px, 1fr) minmax(185px, 1.2fr);
        align-items: center;
        align-self: start;
        min-width: 0;
        padding: 16px 18px;
        border: 1px solid #a8d4ef;
        border-radius: 14px;
        background: #fff;
        box-shadow: 0 10px 26px rgba(25, 76, 110, .1);
    }

    .dashboard-queue-brand {
        display: flex;
        min-width: 0;
        align-items: center;
        gap: 14px;
        padding-right: 18px;
    }

    .dashboard-queue-brand > svg {
        flex: 0 0 auto;
        width: 54px;
        height: 54px;
        fill: none;
        stroke: #079ed1;
        stroke-linecap: round;
        stroke-linejoin: round;
        stroke-width: 2.2;
    }

    .dashboard-queue-brand h3 {
        margin: 0;
        color: #102d63;
        font-size: 1.32rem;
        line-height: 1.2;
    }

    .dashboard-queue-stat {
        min-width: 0;
        min-height: 76px;
        padding: 7px 14px;
        border-left: 1px solid #b7d1e4;
        text-align: center;
    }

    .dashboard-queue-stat-label {
        display: block;
        color: #102d63;
        font-size: .78rem;
        font-weight: 800;
        line-height: 1.2;
    }

    .dashboard-queue-stat-label > svg {
        width: 20px;
        height: 20px;
        fill: none;
        stroke: #079ed1;
        stroke-linecap: round;
        stroke-linejoin: round;
        stroke-width: 2;
        vertical-align: middle;
    }

    .dashboard-queue-stat strong {
        display: flex;
        min-height: 48px;
        align-items: center;
        justify-content: center;
        margin-top: 6px;
        padding: 5px 12px;
        border-radius: 13px;
        color: #0b3e8f;
        font-size: clamp(1.45rem, 2.3vw, 2rem);
        line-height: 1.05;
        overflow-wrap: anywhere;
    }

    .dashboard-queue-number strong {
        background: #dff2ff;
    }

    .dashboard-queue-serving strong {
        background: #def8e8;
        color: #087c37;
    }

    .dashboard-queue-position strong {
        background: #fff5d5;
        color: #102d63;
        font-size: clamp(1.15rem, 1.8vw, 1.55rem);
    }

    .dashboard-queue-position-label {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
    }

    .dashboard-queue-position-label svg {
        width: 20px;
        height: 20px;
        fill: none;
        stroke: #e7aa00;
        stroke-linecap: round;
        stroke-linejoin: round;
        stroke-width: 2;
    }

    .dashboard-queue-stat strong.is-empty {
        color: #6b7d89;
        font-size: 1rem;
    }

    .dashboard-queue-stat strong.is-message {
        font-size: 1rem;
    }

    .dashboard-card-header {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 14px;
        margin-bottom: 16px;
    }

    .dashboard-card-title {
        display: grid;
        grid-template-columns: 30px minmax(0, 1fr);
        align-items: start;
        column-gap: 12px;
        min-width: 0;
    }

    .dashboard-card-title > svg {
        width: 30px;
        height: 30px;
        margin-top: 1px;
        fill: none;
        stroke: #079ed1;
        stroke-linecap: round;
        stroke-linejoin: round;
        stroke-width: 2.1;
    }

    .dashboard-card-title > div,
    .dashboard-card-title > h3 {
        min-width: 0;
    }

    .dashboard-card h3 {
        margin: 0;
        color: #073b4c;
        font-size: 1.28rem;
        line-height: 1.2;
    }

    .dashboard-card-header p {
        margin: 5px 0 0;
        color: #6a7e89;
        font-size: .88rem;
        line-height: 1.45;
    }

    .dashboard-link {
        display: inline-flex;
        flex: 0 0 auto;
        align-items: center;
        gap: 6px;
        color: #0077b6;
        font-size: .88rem;
        font-weight: 800;
        text-decoration: none;
        white-space: nowrap;
    }

    .dashboard-link:hover {
        color: #023e8a;
        text-decoration: underline;
    }

    .dashboard-upcoming-item {
        display: grid;
        grid-template-columns: 68px minmax(0, 1fr) auto;
        gap: 12px;
        align-items: center;
        padding: 10px;
        border: 1px solid #d9edf5;
        border-radius: 11px;
        background: #f7fcff;
    }

    .dashboard-upcoming-item + .dashboard-upcoming-item {
        margin-top: 8px;
    }

    .dashboard-date-tile {
        display: grid;
        overflow: hidden;
        border: 1px solid #cce7f2;
        border-radius: 10px;
        background: #fff;
        text-align: center;
        box-shadow: 0 5px 12px rgba(7, 59, 76, .06);
    }

    .dashboard-date-tile span {
        padding: 4px 3px;
        background: #087fc1;
        color: #fff;
        font-size: .68rem;
        font-weight: 800;
        letter-spacing: .05em;
    }

    .dashboard-date-tile strong {
        padding: 6px 3px 7px;
        color: #0563ad;
        font-size: 1.55rem;
        line-height: 1;
    }

    .dashboard-upcoming-copy {
        min-width: 0;
    }

    .dashboard-upcoming-copy strong {
        display: block;
        overflow: hidden;
        color: #073b4c;
        font-size: 1rem;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .dashboard-upcoming-meta {
        display: flex;
        flex-wrap: wrap;
        gap: 6px 10px;
        margin-top: 6px;
        color: #60727d;
        font-size: .78rem;
    }

    .dashboard-upcoming-meta span {
        display: inline-flex;
        align-items: center;
        gap: 5px;
    }

    .dashboard-upcoming-meta svg {
        width: 16px;
        height: 16px;
        fill: none;
        stroke: #168eb8;
        stroke-linecap: round;
        stroke-linejoin: round;
        stroke-width: 1.8;
    }

    .dashboard-upcoming-actions {
        display: grid;
        justify-items: end;
        gap: 7px;
    }

    .dashboard-status-badge {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 5px 8px;
        border-radius: 999px;
        background: #e2f8eb;
        color: #177343;
        font-size: .68rem;
        font-weight: 800;
        white-space: nowrap;
    }

    .dashboard-status-badge.pending {
        background: #fff4d9;
        color: #8a5a00;
    }

    .dashboard-status-badge svg {
        width: 14px;
        height: 14px;
        fill: currentColor;
        stroke: none;
    }

    .dashboard-view-details {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-height: 32px;
        padding: 6px 12px;
        border: 1px solid #087fc1;
        border-radius: 8px;
        color: #0874b4;
        font-size: .78rem;
        font-weight: 800;
        text-decoration: none;
    }

    .dashboard-view-details:hover {
        background: #eef9fd;
    }

    .dashboard-empty-state {
        display: grid;
        justify-items: center;
        gap: 7px;
        padding: 25px 16px;
        border: 1px dashed #c7e4ef;
        border-radius: 11px;
        background: #f8fcfe;
        text-align: center;
    }

    .dashboard-empty-state svg {
        width: 32px;
        height: 32px;
        fill: none;
        stroke: #0d91bd;
        stroke-linecap: round;
        stroke-linejoin: round;
        stroke-width: 1.8;
    }

    .dashboard-empty-state strong {
        color: #073b4c;
        font-size: .98rem;
    }

    .dashboard-empty-state p {
        max-width: 420px;
        margin: 0;
        color: #6a7e89;
        font-size: .86rem;
        line-height: 1.45;
    }

    .dashboard-empty-state .primary-btn {
        display: none;
    }

    .dashboard-history-tabs {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        border-bottom: 1px solid #dcecf3;
    }

    .dashboard-history-tab {
        position: relative;
        min-width: 0;
        padding: 8px 10px;
        border: 0;
        background: transparent;
        color: #60758a;
        font: inherit;
        font-size: .88rem;
        font-weight: 800;
        cursor: pointer;
    }

    .dashboard-history-tab::after {
        position: absolute;
        right: 0;
        bottom: -1px;
        left: 0;
        height: 3px;
        background: transparent;
        content: "";
    }

    .dashboard-history-tab.is-active {
        color: #078bc0;
    }

    .dashboard-history-tab.is-active::after {
        background: #16a8d0;
    }

    .dashboard-history-panel {
        padding-top: 8px;
    }

    .dashboard-history-panel[hidden] {
        display: none;
    }

    .dashboard-history-table-wrap {
        overflow-x: auto;
    }

    .dashboard-history-table {
        width: 100%;
        border-collapse: collapse;
        color: #284c61;
        font-size: .82rem;
    }

    .dashboard-history-table th,
    .dashboard-history-table td {
        padding: 8px 8px;
        border-bottom: 1px solid #e5f0f4;
        text-align: left;
        vertical-align: middle;
    }

    .dashboard-history-table th {
        background: #f1f8fc;
        color: #567083;
        font-size: .72rem;
        font-weight: 800;
        letter-spacing: .02em;
        text-transform: uppercase;
    }

    .dashboard-history-table tbody tr:last-child td {
        border-bottom: 0;
    }

    .dashboard-history-table td:first-child {
        color: #31576d;
        font-weight: 700;
        white-space: nowrap;
    }

    .dashboard-history-empty {
        padding: 16px 10px;
        color: #6a7e89;
        font-size: .86rem;
        text-align: center;
    }

    .dashboard-history-footer {
        display: flex;
        justify-content: flex-end;
        margin-top: 8px;
    }

    .dashboard-profile-card {
        display: grid;
        width: 100%;
        height: 100%;
        box-sizing: border-box;
        gap: 16px;
    }

    .dashboard-profile-card .dashboard-card-title h3,
    .dashboard-profile-card .dashboard-profile-progress-head,
    .dashboard-profile-card .dashboard-contact-copy strong {
        color: #0a477f;
    }

    .dashboard-profile-identity {
        display: flex;
        align-items: center;
        gap: 13px;
        min-width: 0;
        padding: 13px;
        border: 1px solid #d9eaf2;
        border-radius: 11px;
        background: #f8fcff;
    }

    .dashboard-profile-identity .patient-profile-avatar {
        flex: 0 0 64px;
        width: 64px;
        height: 64px;
        line-height: 64px;
        border-color: #c9eafe;
        background: #e4f4ff;
        color: #0874c1;
        box-shadow: none;
        font-size: 1.2rem;
    }

    .dashboard-profile-identity strong {
        display: block;
        overflow: hidden;
        color: #0a477f;
        font-size: 1rem;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .dashboard-profile-identity span {
        display: block;
        margin-top: 4px;
        color: #607b95;
        font-size: .84rem;
    }

    .dashboard-profile-progress {
        display: grid;
        gap: 8px;
    }

    .dashboard-profile-progress-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        color: #073b4c;
        font-size: .82rem;
        font-weight: 800;
    }

    .dashboard-profile-progress .progress-track {
        margin: 0;
    }

    .dashboard-contact-list {
        display: grid;
        gap: 9px;
        padding-top: 4px;
        border-top: 1px solid #e0edf2;
    }

    .dashboard-contact-row {
        display: flex;
        align-items: center;
        gap: 10px;
        min-width: 0;
        color: #34596d;
        font-size: .82rem;
    }

    .dashboard-contact-row > svg {
        flex: 0 0 19px;
        width: 19px;
        height: 19px;
        fill: none;
        stroke: #078bc0;
        stroke-linecap: round;
        stroke-linejoin: round;
        stroke-width: 1.8;
    }

    .dashboard-contact-copy {
        display: grid;
        min-width: 0;
        gap: 2px;
    }

    .dashboard-contact-copy strong {
        color: #073b4c;
        font-size: .78rem;
    }

    .dashboard-contact-copy span {
        overflow: hidden;
        color: #607b95;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .dashboard-contact-status {
        margin-left: auto;
        padding: 4px 7px;
        border-radius: 999px;
        background: #e2f8eb;
        color: #177343;
        font-size: .67rem;
        font-weight: 800;
        white-space: nowrap;
    }

    .dashboard-contact-status.missing {
        background: #fff4d9;
        color: #8a5a00;
    }

    .dashboard-profile-note {
        padding: 11px 12px;
        border-radius: 9px;
        background: #eef9fd;
        color: #315b70;
        font-size: .8rem;
        line-height: 1.45;
    }

    .dashboard-profile-card > .primary-btn {
        width: 100%;
    }

    @media (max-width: 900px) {
        body.app-role-patient .patient-shell {
            width: calc(100% - 24px);
            max-width: none;
        }

        .dashboard-welcome-banner,
        .dashboard-main-grid {
            grid-template-columns: 1fr;
        }

        .dashboard-welcome-banner {
            min-height: 0;
            padding: 24px;
        }

        .dashboard-welcome-art {
            display: none;
        }

        .dashboard-welcome-copy h2 {
            font-size: 1.7rem;
        }

        .dashboard-main-grid > aside {
            display: block;
        }

        .dashboard-profile-card {
            height: auto;
        }
    }

    @media (max-width: 600px) {
        .patient-shell {
            padding-bottom: 24px;
        }

        .dashboard-card {
            padding: 14px;
        }

        .dashboard-welcome-banner {
            grid-template-columns: auto minmax(0, 1fr);
            gap: 12px;
            padding: 16px;
            border-radius: 16px;
        }

        .dashboard-welcome-banner .patient-profile-avatar {
            width: 60px;
            height: 60px;
            line-height: 60px;
            font-size: 1.2rem;
        }

        .dashboard-welcome-copy h2 {
            font-size: 1.28rem;
        }

        .dashboard-welcome-copy p {
            font-size: .78rem;
            line-height: 1.35;
        }

        .dashboard-welcome-actions {
            grid-column: 2;
            margin-top: 10px;
        }

        .dashboard-welcome-actions .primary-btn {
            width: auto;
            max-width: 100%;
            padding: 10px 14px;
            font-size: .84rem;
        }

        .dashboard-card-header {
            gap: 8px;
            margin-bottom: 12px;
        }

        .dashboard-card-title {
            grid-template-columns: 30px minmax(0, 1fr);
            column-gap: 8px;
        }

        .dashboard-card-title > svg {
            width: 30px;
            height: 30px;
        }

        .dashboard-card h3 {
            font-size: 1.08rem;
        }

        .dashboard-link {
            font-size: .82rem;
        }

        .dashboard-empty-state {
            gap: 5px;
            padding: 18px 10px;
        }

        .dashboard-empty-state .primary-btn {
            width: auto;
            max-width: 100%;
            padding: 10px 14px;
            font-size: .84rem;
        }

        .dashboard-upcoming-item {
            grid-template-columns: 58px minmax(0, 1fr);
            gap: 10px;
            padding: 9px;
        }

        .dashboard-upcoming-actions {
            grid-column: 2;
            justify-items: start;
            grid-template-columns: auto auto;
            align-items: center;
        }

        .dashboard-upcoming-copy strong {
            white-space: normal;
        }

        .dashboard-history-table {
            font-size: .78rem;
        }

        .dashboard-history-table th,
        .dashboard-history-table td {
            padding: 7px 5px;
        }

        .dashboard-history-tab {
            padding-top: 7px;
            padding-right: 5px;
            padding-bottom: 7px;
            padding-left: 5px;
            font-size: .78rem;
        }

        .dashboard-queue-card {
            grid-template-columns: 58px minmax(0, 1fr) minmax(108px, .82fr);
            grid-template-rows: auto auto auto;
            grid-template-areas:
                "icon title position"
                "icon number position"
                "icon serving serving";
            gap: 0 9px;
            align-content: start;
            padding: 10px 12px;
        }

        .dashboard-queue-brand {
            display: contents;
        }

        .dashboard-queue-brand > svg {
            grid-area: icon;
            align-self: center;
            width: 44px;
            height: 44px;
        }

        .dashboard-queue-brand h3 {
            grid-area: title;
            align-self: end;
            padding: 0 2px;
            font-size: 1.04rem;
        }

        .dashboard-queue-stat {
            min-height: 0;
            border-left: 0;
            padding: 2px 0;
            text-align: left;
        }

        .dashboard-queue-number {
            grid-area: number;
        }

        .dashboard-queue-serving {
            grid-area: serving;
            display: grid;
            grid-template-columns: auto minmax(0, 1fr);
            align-items: center;
            gap: 8px;
            padding-top: 5px;
        }

        .dashboard-queue-serving .dashboard-queue-stat-label {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: .92rem;
        }

        .dashboard-queue-serving strong {
            min-height: 30px;
            justify-content: center;
            margin-top: 0;
            padding: 4px 9px;
            font-size: 1.08rem;
        }

        .dashboard-queue-position {
            grid-area: position;
            align-self: stretch;
            padding-left: 9px;
            border-left: 1px solid #b7d1e4;
        }

        .dashboard-queue-position strong {
            min-height: 62px;
            padding: 5px;
            font-size: 1.02rem;
            text-align: center;
        }

        .dashboard-queue-position-label {
            flex-wrap: wrap;
            font-size: .75rem;
            line-height: 1.15;
        }

        .dashboard-queue-stat strong.is-message,
        .dashboard-queue-stat strong.is-empty {
            font-size: .86rem;
        }
    }

';

$additionalHeadLinks = '
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.6.2/cropper.min.css" crossorigin="anonymous" referrerpolicy="no-referrer">
';

include 'includes/header.php';
?>
    <main class="patient-shell">
        <?php if ($showNotificationsPage): ?>
        <section class="patient-notifications-page" aria-labelledby="patientNotificationsTitle">
            <div class="patient-notifications-hero">
                <div>
                    <span class="patient-notifications-kicker">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 7h18s-3 0-3-7"/><path d="M10 20a2 2 0 0 0 4 0"/></svg>
                        Notifications
                    </span>
                    <h3 id="patientNotificationsTitle">Appointment notifications</h3>
                    <p>Open an update to view the appointment details, approval, cancellation, or schedule change.</p>
                </div>
                <div class="patient-notifications-actions">
                    <span class="patient-notifications-count"><?php echo (int) $patientUnreadNotificationCount; ?> unread</span>
                    <?php if ($patientUnreadNotificationCount > 0): ?>
                        <form method="post" action="patients?notifications=1">
                            <input type="hidden" name="patient_action" value="mark_notifications_read">
                            <button type="submit" class="primary-btn">Mark all read</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (empty($patientNotifications)): ?>
                <div class="panel">
                    <div class="empty-state">
                        <h3>No notifications yet</h3>
                        <p>Appointment updates from the clinic will appear here.</p>
                    </div>
                </div>
            <?php else: ?>
                <div class="patient-notification-list">
                    <?php foreach ($patientNotifications as $notification): ?>
                        <?php
                        $notificationMeta = patient_notification_meta($notification);
                        $notificationUrl = trim((string) ($notification['target_url'] ?? 'patients_view_appointments'));
                        $notificationUrl = $notificationUrl !== '' ? $notificationUrl : 'patients_view_appointments';
                        if (!preg_match('/^(?:https?:)?\/\//i', $notificationUrl)) {
                            $notificationUrl = preg_replace('/\.php(?=[?#]|$)/i', '', $notificationUrl);
                        }
                        $notificationUnread = empty($notification['read_at']);
                        $notificationTimestamp = strtotime((string) ($notification['created_at'] ?? ''));
                        $notificationTime = $notificationTimestamp ? date('M d, Y g:i A', $notificationTimestamp) : '';
                        ?>
                        <a class="patient-notification-card <?php echo htmlspecialchars($notificationMeta['class']); ?><?php echo $notificationUnread ? ' unread' : ''; ?>" href="<?php echo htmlspecialchars($notificationUrl); ?>">
                            <span class="patient-notification-card-icon" aria-hidden="true">
                                <svg viewBox="0 0 24 24"><path d="<?php echo htmlspecialchars($notificationMeta['icon']); ?>"/></svg>
                            </span>
                            <span>
                                <h4><?php echo htmlspecialchars((string) ($notification['title'] ?? 'Appointment update')); ?></h4>
                                <p><?php echo htmlspecialchars((string) ($notification['message'] ?? '')); ?></p>
                                <span class="patient-notification-meta">
                                    <?php if ($notificationTime !== ''): ?>
                                        <span><?php echo htmlspecialchars($notificationTime); ?></span>
                                    <?php endif; ?>
                                    <span class="patient-notification-status"><?php echo htmlspecialchars($notificationMeta['label']); ?></span>
                                    <span><?php echo $notificationUnread ? 'Unread' : 'Read'; ?></span>
                                </span>
                            </span>
                            <span class="patient-notification-card-action">Open Details</span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
        <?php else: ?>
        <div class="patient-dashboard">
        <section class="dashboard-welcome-banner" aria-labelledby="dashboardWelcomeTitle">
            <div aria-hidden="true">
                <span class="patient-profile-avatar"><?php echo htmlspecialchars($profileInitials); ?></span>
            </div>
            <div class="dashboard-welcome-copy">
                <h2 id="dashboardWelcomeTitle"><?php echo htmlspecialchars($welcomeTitle); ?></h2>
                <p>Manage your appointments and clinic visits.</p>
                <div class="dashboard-welcome-actions">
                    <a href="book_appointment?start=1" class="primary-btn">Book Appointment</a>
                </div>
            </div>
            <div class="dashboard-welcome-art" aria-hidden="true">
                <svg viewBox="0 0 430 190" role="img">
                    <title>Calendar and stethoscope</title>
                    <circle cx="286" cy="88" r="82" fill="#8fe0f0" opacity=".38"/>
                    <path d="M110 171c-34-13-57-39-68-77 37 6 64 26 79 61Z" fill="#16b8ce" opacity=".72"/>
                    <path d="M140 178c-9-42 1-73 28-101 14 38 6 72-15 105Z" fill="#0c9dcc" opacity=".8"/>
                    <path d="M340 174c18-36 44-57 79-62-9 34-30 59-69 76Z" fill="#20b5d4" opacity=".62"/>
                    <path d="M364 145c7-38 26-62 58-77 0 35-17 63-50 83Z" fill="#0a8fc4" opacity=".66"/>
                    <path d="M208 58h18v-18h12v18h18v12h-18v18h-12V70h-18Z" fill="#54cfe6" opacity=".9"/>
                    <path d="M108 27h164a13 13 0 0 1 13 13v105a13 13 0 0 1-13 13H108a13 13 0 0 1-13-13V40a13 13 0 0 1 13-13Z" fill="#f2fcff" opacity=".98"/>
                    <path d="M95 62h190" stroke="#37bddb" stroke-width="11"/>
                    <path d="M130 15v34M236 15v34" stroke="#e7fbff" stroke-width="11" stroke-linecap="round"/>
                    <g fill="#bdebf5"><rect x="119" y="78" width="25" height="22" rx="5"/><rect x="158" y="78" width="25" height="22" rx="5"/><rect x="197" y="78" width="25" height="22" rx="5"/><rect x="236" y="78" width="25" height="22" rx="5"/><rect x="119" y="113" width="25" height="22" rx="5"/><rect x="158" y="113" width="25" height="22" rx="5"/><rect x="197" y="113" width="25" height="22" rx="5"/></g>
                    <rect x="236" y="113" width="25" height="22" rx="5" fill="#168ed0"/>
                    <path d="M306 40c21 0 35 15 35 34v25c0 29 20 48 45 48 23 0 37-16 37-36 0-20-13-34-30-34-16 0-29 12-29 28" fill="none" stroke="#0b6fb7" stroke-width="9" stroke-linecap="round"/>
                    <circle cx="364" cy="133" r="21" fill="none" stroke="#0b6fb7" stroke-width="8"/><path d="M364 154v10c0 14-11 24-25 24h-18" fill="none" stroke="#0b6fb7" stroke-width="8" stroke-linecap="round"/>
                </svg>
            </div>
        </section>

        <?php if ($pageMessage): ?>
            <div class="profile-alert success"><?php echo htmlspecialchars($pageMessage); ?></div>
        <?php endif; ?>
        <?php if ($pageError): ?>
            <div class="profile-alert error"><?php echo htmlspecialchars($pageError); ?></div>
        <?php endif; ?>

        <div class="dashboard-main-grid">
            <div class="dashboard-main-column">
                <section class="dashboard-queue-card" id="myQueuePanel" aria-labelledby="myQueueTitle" data-queue-endpoint="patients?queue_status=1">
                    <div class="dashboard-queue-brand">
                        <svg viewBox="0 0 48 48" aria-hidden="true"><circle cx="24" cy="13" r="6"/><circle cx="10" cy="18" r="4.5"/><circle cx="38" cy="18" r="4.5"/><path d="M12 39c0-7 5.1-12 12-12s12 5 12 12M3 36c0-5.3 3.1-9 8-9 2.2 0 4.1.7 5.6 2M45 36c0-5.3-3.1-9-8-9-2.2 0-4.1.7-5.6 2"/></svg>
                        <h3 id="myQueueTitle">My Queue</h3>
                    </div>
                    <div class="dashboard-queue-stat dashboard-queue-number">
                        <span class="dashboard-queue-stat-label">My Queue Number</span>
                        <strong data-queue-number><?php echo htmlspecialchars((string) ($myQueueSnapshot['queue_number'] ?? '--')); ?></strong>
                    </div>
                    <div class="dashboard-queue-stat dashboard-queue-serving">
                        <span class="dashboard-queue-stat-label"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>Now Serving</span>
                        <strong data-queue-now-serving><?php echo htmlspecialchars((string) ($myQueueSnapshot['now_serving'] ?? '--')); ?></strong>
                    </div>
                    <div class="dashboard-queue-stat dashboard-queue-position">
                        <span class="dashboard-queue-stat-label dashboard-queue-position-label"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="3"/><circle cx="5" cy="10" r="2"/><circle cx="19" cy="10" r="2"/><path d="M6 20c.2-3.7 2.2-6 6-6s5.8 2.3 6 6M1.8 18c.2-2.6 1.6-4.2 4-4.2 1.1 0 2 .3 2.8 1M22.2 18c-.2-2.6-1.6-4.2-4-4.2-1.1 0-2 .3-2.8 1"/></svg>Your Position</span>
                        <strong data-queue-position><?php echo htmlspecialchars((string) ($myQueueSnapshot['position_label'] ?? 'No active queue')); ?></strong>
                    </div>
                </section>
                <section class="dashboard-card" id="upcomingAppointmentsPanel">
                    <div class="dashboard-card-header"><div class="dashboard-card-title"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 3v3M16 3v3M4 9h16M5 5h14a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1Z"/><path d="M8 13h3M13 13h3M8 17h3"/></svg><div><h3>Upcoming Appointments</h3><p>Your next scheduled clinic visit.</p></div></div><a href="patients_my_appointments" class="dashboard-link">See all <span aria-hidden="true">&rarr;</span></a></div>
                    <?php if ($nextAppointment): ?>
                        <?php $nextAppointmentDateStamp = strtotime((string) ($nextAppointment['appointment_date'] ?? '')); $nextAppointmentStatusClass = patient_status_class($nextAppointment['status'] ?? 'pending'); $nextAppointmentStatusLabel = $nextAppointmentStatusClass === 'cancelled' ? 'Cancelled' : ucfirst($nextAppointmentStatusClass); ?>
                        <div class="dashboard-upcoming-item"><div class="dashboard-date-tile" aria-label="<?php echo htmlspecialchars(patient_format_date($nextAppointment['appointment_date'] ?? '')); ?>"><span><?php echo $nextAppointmentDateStamp ? htmlspecialchars(strtoupper(date('M', $nextAppointmentDateStamp))) : 'DATE'; ?></span><strong><?php echo $nextAppointmentDateStamp ? (int) date('j', $nextAppointmentDateStamp) : '--'; ?></strong></div><div class="dashboard-upcoming-copy"><strong><?php echo htmlspecialchars(patient_booking_label($nextAppointment['booking_type'] ?? null)); ?></strong><div class="dashboard-upcoming-meta"><span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 3v3M16 3v3M4 9h16M5 5h14a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1H5a1 1 0 0 1-1 1V6a1 1 0 0 1 1-1Z"/></svg><?php echo htmlspecialchars(patient_format_date($nextAppointment['appointment_date'] ?? '')); ?></span><span><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg><?php echo htmlspecialchars(patient_format_time($nextAppointment['appointment_time'] ?? '')); ?></span></div></div><div class="dashboard-upcoming-actions"><span class="dashboard-status-badge <?php echo htmlspecialchars($nextAppointmentStatusClass); ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg><?php echo htmlspecialchars($nextAppointmentStatusLabel); ?></span><a href="patients_my_appointments?highlight=<?php echo (int) ($nextAppointment['id'] ?? 0); ?>" class="dashboard-view-details">View details</a></div></div>
                        <?php foreach (array_slice($upcomingAppointments, 1) as $upcomingAppointment): ?>
                            <?php $upcomingDateStamp = strtotime((string) ($upcomingAppointment['appointment_date'] ?? '')); $upcomingStatusClass = patient_status_class($upcomingAppointment['status'] ?? 'pending'); $upcomingStatusLabel = $upcomingStatusClass === 'cancelled' ? 'Cancelled' : ucfirst($upcomingStatusClass); ?>
                            <div class="dashboard-upcoming-item"><div class="dashboard-date-tile" aria-label="<?php echo htmlspecialchars(patient_format_date($upcomingAppointment['appointment_date'] ?? '')); ?>"><span><?php echo $upcomingDateStamp ? htmlspecialchars(strtoupper(date('M', $upcomingDateStamp))) : 'DATE'; ?></span><strong><?php echo $upcomingDateStamp ? (int) date('j', $upcomingDateStamp) : '--'; ?></strong></div><div class="dashboard-upcoming-copy"><strong><?php echo htmlspecialchars(patient_booking_label($upcomingAppointment['booking_type'] ?? null)); ?></strong><div class="dashboard-upcoming-meta"><span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 3v3M16 3v3M4 9h16M5 5h14a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1Z"/></svg><?php echo htmlspecialchars(patient_format_date($upcomingAppointment['appointment_date'] ?? '')); ?></span><span><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg><?php echo htmlspecialchars(patient_format_time($upcomingAppointment['appointment_time'] ?? '')); ?></span></div></div><div class="dashboard-upcoming-actions"><span class="dashboard-status-badge <?php echo htmlspecialchars($upcomingStatusClass); ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg><?php echo htmlspecialchars($upcomingStatusLabel); ?></span><a href="patients_my_appointments?highlight=<?php echo (int) ($upcomingAppointment['id'] ?? 0); ?>" class="dashboard-view-details">View details</a></div></div>
                            <?php if (!empty($upcomingAppointment['reschedule_request_id'])): ?><div class="profile-alert" style="margin-top:12px;">A reschedule request is waiting for clinic approval.</div><?php endif; ?>
                        <?php endforeach; ?>
                        <?php if (!empty($nextAppointment['reschedule_request_id'])): ?><div class="profile-alert" style="margin-top:12px;">A reschedule request is waiting for clinic approval.</div><?php endif; ?>
                    <?php else: ?><div class="dashboard-empty-state"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 3v3M16 3v3M4 9h16M5 5h14a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1Z"/><path d="M8 14h8M8 17h5"/></svg><strong>No upcoming appointments</strong><p>You have no scheduled visits yet. Start a booking when you are ready.</p><a href="book_appointment?start=1" class="primary-btn">Book Appointment</a></div><?php endif; ?>
                </section>
                <section class="dashboard-card" id="recentHistoryPanel">
                    <div class="dashboard-card-header"><div class="dashboard-card-title"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 12a8 8 0 1 0 2.3-5.7"/><path d="M4 5v4h4M12 8v4l3 2"/></svg><div><h3>Recent History</h3><p>Your latest appointment and queue records.</p></div></div></div>
                    <div class="dashboard-history-tabs" role="tablist" aria-label="Recent history type"><button type="button" class="dashboard-history-tab is-active" role="tab" aria-selected="true" aria-controls="appointmentHistoryPanel" data-history-tab="appointments">Appointment History</button><button type="button" class="dashboard-history-tab" role="tab" aria-selected="false" aria-controls="queueHistoryPanel" data-history-tab="queue">Queue History</button></div>
                    <div class="dashboard-history-panel" id="appointmentHistoryPanel" role="tabpanel" data-history-panel="appointments"><?php if ($appointmentHistory): ?><div class="dashboard-history-table-wrap"><table class="dashboard-history-table"><thead><tr><th>Date</th><th>Service</th><th>Status</th></tr></thead><tbody><?php foreach ($appointmentHistory as $historyAppointment): ?><?php $historyAppointmentStatus = patient_status_class($historyAppointment['status'] ?? 'completed'); ?><tr><td><?php echo htmlspecialchars(patient_format_date($historyAppointment['appointment_date'] ?? '')); ?></td><td><?php echo htmlspecialchars(patient_booking_label($historyAppointment['booking_type'] ?? null)); ?></td><td><span class="dashboard-status-badge <?php echo htmlspecialchars($historyAppointmentStatus); ?>"><?php echo htmlspecialchars(ucfirst($historyAppointmentStatus)); ?></span></td></tr><?php endforeach; ?></tbody></table></div><?php else: ?><div class="dashboard-history-empty">No appointment history yet.</div><?php endif; ?></div>
                    <div class="dashboard-history-panel" id="queueHistoryPanel" role="tabpanel" data-history-panel="queue" hidden><?php if ($queueHistory): ?><div class="dashboard-history-table-wrap"><table class="dashboard-history-table"><thead><tr><th>Date</th><th>Queue No.</th><th>Status</th></tr></thead><tbody><?php foreach ($queueHistory as $historyQueue): ?><?php $historyQueueStatus = patient_status_class($historyQueue['status'] ?? 'completed'); ?><tr><td><?php echo htmlspecialchars(patient_format_date($historyQueue['queue_date'] ?? '')); ?></td><td><?php echo htmlspecialchars((string) ($historyQueue['queue_number'] ?? '--')); ?></td><td><span class="dashboard-status-badge <?php echo htmlspecialchars($historyQueueStatus); ?>"><?php echo htmlspecialchars(ucfirst($historyQueueStatus)); ?></span></td></tr><?php endforeach; ?></tbody></table></div><?php else: ?><div class="dashboard-history-empty">No queue history yet.</div><?php endif; ?></div>
                    <div class="dashboard-history-footer"><a href="patients_appointment_history" class="dashboard-link" data-history-view-all>View All History <span aria-hidden="true">&rarr;</span></a></div>
                </section>
            </div>
            <aside><section class="dashboard-card dashboard-profile-card" id="profile"><div class="dashboard-card-title"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="3.5"/><path d="M5 20c.7-3.2 3.1-5 7-5s6.3 1.8 7 5"/></svg><h3>My Profile</h3></div><div class="dashboard-profile-identity"><?php if ($profilePhotoUrl): ?><img src="<?php echo htmlspecialchars($profilePhotoUrl); ?>" alt="Profile photo" class="patient-profile-avatar"><?php else: ?><span class="patient-profile-avatar"><?php echo htmlspecialchars($profileInitials); ?></span><?php endif; ?><div><strong><?php echo htmlspecialchars($profileDisplayName); ?></strong><span>My account</span></div></div><div class="dashboard-profile-progress"><div class="dashboard-profile-progress-head"><span>Profile completion</span><span><?php echo (int) $profileScore; ?>%</span></div><div class="progress-track" aria-label="Profile completeness"><div class="progress-bar" style="--value: <?php echo $profileScore; ?>%;"></div></div></div><div class="dashboard-contact-list" aria-label="Contact verification status"><div class="dashboard-contact-row"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m4 7 8 6 8-6"/></svg><div class="dashboard-contact-copy"><strong>Email</strong><span><?php echo htmlspecialchars($profileEmailMissing ? 'Add your email address' : (string) ($userDetails['email'] ?? '')); ?></span></div><span class="dashboard-contact-status<?php echo $profileEmailVerified ? '' : ' missing'; ?>"><?php echo $profileEmailMissing ? 'Not added' : ($profileEmailVerified ? 'Verified' : 'Needs review'); ?></span></div><div class="dashboard-contact-row"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6.6 3.5 9 3l2 5-2.1 1.7a15 15 0 0 0 5.4 5.4L16 13l5 2 .5 2.4a2 2 0 0 1-2.1 2.4C11 19.2 4.8 13 4.2 4.6A2 2 0 0 1 6.6 3.5Z"/></svg><div class="dashboard-contact-copy"><strong>Contact number</strong><span><?php echo htmlspecialchars($profilePhoneMissing ? 'Add your contact number' : (string) ($userDetails['phone'] ?? '')); ?></span></div><span class="dashboard-contact-status<?php echo $profilePhoneVerified ? '' : ' missing'; ?>"><?php echo $profilePhoneMissing ? 'Not added' : ($profilePhoneVerified ? 'Verified' : 'Needs review'); ?></span></div></div><div class="dashboard-profile-note">Keep your contact details updated so the clinic can send appointment reminders.</div><button type="button" class="primary-btn" id="openProfileFromBtn">Edit My Profile</button></section></aside>
        </div>
        </div>

        <?php if (false): ?>
        <div class="dashboard-layout">
            <div>
            <section class="panel" id="upcomingAppointmentsPanel">
                <div class="panel-header">
                    <div>
                        <h3>Upcoming Appointments</h3>
                        <p>Your next clinic visits and booking status.</p>
                    </div>
                    <a href="patients_view_appointments" class="plain-btn">See all</a>
                </div>

                <?php if ($nextAppointment): ?>
                    <div class="next-card">
                        <span class="next-card-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24"><path d="M8 3v3M16 3v3M5 8h14M6 5h12a1 1 0 0 1 1 1v13a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1z"/><path d="M8 12h3M13 12h3M8 16h3M13 16h3"/></svg>
                        </span>
                        <div>
                            <div class="next-card-title">Next appointment</div>
                            <div class="appointment-meta">
                                <span><?php echo patient_format_date($nextAppointment['appointment_date']); ?></span>
                                <span><?php echo patient_format_time($nextAppointment['appointment_time']); ?></span>
                                <span><?php echo htmlspecialchars(patient_booking_label($nextAppointment['booking_type'] ?? null)); ?></span>
                                <span class="appointment-ref">Queue No. <?php echo htmlspecialchars((string) (($nextAppointment['queue_number'] ?? '') ?: 'Not generated')); ?></span>
                            </div>
                            <?php if (!empty($nextAppointment['reschedule_request_id'])): ?>
                                <div class="reschedule-request-note patient-reschedule-card-note">
                                    <div class="patient-reschedule-detail">
                                        <strong>Original schedule remains active:</strong> <?php echo htmlspecialchars(appointment_reschedule_request_date_label((string) ($nextAppointment['reschedule_original_date'] ?: $nextAppointment['appointment_date']), (string) ($nextAppointment['reschedule_original_time'] ?: $nextAppointment['appointment_time']))); ?><br>
                                        <strong>Requested schedule:</strong> <?php echo htmlspecialchars(appointment_reschedule_request_date_label((string) $nextAppointment['reschedule_requested_date'], (string) $nextAppointment['reschedule_requested_time'])); ?> <span>(Pending approval)</span>
                                    </div>
                                    <div class="patient-reschedule-compact">
                                        <strong>Reschedule pending</strong>
                                        <span>Requested: <?php echo htmlspecialchars(appointment_reschedule_request_date_label((string) $nextAppointment['reschedule_requested_date'], (string) $nextAppointment['reschedule_requested_time'])); ?></span>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if (empty($appointments)): ?>
                    <div class="empty-state">
                        <h3>No upcoming appointments</h3>
                        <p>You have no scheduled visits yet. Start a booking when you are ready.</p>
                        <a href="book_appointment?start=1" class="primary-btn">Book Your First Appointment</a>
                    </div>
                <?php else: ?>
                    <div class="appointment-list">
                        <?php foreach ($appointments as $appointment): ?>
                            <?php
                            $statusClass = patient_status_class($appointment['status'] ?? '');
                            $doctorName = trim((string) ($appointment['doctor_name'] ?? ''));
                            $doctorText = $doctorName !== '' ? $doctorName : 'Clinic staff';
                            $bookingType = strtolower((string) ($appointment['booking_type'] ?? ''));
                            $statusLabel = $statusClass === 'cancelled' ? 'Cancelled' : ucfirst($statusClass);
                            $hasPendingReschedule = !empty($appointment['reschedule_request_id']);
                            $originalScheduleDate = (string) ($appointment['reschedule_original_date'] ?? '') ?: (string) ($appointment['appointment_date'] ?? '');
                            $originalScheduleTime = (string) ($appointment['reschedule_original_time'] ?? '') ?: (string) ($appointment['appointment_time'] ?? '');
                            $originalScheduleLabel = $hasPendingReschedule
                                ? appointment_reschedule_request_date_label($originalScheduleDate, $originalScheduleTime)
                                : '';
                            $requestedScheduleLabel = $hasPendingReschedule
                                ? appointment_reschedule_request_date_label((string) ($appointment['reschedule_requested_date'] ?? ''), (string) ($appointment['reschedule_requested_time'] ?? ''))
                                : '';
                            $hasRejectedReschedule = !empty($appointment['rejected_reschedule_request_id']);
                            $rejectedRescheduleReason = trim((string) ($appointment['rejected_reschedule_reason'] ?? '')) ?: 'Not provided';
                            $rejectedRescheduleNote = trim((string) ($appointment['rejected_reschedule_reason_text'] ?? '')) ?: 'Not provided';
                            $servicesText = appointment_detail_services_text($appointment);
                            $totalAmount = in_array($bookingType, ['consultation', 'ultrasound'], true)
                                ? 'PHP 0.00'
                                : 'PHP ' . number_format((float) ($appointment['total_display_price'] ?? 0), 2);
                            $notesText = trim((string) ($appointment['notes'] ?? ''));
                            $cancellationReason = trim((string) ($appointment['cancellation_reason'] ?? ''));
                            $cancellationDetails = trim((string) ($appointment['cancellation_details'] ?? ''));
                            $queueNumber = trim((string) ($appointment['queue_number'] ?? ''));
                            $queueStatus = strtolower(trim((string) ($appointment['queue_status'] ?? '')));
                            $canCancelAppointment = !in_array($queueStatus, ['serving', 'completed'], true);
                            $detailPayload = [
                                'queueNumber' => $queueNumber !== '' ? $queueNumber : 'Not generated',
                                'patient' => $profileDisplayName,
                                'doctor' => $doctorName !== '' ? $doctorName : 'Not Assigned',
                                'date' => patient_format_date($appointment['appointment_date'] ?? ''),
                                'time' => patient_format_time($appointment['appointment_time'] ?? ''),
                                'status' => $statusLabel,
                                'statusKey' => $statusClass,
                                'bookingType' => patient_booking_label($appointment['booking_type'] ?? null),
                                'bookingTypeKey' => $bookingType,
                                'totalAmount' => $totalAmount,
                                'services' => $servicesText,
                                'hasPendingReschedule' => $hasPendingReschedule,
                                'originalSchedule' => $originalScheduleLabel,
                                'requestedSchedule' => $requestedScheduleLabel,
                                'rescheduleReason' => trim((string) ($appointment['reschedule_reason'] ?? '')) ?: 'Not provided',
                                'rescheduleReasonDetails' => trim((string) ($appointment['reschedule_reason_details'] ?? '')),
                                'rescheduleRequestedByRole' => trim((string) ($appointment['reschedule_requested_by_role'] ?? '')),
                                'hasRejectedReschedule' => $hasRejectedReschedule,
                                'rejectedRescheduleReason' => $rejectedRescheduleNote,
                                'rejectionReason' => $rejectedRescheduleReason,
                                'rejectedRescheduleReasonDetails' => trim((string) ($appointment['rejected_reschedule_reason_details'] ?? '')),
                                'rejectionReasonDetails' => trim((string) ($appointment['rejected_reschedule_rejection_details'] ?? '')),
                                'hasAdminReschedule' => !empty($appointment['admin_reschedule_request_id']),
                                'adminRescheduleReason' => trim((string) ($appointment['admin_reschedule_reason'] ?? '')),
                                'adminRescheduleReasonDetails' => trim((string) ($appointment['admin_reschedule_reason_details'] ?? '')),
                                'notes' => appointment_detail_notes_text($appointment),
                                'cancellationReason' => $cancellationReason !== '' ? $cancellationReason : 'None',
                                'cancellationDetails' => $cancellationDetails !== '' ? $cancellationDetails : 'None',
                            ];
                            ?>
                            <article class="appointment-row" tabindex="0" data-appointment='<?php echo htmlspecialchars(json_encode($detailPayload), ENT_QUOTES, 'UTF-8'); ?>'>
                                <div class="date-box">
                                    <?php echo htmlspecialchars(patient_format_date($appointment['appointment_date'])); ?>
                                    <small><?php echo htmlspecialchars(patient_format_time($appointment['appointment_time'])); ?></small>
                                </div>
                                <div class="appointment-main">
                                    <strong><?php echo htmlspecialchars(patient_booking_label($appointment['booking_type'] ?? null)); ?></strong>
                                    <div class="appointment-meta">
                                        <?php if ($bookingType === 'consultation' || !in_array($bookingType, ['consultation', 'ultrasound', 'package', 'individual'], true)): ?>
                                            <span><?php echo htmlspecialchars($doctorText); ?></span>
                                        <?php endif; ?>
                                        <span class="appointment-ref">Queue No. <?php echo htmlspecialchars((string) (($appointment['queue_number'] ?? '') ?: 'Not generated')); ?></span>
                                        <?php if (!in_array($bookingType, ['consultation', 'ultrasound'], true) && isset($appointment['total_display_price']) && $appointment['total_display_price'] !== null): ?>
                                            <span>Total: PHP <?php echo number_format((float) $appointment['total_display_price'], 2); ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <?php if (!empty($appointment['reschedule_request_id'])): ?>
                                        <div class="reschedule-request-note patient-reschedule-card-note">
                                            <div class="patient-reschedule-detail">
                                                <strong>Original:</strong> <?php echo htmlspecialchars(appointment_reschedule_request_date_label((string) ($appointment['reschedule_original_date'] ?: $appointment['appointment_date']), (string) ($appointment['reschedule_original_time'] ?: $appointment['appointment_time']))); ?><br>
                                                <strong>Requested:</strong> <?php echo htmlspecialchars(appointment_reschedule_request_date_label((string) $appointment['reschedule_requested_date'], (string) $appointment['reschedule_requested_time'])); ?> <span>(Pending approval)</span>
                                            </div>
                                            <div class="patient-reschedule-compact">
                                                <strong>Reschedule pending</strong>
                                                <span>Requested: <?php echo htmlspecialchars(appointment_reschedule_request_date_label((string) $appointment['reschedule_requested_date'], (string) $appointment['reschedule_requested_time'])); ?></span>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <div class="appointment-status">
                                    <div class="status-stack">
                                        <span class="status-badge <?php echo htmlspecialchars($statusClass); ?>">
                                            <?php echo htmlspecialchars($statusLabel); ?>
                                        </span>
                                        <?php if ($hasPendingReschedule): ?>
                                            <span class="status-badge reschedule">Reschedule</span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="appointment-side">
                                    <?php if (in_array($statusClass, ['pending', 'confirmed'], true)): ?>
                                        <div class="appointment-action-stack <?php echo $canCancelAppointment ? 'has-cancel' : 'no-cancel'; ?>">
                                            <?php if ($canCancelAppointment): ?>
                                                <form method="post" action="patients" data-patient-cancel-form>
                                                    <input type="hidden" name="patient_action" value="cancel_appointment">
                                                    <input type="hidden" name="appointment_id" value="<?php echo (int) $appointment['id']; ?>">
                                                    <button type="submit" class="cancel-inline" data-cancel-message="Are you sure you want to cancel this appointment?">Cancel</button>
                                                </form>
                                            <?php endif; ?>
                                            <button type="button" class="patient-details-inline" data-open-patient-details>Details</button>
                                            <?php if (appointment_reschedule_is_patient_editable($appointment) && empty($appointment['reschedule_request_id'])): ?>
                                                    <button type="button" class="btn btn-reschedule patient-reschedule-btn"
                                                        data-open-reschedule
                                                        data-appointment-id="<?php echo (int) $appointment['id']; ?>"
                                                        data-reschedule-date="<?php echo htmlspecialchars((string) ($appointment['appointment_date'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                                        data-reschedule-time="<?php echo htmlspecialchars((string) ($appointment['appointment_time'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                                        data-reschedule-label="Current schedule: <?php echo htmlspecialchars(patient_format_date($appointment['appointment_date'] ?? '') . ' at ' . patient_format_time($appointment['appointment_time'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                                        data-reschedule-mode="<?php echo $statusClass === 'pending' ? 'pending' : 'confirmed'; ?>">Reschedule</button>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                    <div class="appointment-pagination" aria-label="Upcoming appointments pagination">
                        <span>Showing <?php echo (int) $appointmentsShowingFrom; ?> to <?php echo (int) $appointmentsShowingTo; ?> of <?php echo (int) $upcomingCount; ?> appointments.</span>
                        <div class="pagination-controls">
                            <?php if ($appointmentsPage > 1): ?>
                                <a class="pagination-btn" href="patients?upcoming_page=<?php echo $appointmentsPage - 1; ?>" aria-label="Previous appointments">&lsaquo;</a>
                            <?php else: ?>
                                <span class="pagination-btn is-disabled" aria-hidden="true">&lsaquo;</span>
                            <?php endif; ?>
                            <span class="pagination-page" aria-current="page"><?php echo (int) $appointmentsPage; ?></span>
                            <?php if ($appointmentsPage < $appointmentsTotalPages): ?>
                                <a class="pagination-btn" href="patients?upcoming_page=<?php echo $appointmentsPage + 1; ?>" aria-label="Next appointments">&rsaquo;</a>
                            <?php else: ?>
                                <span class="pagination-btn is-disabled" aria-hidden="true">&rsaquo;</span>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </section>

            </div>

            <aside>
                <section class="panel" id="profile">
                    <div class="panel-header">
                        <div>
                            <h3>My Profile</h3>
                        </div>
                    </div>

                    <button type="button" class="profile-card-mini" id="openProfileFromCard">
                        <?php if ($profilePhotoUrl): ?>
                            <img src="<?php echo htmlspecialchars($profilePhotoUrl); ?>" alt="Profile photo" class="patient-profile-avatar">
                        <?php else: ?>
                            <span class="patient-profile-avatar"><?php echo htmlspecialchars($profileInitials); ?></span>
                        <?php endif; ?>
                        <div>
                            <strong><?php echo htmlspecialchars($profileDisplayName); ?></strong>
                            <span>Update photo, crop, rotate, and edit details</span>
                        </div>
                    </button>

                    <?php if (!empty($profileVerificationNeeds)): ?>
                        <div class="profile-verify-reminder">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 9v4"/><path d="M12 17h.01"/><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/></svg>
                            <span>
                                <strong>Need to verify <?php echo htmlspecialchars(implode(' and ', $profileVerificationNeeds)); ?></strong>
                                Add your <?php echo htmlspecialchars(implode(' and ', $profileVerificationNeeds)); ?> in My Profile so the clinic can send appointment updates.
                            </span>
                        </div>
                    <?php endif; ?>

                    <button type="button" class="primary-btn" id="openProfileFromBtn" style="width:100%;">Edit My Profile</button>

                    <div class="progress-track" aria-label="Profile completeness" style="margin-top:14px;">
                        <div class="progress-bar" style="--value: <?php echo $profileScore; ?>%;"></div>
                    </div>
                    <p style="margin:0;color:#60727d;font-size:.9rem;"><?php echo $profileScore; ?>% complete</p>
                </section>

                <section class="panel">
                    <div class="panel-header">
                        <div>
                            <h3>Contact Readiness</h3>
                            <p>Details used for reminders and clinic follow-ups.</p>
                        </div>
                    </div>
                    <div class="readiness-list">
                        <?php foreach ($readinessItems as $item): ?>
                            <div class="readiness-item">
                                <div>
                                    <strong><?php echo htmlspecialchars($item['label']); ?></strong>
                                    <span><?php echo htmlspecialchars($item['detail']); ?></span>
                                </div>
                                <div class="readiness-status <?php echo $item['ready'] ? '' : 'missing'; ?>">
                                    <?php echo $item['ready'] ? 'Completed' : 'Missing'; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>
            </aside>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </main>

    <?php if ($isNewPatientWelcome && !$showNotificationsPage): ?>
    <div class="patient-tour-overlay" id="patientTourOverlay" aria-hidden="true"></div>
    <?php endif; ?>

    <div class="patient-appointment-modal" id="patientAppointmentDetailsModal" aria-hidden="true">
        <section class="patient-appointment-dialog" role="dialog" aria-modal="true" aria-labelledby="patientAppointmentDetailsTitle">
            <div class="patient-appointment-head">
                <div>
                    <h3 id="patientAppointmentDetailsTitle">Appointment details</h3>
                    <p id="patientAppointmentDetailsSub">Review schedule and notes</p>
                </div>
                <button type="button" class="patient-modal-close" data-patient-modal-close aria-label="Close">&times;</button>
            </div>
            <div class="patient-appointment-body">
                <div class="patient-detail-summary" id="patientAppointmentSummary"></div>
                <dl class="patient-detail-grid" id="patientAppointmentGrid"></dl>
                <div class="patient-detail-notes" id="patientAppointmentNotes"></div>
            </div>
            <div class="patient-appointment-actions">
                <button type="button" class="plain-btn" data-patient-modal-close>Close</button>
            </div>
        </section>
    </div>

    <div class="patient-appointment-modal" id="patientCancelModal" aria-hidden="true">
        <section class="patient-appointment-dialog patient-cancel-dialog" role="dialog" aria-modal="true" aria-labelledby="patientCancelTitle">
            <div class="patient-appointment-head">
                <div>
                    <h3 id="patientCancelTitle">Confirm action</h3>
                    <p id="patientCancelText">Are you sure you want to cancel this appointment?</p>
                </div>
                <button type="button" class="patient-modal-close" data-patient-modal-close aria-label="Close">&times;</button>
            </div>
            <div class="patient-cancel-reason">
                <label for="patientCancelReason">Cancellation reason</label>
                <select id="patientCancelReason" aria-label="Cancellation reason">
                    <option value="" selected disabled>Select a reason</option>
                    <option value="No longer available">No longer available</option>
                    <option value="Schedule conflict">Schedule conflict</option>
                    <option value="Medical emergency">Medical emergency</option>
                    <option value="Transportation problem">Transportation problem</option>
                    <option value="Financial reason">Financial reason</option>
                    <option value="Booked by mistake">Booked by mistake</option>
                    <option value="Found another clinic">Found another clinic</option>
                    <option value="Other reason">Other reason</option>
                </select>
                <div class="cancel-details-field" data-cancel-details-field style="display:none;">
                    <label for="patientCancelDetails">Additional details <span>(optional)</span></label>
                    <textarea id="patientCancelDetails" maxlength="1000" placeholder="Add more details if needed"></textarea>
                </div>
                <div class="patient-cancel-error" id="patientCancelReasonError">Please add a reason before continuing.</div>
            </div>
            <div class="patient-appointment-actions">
                <button type="button" class="patient-cancel-back" data-patient-modal-close>Back</button>
                <button type="button" class="patient-cancel-continue" id="patientCancelYes">Yes, continue</button>
            </div>
        </section>
    </div>

    <div class="patient-appointment-modal" id="patientCancelSuccessModal" aria-hidden="true">
        <section class="patient-appointment-dialog patient-cancel-success-dialog" role="dialog" aria-modal="true" aria-labelledby="patientCancelSuccessTitle">
            <div class="patient-cancel-success-body">
                <span class="patient-cancel-success-icon" aria-hidden="true">✓</span>
                <h3 id="patientCancelSuccessTitle">Appointment cancelled successfully</h3>
                <p aria-live="polite">Your appointment cancellation has been saved successfully.</p>
                <button type="button" class="patient-cancel-continue" id="patientCancelSuccessOk">OK</button>
            </div>
        </section>
    </div>

    <div class="profile-modal-overlay" id="patientProfileModal" role="dialog" aria-modal="true" aria-labelledby="patientProfileModalTitle">
        <div class="profile-modal">
            <div class="profile-modal-header">
                <h3 id="patientProfileModalTitle">My Profile</h3>
                <button type="button" class="profile-modal-close" id="closeProfileModal" aria-label="Close profile editor">&times;</button>
            </div>
            <div class="profile-modal-body">
                <form method="post" action="patients?profile=1" class="profile-main-form" id="patientProfileForm" enctype="multipart/form-data">
                <input type="hidden" name="profile_action" value="update_profile">
                <input type="hidden" name="profile_photo_cropped" id="profile_photo_cropped" value="">

                <div class="photo-editor-panel">
                    <h4>Profile picture</h4>
                    <p class="photo-help-text">Add or change your picture, then crop and zoom it before saving.</p>
                    <label class="photo-preview-wrap<?php echo $profilePhotoUrl ? ' has-photo' : ''; ?>" id="photoPreviewWrap" for="profilePhotoInput" aria-label="Add or change profile picture">
                        <?php if ($profilePhotoUrl): ?>
                            <img src="<?php echo htmlspecialchars($profilePhotoUrl); ?>" alt="Current profile photo" onerror="this.style.display='none';this.nextElementSibling.style.display='flex';this.closest('.photo-preview-wrap').classList.remove('has-photo');">
                        <?php endif; ?>
                        <span class="patient-profile-avatar photo-fallback" <?php echo $profilePhotoUrl ? 'style="display:none;"' : ''; ?>><?php echo htmlspecialchars($profileInitials); ?></span>
                        <span class="photo-preview-overlay">
                            <span class="photo-preview-icon">+</span>
                            <span class="photo-preview-copy">
                                <strong><?php echo $profilePhotoUrl ? 'Change photo' : 'Add photo'; ?></strong>
                                <span>Choose a photo, then crop and zoom it here.</span>
                            </span>
                        </span>
                    </label>
                    <div class="crop-stage" id="cropStage">
                        <img src="" alt="Crop preview" id="cropImage">
                    </div>
                    <p class="photo-crop-tip" id="photoCropTip">Drag the photo to crop it. Use zoom until the profile picture looks right.</p>
                    <div class="photo-file-name" id="photoFileName"></div>
                    <div class="photo-zoom-control" id="photoZoomControl">
                        <label for="photoZoomRange">
                            <span>Zoom</span>
                            <span id="photoZoomValue">0%</span>
                        </label>
                        <input type="range" id="photoZoomRange" min="-30" max="70" value="0" step="1">
                    </div>
                    <div class="photo-toolbar" id="photoToolbar" style="display:none;">
                        <button type="button" id="zoomInBtn">Zoom In</button>
                        <button type="button" id="zoomOutBtn">Zoom Out</button>
                        <button type="button" id="resetCropBtn">Reset Crop</button>
                    </div>
                    <label class="photo-upload-label">
                        Add / Change Photo
                        <input type="file" id="profilePhotoInput" accept="image/jpeg,image/png,image/webp">
                    </label>
                    <?php if ($profilePhotoUrl): ?>
                        <div class="photo-remove-row">
                            <input type="checkbox" name="remove_profile_photo" id="remove_profile_photo" value="1">
                            <label for="remove_profile_photo">Remove current photo</label>
                        </div>
                    <?php endif; ?>

                    <?php if ($profilePwdType !== '' && $profilePwdIdUrl !== null): ?>
                        <div class="pwd-profile-editor" id="pwdProfileEditor">
                            <h4>PWD ID</h4>
                            <p class="pwd-profile-help">Your registered PWD ID is shown below. You may replace the image when needed.</p>
                            <div class="pwd-profile-editor-row">
                                <div class="pwd-profile-preview-wrap">
                                    <img src="<?php echo htmlspecialchars($profilePwdIdUrl); ?>" id="pwdProfilePreview" data-original-src="<?php echo htmlspecialchars($profilePwdIdUrl); ?>" alt="Current PWD ID">
                                </div>
                                <div class="pwd-profile-change-actions">
                                    <label class="pwd-profile-change-button" for="pwdProfileInput">
                                        Change
                                        <input type="file" id="pwdProfileInput" name="profile_pwd_id" accept=".jpg,.jpeg,.png,image/jpeg,image/png">
                                    </label>
                                    <span class="pwd-profile-file-name" id="pwdProfileFileName">JPG, JPEG, or PNG up to 5 MB</span>
                                </div>
                            </div>
                            <span class="pwd-profile-error" id="pwdProfileError" role="alert"></span>
                        </div>
                    <?php endif; ?>
                </div>

                <div>
                    <div class="profile-form">
                        <div class="profile-form-grid">
                            <div class="profile-field">
                                <label for="modal_first_name">First name</label>
                                <input type="text" id="modal_first_name" name="first_name" maxlength="40" value="<?php echo htmlspecialchars($profileNameParts['first_name'] ?? ''); ?>" placeholder="Juan" required readonly aria-readonly="true">
                                <span class="field-hint">Registered name cannot be changed.</span>
                            </div>
                            <div class="profile-field">
                                <label for="modal_middle_name">Middle name / initial <span class="optional">(optional)</span></label>
                                <input type="text" id="modal_middle_name" name="middle_name" maxlength="4" value="<?php echo htmlspecialchars($profileNameParts['middle_name'] ?? ''); ?>" placeholder="M" readonly aria-readonly="true">
                                <span class="field-hint">Registered name cannot be changed.</span>
                            </div>
                            <div class="profile-field">
                                <label for="modal_last_name">Last name</label>
                                <input type="text" id="modal_last_name" name="last_name" maxlength="40" value="<?php echo htmlspecialchars($profileNameParts['last_name'] ?? ''); ?>" placeholder="Dela Cruz" required readonly aria-readonly="true">
                                <span class="field-hint">Registered name cannot be changed.</span>
                            </div>
                            <div class="profile-field">
                                <label for="modal_suffix">Suffix <span class="optional">(optional)</span></label>
                                <input type="text" id="modal_suffix" name="suffix" maxlength="6" value="<?php echo htmlspecialchars($profileNameParts['suffix'] ?? ''); ?>" placeholder="Jr" readonly aria-readonly="true">
                                <span class="field-hint">Registered name cannot be changed.</span>
                            </div>
                            <div class="profile-field">
                                <label for="modal_email">Email</label>
                                <input type="email" id="modal_email" name="email" value="<?php echo htmlspecialchars($userDetails['email'] ?? ''); ?>" placeholder="name@example.com"<?php echo $profileEmailVerified ? ' readonly' : ''; ?>>
                                <?php if ($profileEmailVerified): ?>
                                    <span class="field-hint">Verified email address cannot be changed.</span>
                                <?php elseif ($profileEmailMissing): ?>
                                    <span class="field-hint">Need to verify email address after saving.</span>
                                <?php endif; ?>
                            </div>
                            <div class="profile-field">
                                <label for="modal_phone">Phone</label>
                                <input type="text" id="modal_phone" name="phone" value="<?php echo htmlspecialchars($userDetails['phone'] ?? ''); ?>" placeholder="09XXXXXXXXX"<?php echo $profilePhoneVerified ? ' readonly' : ''; ?>>
                                <?php if ($profilePhoneVerified): ?>
                                    <span class="field-hint">Verified contact number cannot be changed.</span>
                                <?php elseif ($profilePhoneMissing): ?>
                                    <span class="field-hint">Need to verify contact number after saving.</span>
                                <?php endif; ?>
                            </div>
                            <div class="profile-field">
                                <label for="modal_gender">Sex</label>
                                <?php if ($profileGender !== ''): ?>
                                    <input type="text" id="modal_gender_display" value="<?php echo htmlspecialchars($profileGender); ?>" readonly>
                                    <input type="hidden" id="modal_gender" name="gender" value="<?php echo htmlspecialchars($profileGender); ?>">
                                <?php else: ?>
                                    <select id="modal_gender" name="gender" required>
                                        <option value="" hidden>Select Sex</option>
                                        <option value="Male">Male</option>
                                        <option value="Female">Female</option>
                                    </select>
                                    <span class="field-hint">Please complete this missing profile detail.</span>
                                <?php endif; ?>
                            </div>
                            <div class="profile-field">
                                <label for="modal_date_of_birth">Date of birth</label>
                                <input type="date" id="modal_date_of_birth" name="date_of_birth" data-birthday-picker value="<?php echo htmlspecialchars($userDetails['date_of_birth'] ?? ''); ?>" max="<?php echo date('Y-m-d'); ?>" readonly tabindex="-1" aria-readonly="true">
                            </div>
                            <div class="profile-field">
                                <label for="modal_civil_status">Civil status</label>
                                <select id="modal_civil_status" name="civil_status">
                                    <option value="">Select Civil Status</option>
                                    <?php foreach (['Single', 'Married', 'Widowed', 'Separated'] as $civilStatusOption): ?>
                                        <option value="<?php echo htmlspecialchars($civilStatusOption, ENT_QUOTES, 'UTF-8'); ?>" <?php echo (($userDetails['civil_status'] ?? '') === $civilStatusOption) ? 'selected' : ''; ?>><?php echo htmlspecialchars($civilStatusOption); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="profile-field">
                                <label>Age</label>
                                <input type="text" value="<?php echo htmlspecialchars($userDetails['age'] ?? 'Auto-calculated'); ?>" readonly>
                            </div>
                            <div class="profile-field full">
                                <label for="modal_address">Address</label>
                                <textarea id="modal_address" name="address" placeholder="House no., street, subdivision"><?php echo htmlspecialchars($userDetails['address'] ?? ''); ?></textarea>
                            </div>
                            <div class="profile-form-grid profile-location-grid">
                                <div class="profile-field">
                                    <label for="modal_province">Province</label>
                                    <select id="modal_province" name="province">
                                        <option value="Cavite" selected>Cavite</option>
                                    </select>
                                </div>
                                <div class="profile-field">
                                    <label for="modal_city">City / Municipality</label>
                                    <select id="modal_city" name="city">
                                        <option value="">Select city or municipality</option>
                                        <?php foreach ($patientCaviteCities as $cityOption): ?>
                                            <option value="<?php echo htmlspecialchars($cityOption, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $selectedProfileCity === $cityOption ? 'selected' : ''; ?>><?php echo htmlspecialchars($cityOption); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="profile-field">
                                    <label for="modal_barangay">Barangay</label>
                                    <select id="modal_barangay" name="barangay" <?php echo $selectedProfileCity === '' ? 'disabled' : ''; ?>>
                                        <option value="">Select barangay</option>
                                        <?php foreach ($selectedProfileBarangays as $barangayOption): ?>
                                            <option value="<?php echo htmlspecialchars($barangayOption, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $selectedProfileBarangay === $barangayOption ? 'selected' : ''; ?>><?php echo htmlspecialchars($barangayOption); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            <div class="profile-field">
                                <label for="modal_emergency_contact_name">Contact Person</label>
                                <input type="text" id="modal_emergency_contact_name" name="emergency_contact_name" value="<?php echo htmlspecialchars($userDetails['emergency_contact_name'] ?? ''); ?>">
                            </div>
                            <div class="profile-field">
                                <label for="modal_emergency_contact_relationship">Relationship</label>
                                <input type="text" id="modal_emergency_contact_relationship" name="emergency_contact_relationship" value="<?php echo htmlspecialchars($userDetails['emergency_contact_relationship'] ?? ''); ?>">
                            </div>
                            <div class="profile-field full">
                                <label for="modal_emergency_contact_number">Contact Number</label>
                                <input type="text" id="modal_emergency_contact_number" name="emergency_contact_number" value="<?php echo htmlspecialchars($userDetails['emergency_contact_number'] ?? ''); ?>">
                            </div>
                        </div>

                        <div class="profile-modal-actions">
                            <button type="submit" class="primary-btn">Save Profile</button>
                            <button type="button" class="plain-btn" id="cancelProfileModal">Cancel</button>
                        </div>
                    </div>
                </div>
                </form>

                <form method="post" action="patients?profile=1" class="profile-password-card" id="patientPasswordForm">
                    <input type="hidden" name="profile_action" value="change_password">
                    <div class="profile-password-card-header">
                        <span class="profile-password-card-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24"><path d="m21 2-2 2m-7.6 7.6a5.5 5.5 0 1 1-7.8 7.8 5.5 5.5 0 0 1 7.8-7.8Zm0 0L15.5 7.5m0 0 3 3 2-2-3-3m-2 2 2 2"/></svg>
                        </span>
                        <div>
                            <h4>Change Password</h4>
                            <p>Use a strong password with at least 8 characters, including upper and lower case letters, a number, and a special character.</p>
                        </div>
                    </div>
                    <div class="profile-form-grid">
                        <div class="profile-field">
                            <label for="modal_current_password">Current Password</label>
                            <div class="profile-password-input-wrap">
                                <input type="password" id="modal_current_password" name="current_password" autocomplete="current-password" placeholder="Enter current password" required>
                                <button type="button" class="profile-password-toggle" data-profile-password-toggle="modal_current_password" aria-label="Show current password" aria-pressed="false">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                                </button>
                            </div>
                        </div>
                        <div class="profile-field">
                            <label for="modal_new_password">New Password</label>
                            <div class="profile-password-input-wrap">
                                <input type="password" id="modal_new_password" name="new_password" autocomplete="new-password" placeholder="Enter new password" required>
                                <button type="button" class="profile-password-toggle" data-profile-password-toggle="modal_new_password" aria-label="Show new password" aria-pressed="false">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                                </button>
                            </div>
                        </div>
                        <div class="profile-field">
                            <label for="modal_confirm_new_password">Confirm New Password</label>
                            <div class="profile-password-input-wrap">
                                <input type="password" id="modal_confirm_new_password" name="confirm_new_password" autocomplete="new-password" placeholder="Confirm new password" required>
                                <button type="button" class="profile-password-toggle" data-profile-password-toggle="modal_confirm_new_password" aria-label="Show confirm password" aria-pressed="false">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                                </button>
                            </div>
                        </div>
                    </div>
                    <div class="profile-password-actions">
                        <button type="submit" class="primary-btn">Change Password</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <?php if ($pendingProfileChange): ?>
    <div class="profile-verification-overlay active" id="profileVerificationPopup" role="dialog" aria-modal="true" aria-labelledby="profileVerificationTitle">
        <form method="post" action="patients?profile=verify" class="profile-verification-card">
            <h3 id="profileVerificationTitle">Verify email, phone, or password change</h3>
            <p>Enter the 6-digit code sent to <strong><?php echo htmlspecialchars((string) ($pendingProfileChange['masked'] ?? 'your contact')); ?></strong>. Your other profile details are saved, but sensitive changes need this final check.</p>
            <?php if ($profileMessage !== ''): ?>
                <div class="profile-verification-alert success"><?php echo htmlspecialchars($profileMessage); ?></div>
            <?php endif; ?>
            <?php if ($profileError !== ''): ?>
                <div class="profile-verification-alert error"><?php echo htmlspecialchars($profileError); ?></div>
            <?php endif; ?>
            <input type="text" class="profile-verification-code" name="profile_verification_code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" placeholder="000000" aria-label="Profile verification code" autofocus>
            <div class="profile-verification-actions">
                <button type="submit" name="profile_verify_submit" value="verify" class="primary-btn" formnovalidate>Verify</button>
                <button type="submit" name="profile_verify_submit" value="resend" class="plain-btn" formnovalidate>Resend</button>
                <button type="submit" name="profile_verify_submit" value="cancel" class="plain-btn" formnovalidate>Cancel change</button>
            </div>
        </form>
    </div>
    <?php endif; ?>

    <div class="profile-feedback-overlay" id="profileSuccessPopup" role="dialog" aria-modal="true" aria-labelledby="profileSuccessTitle">
        <div class="profile-feedback-box success">
            <div class="profile-feedback-icon success">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
            </div>
            <h3 class="profile-feedback-title" id="profileSuccessTitle"><?php echo $profileNoChanges ? 'No changes made' : 'Profile Saved!'; ?></h3>
            <p class="profile-feedback-message"><?php echo $profileNoChanges ? 'You did not make any changes to your profile.' : 'Your profile has been saved successfully. All changes including your photo are now updated.'; ?></p>
            <button type="button" class="profile-feedback-btn success" id="profileSuccessOk">OK</button>
        </div>
    </div>

    <div class="profile-feedback-overlay" id="profileErrorPopup" role="dialog" aria-modal="true" aria-labelledby="profileErrorTitle">
        <div class="profile-feedback-box error">
            <div class="profile-feedback-icon error">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
            </div>
            <h3 class="profile-feedback-title" id="profileErrorTitle">Could Not Save Profile</h3>
            <p class="profile-feedback-message" id="profileErrorMessage"><?php echo htmlspecialchars($profileError ?: 'Please check your details and try again.'); ?></p>
            <button type="button" class="profile-feedback-btn error" id="profileErrorOk">Try Again</button>
        </div>
    </div>

    <script src="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.6.2/cropper.min.js" crossorigin="anonymous" referrerpolicy="no-referrer"></script>
    <script>
    (function() {
        const detailModal = document.getElementById('patientAppointmentDetailsModal');
        const detailSub = document.getElementById('patientAppointmentDetailsSub');
        const detailSummary = document.getElementById('patientAppointmentSummary');
        const detailGrid = document.getElementById('patientAppointmentGrid');
        const detailNotes = document.getElementById('patientAppointmentNotes');
        const cancelModal = document.getElementById('patientCancelModal');
        const cancelSuccessModal = document.getElementById('patientCancelSuccessModal');
        const cancelSuccessOk = document.getElementById('patientCancelSuccessOk');
        const cancelText = document.getElementById('patientCancelText');
        const cancelReason = document.getElementById('patientCancelReason');
        const cancelDetails = document.getElementById('patientCancelDetails');
        const cancelDetailsField = document.querySelector('[data-cancel-details-field]');
        const cancelReasonError = document.getElementById('patientCancelReasonError');
        const cancelYes = document.getElementById('patientCancelYes');
        let pendingCancelForm = null;
        let shouldReloadAfterSuccess = false;

        function escapeHtml(value) {
            return String(value ?? '').replace(/[&<>"']/g, function(char) {
                return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'}[char];
            });
        }

        function openPatientModal(modal) {
            if (!modal) return;
            modal.classList.add('is-open');
            modal.setAttribute('aria-hidden', 'false');
            document.body.style.overflow = 'hidden';
        }

        function closePatientModal(modal) {
            if (!modal) return;
            modal.classList.remove('is-open');
            modal.setAttribute('aria-hidden', 'true');
            document.body.style.overflow = '';
        }

        function closeAllPatientAppointmentModals() {
            if (shouldReloadAfterSuccess && cancelSuccessModal && cancelSuccessModal.classList.contains('is-open')) {
                window.location.href = 'patients';
                return;
            }
            closePatientModal(detailModal);
            closePatientModal(cancelModal);
            closePatientModal(cancelSuccessModal);
            pendingCancelForm = null;
            if (cancelReason) cancelReason.value = '';
            if (cancelDetails) cancelDetails.value = '';
            syncCancelDetailsField();
            if (cancelReasonError) cancelReasonError.classList.remove('is-open');
        }

        function syncCancelDetailsField() {
            const show = cancelReason && cancelReason.value === 'Other reason';
            if (cancelDetailsField) cancelDetailsField.style.display = show ? '' : 'none';
            if (!show && cancelDetails) cancelDetails.value = '';
        }

        if (cancelReason) cancelReason.addEventListener('change', syncCancelDetailsField);

        function showCancelSuccessModal() {
            shouldReloadAfterSuccess = true;
            closePatientModal(detailModal);
            closePatientModal(cancelModal);
            openPatientModal(cancelSuccessModal);
        }

        function showAppointmentDetails(row) {
            if (!row || !detailGrid) return;
            let data = {};
            try {
                data = JSON.parse(row.getAttribute('data-appointment') || '{}');
            } catch (error) {
                data = {};
            }
            var bookingType = String(data.bookingTypeKey || '').toLowerCase();
            var isKnownBookingType = ['consultation', 'ultrasound', 'package', 'individual'].indexOf(bookingType) !== -1;
            if (detailSummary) {
                var summaryItems = [
                    ['Queue number', data.queueNumber],
                    ['Status', data.status]
                ];
                if (bookingType !== 'consultation' && bookingType !== 'ultrasound') {
                    summaryItems.push(['Total', data.totalAmount]);
                }
                detailSummary.innerHTML = summaryItems.map(function(item) {
                    return '<div class="patient-detail-pill"><span>' + item[0] + '</span><strong>' + escapeHtml(item[1] || 'N/A') + '</strong></div>';
                }).join('');
            }
            var detailItems = [['Patient', data.patient]];
            if (!isKnownBookingType || bookingType === 'consultation') {
                detailItems.push(['Doctor', data.doctor]);
            }
            if (data.hasPendingReschedule) {
                detailItems.push(['Original schedule', data.originalSchedule]);
                detailItems.push(['Requested schedule', data.requestedSchedule + ' (Pending approval)']);
            } else {
                detailItems.push(['Date', data.date], ['Time', data.time]);
            }
            if (!isKnownBookingType || bookingType !== 'consultation') {
                detailItems.push(['Booking type', data.bookingType]);
            }
            if (!isKnownBookingType || bookingType === 'package' || bookingType === 'individual') {
                detailItems.push(['Services', data.services]);
            }
            detailGrid.innerHTML = detailItems.map(function(item) {
                return '<dt>' + item[0] + '</dt><dd>' + escapeHtml(item[1] || 'N/A') + '</dd>';
            }).join('');
            if (detailNotes) {
                if (data.hasPendingReschedule) {
                    detailNotes.style.display = '';
                    detailNotes.innerHTML = '<strong>Reschedule reason</strong><span>' + escapeHtml(data.rescheduleReason || 'Not provided') + '</span>';
                    if (data.rescheduleReasonDetails) detailNotes.innerHTML += '<strong style="margin-top:12px;">Additional details</strong><span>' + escapeHtml(data.rescheduleReasonDetails) + '</span>';
                } else if (data.hasRejectedReschedule) {
                    detailNotes.style.display = '';
                    detailNotes.innerHTML = '<strong>Reschedule reason</strong><span>' + escapeHtml(data.rejectedRescheduleReason || 'Not provided') + '</span>';
                    if (data.rejectedRescheduleReasonDetails) detailNotes.innerHTML += '<strong style="margin-top:12px;">Reschedule details</strong><span>' + escapeHtml(data.rejectedRescheduleReasonDetails) + '</span>';
                    detailNotes.innerHTML += '<strong style="margin-top:12px;">Rejection reason</strong><span>' + escapeHtml(data.rejectionReason || 'Not provided') + '</span>';
                    if (data.rejectionReasonDetails) detailNotes.innerHTML += '<strong style="margin-top:12px;">Rejection details</strong><span>' + escapeHtml(data.rejectionReasonDetails) + '</span>';
                } else if (data.hasAdminReschedule) {
                    detailNotes.style.display = '';
                    detailNotes.innerHTML = '<strong>Last admin reschedule reason</strong><span>' + escapeHtml(data.adminRescheduleReason || 'Not provided') + '</span>';
                    if (data.adminRescheduleReasonDetails) detailNotes.innerHTML += '<strong style="margin-top:12px;">Additional details</strong><span>' + escapeHtml(data.adminRescheduleReasonDetails) + '</span>';
                } else if (data.statusKey === 'cancelled') {
                    detailNotes.style.display = '';
                    detailNotes.innerHTML = '<strong>Cancellation reason</strong><span>' + escapeHtml(data.cancellationReason || 'None') + '</span>';
                    if (data.cancellationDetails && data.cancellationDetails !== 'None') {
                        detailNotes.innerHTML += '<strong style="margin-top:12px;">Additional details</strong><span>' + escapeHtml(data.cancellationDetails) + '</span>';
                    }
                } else {
                    detailNotes.style.display = 'none';
                    detailNotes.innerHTML = '';
                }
            }
            if (detailSub) {
                detailSub.textContent = (data.queueNumber || 'Queue number') + ' • ' + (data.status || 'Pending');
            }
            openPatientModal(detailModal);
        }

        document.querySelectorAll('.appointment-row[data-appointment]').forEach(function(row) {
            row.addEventListener('click', function(event) {
                if (event.target.closest('button, form, a, input, textarea, select')) return;
                showAppointmentDetails(row);
            });
            row.addEventListener('keydown', function(event) {
                if (event.key !== 'Enter' && event.key !== ' ') return;
                if (event.target.closest('button, form, a, input, textarea, select')) return;
                event.preventDefault();
                showAppointmentDetails(row);
            });
        });

        document.querySelectorAll('[data-open-patient-details]').forEach(function(button) {
            button.addEventListener('click', function(event) {
                event.preventDefault();
                event.stopPropagation();
                const row = button.closest('.appointment-row');
                if (row) showAppointmentDetails(row);
            });
        });

        document.querySelectorAll('[data-patient-cancel-form]').forEach(function(form) {
            form.addEventListener('submit', function(event) {
                event.preventDefault();
                event.stopPropagation();
                pendingCancelForm = form;
                const button = form.querySelector('[data-cancel-message]');
                if (cancelText && button) {
                    cancelText.textContent = button.getAttribute('data-cancel-message') || 'Are you sure you want to cancel this appointment?';
                }
                if (cancelReason) cancelReason.value = '';
                if (cancelDetails) cancelDetails.value = '';
                syncCancelDetailsField();
                if (cancelReasonError) cancelReasonError.classList.remove('is-open');
                openPatientModal(cancelModal);
                if (cancelReason) {
                    window.setTimeout(function() { cancelReason.focus(); }, 80);
                }
            });
        });

        if (cancelYes) {
            cancelYes.addEventListener('click', async function() {
                if (!pendingCancelForm) return;
                const reason = cancelReason ? cancelReason.value.trim() : '';
                if (!reason) {
                    if (cancelReasonError) cancelReasonError.classList.add('is-open');
                    if (cancelReason) cancelReason.focus();
                    return;
                }
                let input = pendingCancelForm.querySelector('[name="cancellation_reason"]');
                if (!input) {
                    input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = 'cancellation_reason';
                    pendingCancelForm.appendChild(input);
                }
                input.value = reason;
                let detailsInput = pendingCancelForm.querySelector('[name="cancellation_details"]');
                if (!detailsInput) {
                    detailsInput = document.createElement('input');
                    detailsInput.type = 'hidden';
                    detailsInput.name = 'cancellation_details';
                    pendingCancelForm.appendChild(detailsInput);
                }
                detailsInput.value = cancelDetails ? cancelDetails.value.trim() : '';
                const form = pendingCancelForm;
                pendingCancelForm = null;
                const oldText = cancelYes.textContent;
                cancelYes.disabled = true;
                cancelYes.textContent = 'Cancelling...';
                try {
                    const response = await fetch(form.action || 'patients', {
                        method: 'POST',
                        body: new FormData(form),
                        headers: {
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest'
                        }
                    });
                    const result = await response.json();
                    if (result && result.ok) {
                        showCancelSuccessModal();
                    } else {
                        if (cancelReasonError) {
                            cancelReasonError.textContent = (result && result.message) || 'This appointment cannot be cancelled.';
                            cancelReasonError.classList.add('is-open');
                        }
                        pendingCancelForm = form;
                    }
                } catch (error) {
                    form.submit();
                } finally {
                    cancelYes.disabled = false;
                    cancelYes.textContent = oldText;
                }
            });
        }

        if (cancelSuccessOk) {
            cancelSuccessOk.addEventListener('click', function() {
                window.location.href = 'patients';
            });
        }

        document.querySelectorAll('[data-patient-modal-close]').forEach(function(button) {
            button.addEventListener('click', closeAllPatientAppointmentModals);
        });
        document.querySelectorAll('.patient-appointment-modal').forEach(function(modal) {
            modal.addEventListener('click', function(event) {
                if (event.target === modal) closeAllPatientAppointmentModals();
            });
        });
        document.addEventListener('keydown', function(event) {
            if (event.key === 'Escape') closeAllPatientAppointmentModals();
        });
    })();

    (function() {
        function showProfileFeedback(id) {
            const overlay = document.getElementById(id);
            if (overlay) {
                overlay.classList.add('active');
                document.body.style.overflow = 'hidden';
            }
        }

        function hideProfileFeedback(id) {
            const overlay = document.getElementById(id);
            if (overlay) {
                overlay.classList.remove('active');
                const modal = document.getElementById('patientProfileModal');
                const modalOpen = modal && modal.classList.contains('active');
                if (!modalOpen) {
                    document.body.style.overflow = '';
                }
            }
        }

        const modal = document.getElementById('patientProfileModal');
        const form = document.getElementById('patientProfileForm');
        const photoInput = document.getElementById('profilePhotoInput');
        const cropStage = document.getElementById('cropStage');
        const cropImage = document.getElementById('cropImage');
        const photoToolbar = document.getElementById('photoToolbar');
        const photoPreviewWrap = document.getElementById('photoPreviewWrap');
        const croppedField = document.getElementById('profile_photo_cropped');
        const removePhotoCheckbox = document.getElementById('remove_profile_photo');
        const photoCropTip = document.getElementById('photoCropTip');
        const photoFileName = document.getElementById('photoFileName');
        const photoZoomControl = document.getElementById('photoZoomControl');
        const photoZoomRange = document.getElementById('photoZoomRange');
        const photoZoomValue = document.getElementById('photoZoomValue');
        const pwdProfileInput = document.getElementById('pwdProfileInput');
        const pwdProfilePreview = document.getElementById('pwdProfilePreview');
        const pwdProfileFileName = document.getElementById('pwdProfileFileName');
        const pwdProfileError = document.getElementById('pwdProfileError');
        const modalFirstNameInput = document.getElementById('modal_first_name');
        const modalMiddleNameInput = document.getElementById('modal_middle_name');
        const modalLastNameInput = document.getElementById('modal_last_name');
        const modalSuffixInput = document.getElementById('modal_suffix');
        const modalFirstNameCounter = document.getElementById('modalFirstNameCounter');
        const modalMiddleNameCounter = document.getElementById('modalMiddleNameCounter');
        const modalLastNameCounter = document.getElementById('modalLastNameCounter');
        const modalSuffixCounter = document.getElementById('modalSuffixCounter');
        const modalProvinceInput = document.getElementById('modal_province');
        const modalCityInput = document.getElementById('modal_city');
        const modalBarangayInput = document.getElementById('modal_barangay');
        const patientCaviteLocations = <?php echo json_encode($patientCaviteLocations, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>;
        let cropper = null;
        let pendingCrop = false;
        let zoomLevel = 0;

        function populatePatientBarangays(selectedBarangay) {
            if (!modalCityInput || !modalBarangayInput) return;
            const barangays = Array.isArray(patientCaviteLocations[modalCityInput.value])
                ? patientCaviteLocations[modalCityInput.value]
                : [];
            modalBarangayInput.innerHTML = '<option value="">Select barangay</option>';
            barangays.forEach(function (barangay) {
                const option = document.createElement('option');
                option.value = barangay;
                option.textContent = barangay;
                option.selected = barangay === selectedBarangay;
                modalBarangayInput.appendChild(option);
            });
            modalBarangayInput.disabled = barangays.length === 0;
        }

        if (modalProvinceInput) {
            modalProvinceInput.addEventListener('change', function () {
                if (modalProvinceInput.value !== 'Cavite' && modalCityInput) {
                    modalCityInput.value = '';
                }
                populatePatientBarangays('');
            });
        }
        if (modalCityInput) {
            modalCityInput.addEventListener('change', function () {
                populatePatientBarangays('');
            });
        }
        populatePatientBarangays(<?php echo json_encode($selectedProfileBarangay, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>);

        function countLetters(value) {
            const matches = String(value || '').match(/\p{L}/gu);
            return matches ? matches.length : 0;
        }

        function sanitizeNameField(value, options) {
            const allowSeparators = !!(options && options.allowSeparators);
            const forceUppercase = !!(options && options.forceUppercase);
            const maxLetters = Number((options && options.maxLetters) || 0);
            let nextValue = String(value || '').replace(/\s+/g, ' ');
            const pattern = allowSeparators ? /[^\p{L}\s'-]/gu : /[^\p{L}]/gu;
            nextValue = nextValue.replace(pattern, '');
            nextValue = nextValue.trim();
            if (forceUppercase) {
                nextValue = nextValue.toUpperCase();
            }

            if (maxLetters > 0) {
                let letters = 0;
                let result = '';
                for (const char of nextValue) {
                    if (/\p{L}/u.test(char)) {
                        if (letters >= maxLetters) {
                            continue;
                        }
                        letters++;
                    }
                    result += char;
                }
                nextValue = result;
            }

            return nextValue;
        }

        function syncProfileNameCounters() {
            if (modalFirstNameInput && modalFirstNameCounter) {
                modalFirstNameCounter.textContent = countLetters(modalFirstNameInput.value) + '/<?php echo PATIENT_PROFILE_NAME_PART_MAX; ?>';
            }
            if (modalMiddleNameInput && modalMiddleNameCounter) {
                modalMiddleNameCounter.textContent = countLetters(modalMiddleNameInput.value) + '/<?php echo PATIENT_PROFILE_MIDDLE_NAME_MAX; ?>';
            }
            if (modalLastNameInput && modalLastNameCounter) {
                modalLastNameCounter.textContent = countLetters(modalLastNameInput.value) + '/<?php echo PATIENT_PROFILE_NAME_PART_MAX; ?>';
            }
            if (modalSuffixInput && modalSuffixCounter) {
                modalSuffixCounter.textContent = countLetters(modalSuffixInput.value) + '/<?php echo PATIENT_PROFILE_SUFFIX_MAX; ?>';
            }
        }

        [
            [modalFirstNameInput, { allowSeparators: true, forceUppercase: false, maxLetters: <?php echo PATIENT_PROFILE_NAME_PART_MAX; ?> }],
            [modalMiddleNameInput, { allowSeparators: false, forceUppercase: true, maxLetters: <?php echo PATIENT_PROFILE_MIDDLE_NAME_MAX; ?> }],
            [modalLastNameInput, { allowSeparators: true, forceUppercase: false, maxLetters: <?php echo PATIENT_PROFILE_NAME_PART_MAX; ?> }],
            [modalSuffixInput, { allowSeparators: false, forceUppercase: true, maxLetters: <?php echo PATIENT_PROFILE_SUFFIX_MAX; ?> }]
        ].forEach(function(pair) {
            const input = pair[0];
            const options = pair[1];
            if (!input) return;
            input.addEventListener('input', function() {
                const nextValue = sanitizeNameField(input.value, options);
                if (nextValue !== input.value) {
                    const pos = input.selectionStart;
                    input.value = nextValue;
                    if (typeof pos === 'number') {
                        input.setSelectionRange(Math.min(pos, nextValue.length), Math.min(pos, nextValue.length));
                    }
                }
                syncProfileNameCounters();
            });
        });

        syncProfileNameCounters();

        function openProfileModal() {
            modal.classList.add('active');
            document.body.classList.add('profile-modal-open');
            document.body.style.overflow = 'hidden';
        }

        function closeProfileModal() {
            modal.classList.remove('active');
            document.body.classList.remove('profile-modal-open');
            document.body.style.overflow = '';
        }

        ['openProfileFromCard', 'openProfileFromBtn', 'openProfileFromAction'].forEach(function(id) {
            const el = document.getElementById(id);
            if (el) {
                el.addEventListener('click', function(e) {
                    if (el.tagName === 'A') {
                        e.preventDefault();
                    }
                    openProfileModal();
                });
            }
        });

        function cancelProfileEditor() {
            destroyCropper();
            pendingCrop = false;
            croppedField.value = '';
            photoInput.value = '';
            if (pwdProfileInput) pwdProfileInput.value = '';
            clearPwdProfileError();
            restorePwdProfilePreview();
            closeProfileModal();
        }

        document.getElementById('closeProfileModal').addEventListener('click', cancelProfileEditor);
        document.getElementById('cancelProfileModal').addEventListener('click', cancelProfileEditor);
        modal.addEventListener('click', function(e) {
            if (e.target === modal) {
                cancelProfileEditor();
            }
        });

        function cleanupCropStage() {
            cropStage.querySelectorAll('.cropper-container').forEach(function(container) {
                container.remove();
            });
            cropImage.className = '';
            cropImage.removeAttribute('style');
        }

        function destroyCropper() {
            if (cropper) {
                cropper.destroy();
                cropper = null;
            }
            cleanupCropStage();
            cropImage.onload = null;
            cropImage.src = '';
            cropStage.classList.remove('active');
            photoToolbar.style.display = 'none';
            photoPreviewWrap.style.display = 'flex';
            hideCropTools();
        }

        function setZoomUi(value) {
            zoomLevel = Math.max(-30, Math.min(70, Number(value) || 0));
            if (photoZoomRange) {
                photoZoomRange.value = String(zoomLevel);
            }
            if (photoZoomValue) {
                photoZoomValue.textContent = (zoomLevel > 0 ? '+' : '') + zoomLevel + '%';
            }
        }

        function changeZoom(nextValue) {
            if (!cropper) {
                return;
            }
            const nextZoom = Math.max(-30, Math.min(70, Number(nextValue) || 0));
            const zoomChange = nextZoom - zoomLevel;
            if (zoomChange !== 0) {
                cropper.zoom(zoomChange / 100);
            }
            setZoomUi(nextZoom);
        }

        function showCropTools(file) {
            if (photoFileName) {
                photoFileName.textContent = file ? 'Selected: ' + file.name : '';
                photoFileName.classList.toggle('active', !!file);
            }
            if (photoCropTip) {
                photoCropTip.classList.add('active');
            }
            if (photoZoomControl) {
                photoZoomControl.classList.add('active');
            }
            setZoomUi(0);
        }

        function hideCropTools() {
            if (photoFileName) {
                photoFileName.textContent = '';
                photoFileName.classList.remove('active');
            }
            if (photoCropTip) {
                photoCropTip.classList.remove('active');
            }
            if (photoZoomControl) {
                photoZoomControl.classList.remove('active');
            }
            setZoomUi(0);
        }

        function startCropper(file) {
            if (!file || !file.type.match(/^image\/(jpeg|png|webp)$/)) {
                alert('Please choose a JPG, PNG, or WebP image.');
                return;
            }
            if (file.size > 5 * 1024 * 1024) {
                alert('Image must be 5 MB or smaller.');
                return;
            }

            const reader = new FileReader();
            reader.onload = function(event) {
                destroyCropper();
                pendingCrop = true;
                if (removePhotoCheckbox) {
                    removePhotoCheckbox.checked = false;
                }
                photoPreviewWrap.style.display = 'none';
                cropStage.classList.add('active');
                photoToolbar.style.display = 'flex';
                showCropTools(file);
                cropImage.onload = function() {
                    cleanupCropStage();
                    cropper = new Cropper(cropImage, {
                        aspectRatio: 1,
                        viewMode: 2,
                        dragMode: 'move',
                        autoCropArea: 0.9,
                        responsive: true,
                        background: false,
                        movable: true,
                        zoomable: true,
                        zoomOnWheel: true,
                        wheelZoomRatio: 0.04,
                        minContainerWidth: 250,
                        minContainerHeight: 250,
                        ready: function() {
                            setZoomUi(0);
                        }
                    });
                    cropImage.onload = null;
                };
                cropImage.src = event.target.result;
            };
            reader.readAsDataURL(file);
        }

        function clearPwdProfileError() {
            if (pwdProfileError) {
                pwdProfileError.textContent = '';
                pwdProfileError.classList.remove('is-visible');
            }
        }

        function restorePwdProfilePreview() {
            if (pwdProfilePreview) {
                pwdProfilePreview.src = pwdProfilePreview.dataset.originalSrc || '';
            }
            if (pwdProfileFileName) {
                pwdProfileFileName.textContent = 'JPG, JPEG, or PNG up to 5 MB';
            }
        }

        function showPwdProfileError(message) {
            restorePwdProfilePreview();
            if (pwdProfileInput) pwdProfileInput.value = '';
            if (pwdProfileError) {
                pwdProfileError.textContent = message;
                pwdProfileError.classList.add('is-visible');
            }
        }

        function previewPwdProfileFile(file) {
            if (!file) {
                restorePwdProfilePreview();
                return;
            }
            const validType = ['image/jpeg', 'image/png'].includes(file.type)
                || /\.(jpe?g|png)$/i.test(file.name);
            if (!validType) {
                showPwdProfileError('PWD ID must be a JPG, JPEG, or PNG image.');
                return;
            }
            if (file.size > 5 * 1024 * 1024) {
                showPwdProfileError('PWD ID must be 5 MB or smaller.');
                return;
            }

            clearPwdProfileError();
            if (pwdProfileFileName) pwdProfileFileName.textContent = 'Selected: ' + file.name;
            const reader = new FileReader();
            reader.onload = function (event) {
                if (pwdProfilePreview) pwdProfilePreview.src = event.target.result;
            };
            reader.readAsDataURL(file);
        }

        photoInput.addEventListener('change', function() {
            if (photoInput.files && photoInput.files[0]) {
                startCropper(photoInput.files[0]);
            }
        });

        if (pwdProfileInput) {
            pwdProfileInput.addEventListener('change', function () {
                previewPwdProfileFile(pwdProfileInput.files && pwdProfileInput.files[0]);
            });
        }

        document.getElementById('zoomInBtn').addEventListener('click', function() {
            changeZoom(zoomLevel + 10);
        });
        document.getElementById('zoomOutBtn').addEventListener('click', function() {
            changeZoom(zoomLevel - 10);
        });
        document.getElementById('resetCropBtn').addEventListener('click', function() {
            if (cropper) {
                cropper.reset();
                setZoomUi(0);
            }
        });
        if (photoZoomRange) {
            photoZoomRange.addEventListener('input', function() {
                changeZoom(photoZoomRange.value);
            });
        }
        if (removePhotoCheckbox) {
            removePhotoCheckbox.addEventListener('change', function() {
                if (removePhotoCheckbox.checked) {
                    destroyCropper();
                    pendingCrop = false;
                    croppedField.value = '';
                    photoInput.value = '';
                }
            });
        }

        form.addEventListener('submit', function() {
            if (cropper) {
                const canvas = cropper.getCroppedCanvas({
                    width: 400,
                    height: 400,
                    imageSmoothingEnabled: true,
                    imageSmoothingQuality: 'high'
                });
                if (canvas) {
                    croppedField.value = canvas.toDataURL('image/jpeg', 0.9);
                }
            } else if (!pendingCrop) {
                croppedField.value = '';
            }
        });

        document.getElementById('profileSuccessOk').addEventListener('click', function() {
            hideProfileFeedback('profileSuccessPopup');
        });
        document.getElementById('profileErrorOk').addEventListener('click', function() {
            hideProfileFeedback('profileErrorPopup');
            openProfileModal();
        });
        document.getElementById('profileSuccessPopup').addEventListener('click', function(e) {
            if (e.target === this) hideProfileFeedback('profileSuccessPopup');
        });
        document.getElementById('profileErrorPopup').addEventListener('click', function(e) {
            if (e.target === this) hideProfileFeedback('profileErrorPopup');
        });

        <?php if ($showProfileSuccessPopup): ?>
        showProfileFeedback('profileSuccessPopup');
        <?php endif; ?>
        <?php if ($showProfileErrorPopup): ?>
        showProfileFeedback('profileErrorPopup');
        <?php elseif ($openProfileModal): ?>
        openProfileModal();
        <?php endif; ?>
        <?php if ($showProfileVerificationPopup): ?>
        document.body.style.overflow = 'hidden';
        const verificationCodeInput = document.querySelector('.profile-verification-code');
        if (verificationCodeInput) {
            verificationCodeInput.focus();
        }
        <?php endif; ?>
    })();
    </script>
    <script>
    (function () {
        document.querySelectorAll('[data-profile-password-toggle]').forEach(function (button) {
            button.addEventListener('click', function () {
                var input = document.getElementById(button.getAttribute('data-profile-password-toggle'));
                if (!input) return;
                var showing = input.type === 'text';
                input.type = showing ? 'password' : 'text';
                button.setAttribute('aria-pressed', showing ? 'false' : 'true');
                button.setAttribute('aria-label', showing ? 'Show password' : 'Hide password');
                button.innerHTML = showing
                    ? '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>'
                    : '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 3l18 18"/><path d="M10.6 6.2A10.8 10.8 0 0 1 12 6c6.5 0 10 6 10 6a18.5 18.5 0 0 1-3.1 3.7M6.2 6.8C3.5 8.5 2 12 2 12s3.5 6 10 6c1.2 0 2.3-.2 3.3-.6"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>';
            });
        });
    })();
    </script>
    <?php if (false && $isNewPatientWelcome && !$showNotificationsPage): ?>
    <script>
    (function () {
        var overlay = document.getElementById('patientTourOverlay');
        if (!overlay) return;
        var dialog = document.getElementById('patientTourDialog');
        if (!dialog) return;

        var stepLabel = document.getElementById('patientTourStepLabel');
        var stepNumber = document.getElementById('patientTourNumber');
        var title = document.getElementById('patientTourTitle');
        var description = document.getElementById('patientTourDescription');
        var progress = document.querySelectorAll('#patientTourProgress span');
        var backButton = document.getElementById('patientTourBack');
        var nextButton = document.getElementById('patientTourNext');
        var skipButton = document.getElementById('patientTourSkip');
        var closeButton = document.getElementById('patientTourClose');
        var currentStep = 0;
        var activeTarget = null;

        var steps = [
            {
                title: 'Calendar',
                description: 'View the clinic calendar to check available doctors, services, dates, and appointment slots.',
                target: 'a[href="patient_calendar"]'
            },
            {
                title: 'Upcoming Appointments',
                description: 'See your next clinic visit, appointment status, queue number, and any pending reschedule request here.',
                target: '#upcomingAppointmentsPanel'
            },
            {
                title: 'Book Appointment',
                description: 'Use Book Appointments to choose a service or doctor, then select an available date and time.',
                target: 'a[href^="book_appointment"]'
            },
            {
                title: 'My Profile',
                description: 'Open My Profile to update your contact details and keep your clinic information complete.',
                target: '#profile'
            },
            {
                title: 'History',
                description: 'Open History to review completed appointments and your queue records.',
                target: '.patient-history-toggle'
            },
            {
                title: 'Appointment History',
                description: 'Appointment History shows your past and current appointment records, including their statuses.',
                target: 'a[href="patients_appointment_history"]'
            },
            {
                title: 'Queue History',
                description: 'Queue History shows your previous queue activity and visit records.',
                target: 'a[href="patients_queue_history"]'
            }
        ];

        function clearTarget() {
            if (activeTarget) {
                activeTarget.classList.remove('patient-tour-target');
                activeTarget = null;
            }
        }

        function prepareHistoryMenu(step) {
            if (step.target.indexOf('patients_') === -1) return;
            var group = document.querySelector('.patient-history-group');
            var toggle = group ? group.querySelector('.patient-history-toggle') : null;
            if (group && toggle && !group.classList.contains('is-open')) {
                toggle.click();
            }
        }

        function showStep(index) {
            currentStep = Math.max(0, Math.min(index, steps.length - 1));
            var step = steps[currentStep];
            clearTarget();
            prepareHistoryMenu(step);

            if (stepLabel) stepLabel.textContent = 'Step ' + (currentStep + 1) + ' of ' + steps.length;
            if (stepNumber) stepNumber.textContent = String(currentStep + 1);
            if (title) title.textContent = step.title;
            if (description) description.textContent = step.description;
            progress.forEach(function (item, itemIndex) {
                item.classList.toggle('is-active', itemIndex === currentStep);
            });
            if (backButton) backButton.hidden = currentStep === 0;
            if (nextButton) nextButton.textContent = currentStep === steps.length - 1 ? 'Done' : 'Next';

            window.setTimeout(function () {
                var target = document.querySelector(step.target);
                if (!target) return;
                activeTarget = target;
                activeTarget.classList.add('patient-tour-target');
                if (currentStep > 0 || target.closest('.patient-history-group')) {
                    target.scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'nearest' });
                }
            }, 80);
        }

        function closeTour() {
            clearTarget();
            overlay.classList.remove('is-open');
            overlay.setAttribute('aria-hidden', 'true');
            dialog.classList.remove('is-open');
            dialog.setAttribute('aria-hidden', 'true');
            document.body.classList.remove('patient-tour-open');
        }

        function openTour() {
            overlay.classList.add('is-open');
            overlay.setAttribute('aria-hidden', 'false');
            dialog.classList.add('is-open');
            dialog.setAttribute('aria-hidden', 'false');
            document.body.classList.add('patient-tour-open');
            showStep(0);
        }

        if (backButton) {
            backButton.addEventListener('click', function () {
                showStep(currentStep - 1);
            });
        }
        if (nextButton) {
            nextButton.addEventListener('click', function () {
                if (currentStep === steps.length - 1) {
                    closeTour();
                    return;
                }
                showStep(currentStep + 1);
            });
        }
        if (skipButton) skipButton.addEventListener('click', closeTour);
        if (closeButton) closeButton.addEventListener('click', closeTour);
        overlay.addEventListener('click', function (event) {
            if (event.target === overlay) closeTour();
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && overlay.classList.contains('is-open')) closeTour();
        });

        window.setTimeout(openTour, 250);
    })();
    </script>
    <?php endif; ?>
    <?php if ($isNewPatientWelcome && !$showNotificationsPage): ?>
    <script>
    (function () {
        var overlay = document.getElementById('patientTourOverlay');
        if (!overlay) return;

        var steps = [
            { title: 'Calendar', body: 'View the clinic calendar to check available doctors, services, dates, and appointment slots.', target: 'a[href="patient_calendar"]', mobileTarget: '#mainNav a[href="patient_calendar"]' },
            { title: 'Upcoming Appointments', body: 'See your next clinic visit, appointment status, queue number, and any pending reschedule request here.', target: '#upcomingAppointmentsPanel' },
            { title: 'Book Appointment', body: 'Use Book Appointments to choose a service or doctor, then select an available date and time.', target: 'a[href^="book_appointment"]', mobileTarget: '#mainNav a[href^="book_appointment"]' },
            { title: 'My Profile', body: 'Open My Profile to update your contact details and keep your clinic information complete.', target: '#profile' },
            { title: 'History', body: 'Open History to review completed appointments and your queue records.', target: '.patient-history-toggle', mobileTarget: '#mainNav .patient-history-toggle' },
            { title: 'Appointment History', body: 'Appointment History shows your past and current appointment records, including their statuses.', target: 'a[href="patients_appointment_history"]', mobileTarget: '#mainNav a[href="patients_appointment_history"]' },
            { title: 'Queue History', body: 'Queue History shows your previous queue activity and visit records.', target: 'a[href="patients_queue_history"]', mobileTarget: '#mainNav a[href="patients_queue_history"]' }
        ];

        var currentStep = 0;
        var activeTarget = null;
        var focusRing = null;
        var tooltip = null;
        var positionFrame = 0;
        var retryTimer = 0;
        var started = false;
        var tourSeenRecorded = false;
        var patientTourStorageKey = 'globalife_patient_tour_seen_<?php echo (int) ($currentUser['id'] ?? 0); ?>';

        function getStepTarget(step) {
            return window.matchMedia('(max-width: 900px)').matches && step.mobileTarget
                ? step.mobileTarget
                : step.target;
        }

        function escapeHtml(value) {
            return String(value).replace(/[&<>"']/g, function (character) {
                return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[character];
            });
        }

        function isVisible(element) {
            if (!element) return false;
            var style = window.getComputedStyle(element);
            var rect = element.getBoundingClientRect();
            return style.display !== 'none'
                && style.visibility !== 'hidden'
                && Number(style.opacity) !== 0
                && rect.width > 0
                && rect.height > 0;
        }

        function findVisibleTarget(selector) {
            var matches = document.querySelectorAll(selector);
            for (var index = 0; index < matches.length; index += 1) {
                if (isVisible(matches[index])) return matches[index];
            }
            return matches[0] || null;
        }

        function prepareHistory(step) {
            var group = document.querySelector('.patient-history-group');
            if (!group) return;
            if (getStepTarget(step).indexOf('patients_') === -1) {
                group.classList.remove('patient-tour-history-open');
                document.body.classList.remove('patient-tour-history-visible');
                return;
            }
            var toggle = group ? group.querySelector('.patient-history-toggle') : null;
            if (group && toggle && !group.classList.contains('is-open')) toggle.click();
            group.classList.add('patient-tour-history-open');
            document.body.classList.add('patient-tour-history-visible');
        }

        function clearHighlight() {
            if (activeTarget) {
                activeTarget.classList.remove('patient-tour-highlight');
                activeTarget = null;
            }
        }

        function setFocusRing(target) {
            if (!focusRing || !target) return;
            var rect = target.getBoundingClientRect();
            var padding = 8;
            focusRing.style.top = Math.max(4, rect.top - padding) + 'px';
            focusRing.style.left = Math.max(4, rect.left - padding) + 'px';
            focusRing.style.width = Math.max(0, rect.width + padding * 2) + 'px';
            focusRing.style.height = Math.max(0, rect.height + padding * 2) + 'px';
        }

        function clamp(value, minimum, maximum) {
            return Math.min(Math.max(value, minimum), maximum);
        }

        function candidatePlacements(rect, width, height) {
            var gap = 16;
            var padding = 10;
            var vw = window.innerWidth;
            var vh = window.innerHeight;
            return [
                { name: 'bottom', left: clamp(rect.left + (rect.width - width) / 2, padding, vw - width - padding), top: rect.bottom + gap },
                { name: 'top', left: clamp(rect.left + (rect.width - width) / 2, padding, vw - width - padding), top: rect.top - height - gap },
                { name: 'right', left: rect.right + gap, top: clamp(rect.top + (rect.height - height) / 2, padding, vh - height - padding) },
                { name: 'left', left: rect.left - width - gap, top: clamp(rect.top + (rect.height - height) / 2, padding, vh - height - padding) }
            ];
        }

        function placementScore(candidate, width, height) {
            var padding = 10;
            var vw = window.innerWidth;
            var vh = window.innerHeight;
            var visibleWidth = Math.max(0, Math.min(candidate.left + width, vw - padding) - Math.max(candidate.left, padding));
            var visibleHeight = Math.max(0, Math.min(candidate.top + height, vh - padding) - Math.max(candidate.top, padding));
            var overflow = Math.max(0, padding - candidate.left)
                + Math.max(0, candidate.top - (vh - height - padding))
                + Math.max(0, padding - candidate.top)
                + Math.max(0, candidate.left - (vw - width - padding));
            return visibleWidth * visibleHeight - overflow * 1000;
        }

        function positionTooltip() {
            positionFrame = 0;
            if (!tooltip || !activeTarget) return;
            setFocusRing(activeTarget);

            if (window.matchMedia('(max-width: 900px)').matches) {
                tooltip.style.left = '10px';
                tooltip.style.right = '10px';
                tooltip.style.top = '10px';
                tooltip.style.bottom = 'auto';
                tooltip.dataset.placement = 'bottom-sheet';
                return;
            }

            var rect = activeTarget.getBoundingClientRect();
            var candidates = candidatePlacements(rect, tooltip.offsetWidth, tooltip.offsetHeight);
            var best = candidates[0];
            var bestScore = placementScore(best, tooltip.offsetWidth, tooltip.offsetHeight);
            candidates.slice(1).forEach(function (candidate) {
                var score = placementScore(candidate, tooltip.offsetWidth, tooltip.offsetHeight);
                if (score > bestScore) {
                    best = candidate;
                    bestScore = score;
                }
            });
            tooltip.style.left = best.left + 'px';
            tooltip.style.top = best.top + 'px';
            tooltip.style.right = 'auto';
            tooltip.style.bottom = 'auto';
            tooltip.dataset.placement = best.name;
        }

        function schedulePosition() {
            if (positionFrame) window.cancelAnimationFrame(positionFrame);
            positionFrame = window.requestAnimationFrame(positionTooltip);
        }

        function scrollTargetIntoView(target) {
            if (!target || target.closest('.patient-app-topbar') || target.closest('#mainNav')) return;
            var rect = target.getBoundingClientRect();
            if (rect.top < 90 || rect.bottom > window.innerHeight - 90) {
                target.scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'nearest' });
            }
        }

        function renderStep() {
            var step = steps[currentStep];
            prepareHistory(step);
            clearHighlight();

            var target = findVisibleTarget(getStepTarget(step));
            if (!isVisible(target)) {
                if (retryTimer) window.clearTimeout(retryTimer);
                retryTimer = window.setTimeout(renderStep, 120);
                return;
            }

            activeTarget = target;
            activeTarget.classList.add('patient-tour-highlight');
            scrollTargetIntoView(activeTarget);

            // Record the tour only after a real target is visible. This avoids
            // permanently hiding the tutorial when the page is still rendering.
            if (!tourSeenRecorded) {
                try {
                    window.localStorage.setItem(patientTourStorageKey, '1');
                } catch (error) {
                    // The server-side per-patient session flag remains available.
                }
                tourSeenRecorded = true;
            }

            var isLast = currentStep === steps.length - 1;
            var percent = Math.round(((currentStep + 1) / steps.length) * 100);
            tooltip.innerHTML =
                '<div class="patient-tour-head">'
                    + '<span class="patient-tour-badge">Step ' + (currentStep + 1) + ' of ' + steps.length + '</span>'
                    + '<button type="button" class="patient-tour-close" data-tour-close aria-label="Close tutorial">&times;</button>'
                + '</div>'
                + '<div class="patient-tour-progress" aria-hidden="true"><span style="width:' + percent + '%"></span></div>'
                + '<h3>' + escapeHtml(step.title) + '</h3>'
                + '<p>' + escapeHtml(step.body) + '</p>'
                + '<div class="patient-tour-actions">'
                    + '<div class="left-actions"><button type="button" class="patient-tour-btn skip" data-tour-skip>Skip</button></div>'
                    + '<div class="right-actions">'
                        + '<button type="button" class="patient-tour-btn back" data-tour-back' + (currentStep === 0 ? ' disabled' : '') + '>Back</button>'
                        + '<button type="button" class="patient-tour-btn next" data-tour-next>' + (isLast ? 'Done' : 'Next') + '</button>'
                    + '</div>'
                + '</div>';

            tooltip.querySelector('[data-tour-close]').addEventListener('click', destroyTour);
            tooltip.querySelector('[data-tour-skip]').addEventListener('click', destroyTour);
            tooltip.querySelector('[data-tour-back]').addEventListener('click', function () {
                if (currentStep > 0) {
                    currentStep -= 1;
                    renderStep();
                }
            });
            tooltip.querySelector('[data-tour-next]').addEventListener('click', function () {
                if (isLast) {
                    destroyTour();
                    return;
                }
                currentStep += 1;
                renderStep();
            });
            schedulePosition();
            window.setTimeout(schedulePosition, 180);
        }

        function destroyTour() {
            if (retryTimer) window.clearTimeout(retryTimer);
            if (positionFrame) window.cancelAnimationFrame(positionFrame);
            clearHighlight();
            var historyGroup = document.querySelector('.patient-history-group');
            if (historyGroup) historyGroup.classList.remove('patient-tour-history-open');
            document.body.classList.remove('patient-tour-history-visible');
            if (tooltip) {
                tooltip.remove();
                tooltip = null;
            }
            if (focusRing) {
                focusRing.remove();
                focusRing = null;
            }
            overlay.classList.remove('is-open');
            overlay.setAttribute('aria-hidden', 'true');
            document.body.classList.remove('patient-tour-open');
            document.body.classList.remove('patient-tour-nav-visible');
            window.removeEventListener('resize', schedulePosition);
            window.removeEventListener('scroll', schedulePosition, true);
            document.removeEventListener('keydown', onKeydown);
        }

        function onKeydown(event) {
            if (overlay.classList.contains('is-open') && event.key === 'Escape') destroyTour();
        }

        function startTour() {
            if (started) return;
            try {
                if (window.localStorage.getItem(patientTourStorageKey) === '1') return;
            } catch (error) {
                // Continue with the server-side per-patient session flag.
            }
            started = true;
            overlay.classList.add('is-open');
            overlay.setAttribute('aria-hidden', 'false');
            document.body.classList.add('patient-tour-open');
            document.body.classList.add('patient-tour-nav-visible');

            focusRing = document.createElement('div');
            focusRing.className = 'patient-tour-focus';
            focusRing.setAttribute('aria-hidden', 'true');

            tooltip = document.createElement('section');
            tooltip.className = 'patient-tour-tooltip';
            tooltip.setAttribute('role', 'dialog');
            tooltip.setAttribute('aria-label', 'Patient dashboard guided walkthrough');

            document.body.appendChild(focusRing);
            document.body.appendChild(tooltip);
            window.addEventListener('resize', schedulePosition);
            window.addEventListener('scroll', schedulePosition, true);
            document.addEventListener('keydown', onKeydown);
            renderStep();
        }

        overlay.addEventListener('click', function (event) {
            if (event.target === overlay) destroyTour();
        });
        window.setTimeout(startTour, 700);
    })();
    </script>
    <?php endif; ?>

    <script>
    (function () {
        var tabs = document.querySelectorAll('[data-history-tab]');
        var panels = document.querySelectorAll('[data-history-panel]');
        var viewAll = document.querySelector('[data-history-view-all]');
        if (!tabs.length || !panels.length) return;

        var historyLinks = {
            appointments: 'patients_appointment_history',
            queue: 'patients_queue_history'
        };

        tabs.forEach(function (tab) {
            tab.addEventListener('click', function () {
                var selected = tab.getAttribute('data-history-tab');
                tabs.forEach(function (item) {
                    var isActive = item === tab;
                    item.classList.toggle('is-active', isActive);
                    item.setAttribute('aria-selected', isActive ? 'true' : 'false');
                });
                panels.forEach(function (panel) {
                    panel.hidden = panel.getAttribute('data-history-panel') !== selected;
                });
                if (viewAll) viewAll.href = historyLinks[selected] || historyLinks.appointments;
            });
        });
    })();
    </script>

    <script>
    (function () {
        var panel = document.getElementById('myQueuePanel');
        if (!panel || !window.fetch) return;

        var queueNumber = panel.querySelector('[data-queue-number]');
        var nowServing = panel.querySelector('[data-queue-now-serving]');
        var position = panel.querySelector('[data-queue-position]');
        var message = panel.querySelector('[data-queue-message]');
        var endpoint = panel.getAttribute('data-queue-endpoint') || 'patients?queue_status=1';
        var inFlight = false;

        function updateValue(element, value) {
            if (!element) return;
            var text = String(value || '--');
            element.textContent = text;
            element.classList.toggle('is-empty', text === 'No active queue');
            element.classList.toggle('is-message', text.indexOf('!') !== -1);
        }

        function refreshQueue() {
            if (inFlight || document.visibilityState === 'hidden') return;
            inFlight = true;
            var url = new URL(endpoint, window.location.href);
            url.searchParams.set('queue_status', '1');
            url.searchParams.set('_', String(Date.now()));
            fetch(url.href, {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'Accept': 'application/json' }
            }).then(function (response) {
                if (!response.ok) throw new Error('Queue status request failed');
                return response.json();
            }).then(function (data) {
                updateValue(queueNumber, data.queue_number);
                updateValue(nowServing, data.now_serving);
                updateValue(position, data.position_label);
                if (message) message.textContent = String(data.message || 'No active queue');
                panel.classList.toggle('has-active-queue', data.active === true);
            }).catch(function () {
                // Keep the last known queue state visible if a background refresh fails.
            }).finally(function () {
                inFlight = false;
            });
        }

        refreshQueue();
        window.setInterval(refreshQueue, 10000);
    })();
    </script>

    <script>
    (function () {
        var upcomingPanel = document.getElementById('upcomingAppointmentsPanel');
        if (!upcomingPanel) return;
        upcomingPanel.querySelectorAll('a.dashboard-link, a.dashboard-view-details').forEach(function (link) {
            var url = new URL(link.getAttribute('href') || 'patients_my_appointments', window.location.href);
            url.pathname = url.pathname.replace(/patients_view_appointments$/, 'patients_my_appointments');
            link.href = url.pathname + url.search;
        });
    })();
    </script>

<?php $appointmentPage = 'patients'; include __DIR__ . '/includes/appointment_reschedule_ui.php'; ?>
<?php include 'includes/footer.php'; ?>
