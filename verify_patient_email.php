<?php
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

require_once 'includes/session.php';
require_once 'config/database.php';
require_once 'includes/mailer.php';
require_once 'includes/sms.php';
require_once 'includes/user_registration.php';
require_once 'includes/notification_settings.php';
require_once 'includes/admin_notifications.php';
require_once 'includes/pwd_id.php';
require_once 'includes/pregnancy.php';

pwd_id_cleanup_old_pending_files();

if (empty($_SESSION['pending_patient_registration']['data'])) {
    header('Location: register_patient');
    exit();
}

$pending = &$_SESSION['pending_patient_registration'];
$patient = $pending['data'];
$verificationChannel = ($patient['verification_channel'] ?? 'email') === 'sms' ? 'sms' : 'email';
$verificationDestination = $verificationChannel === 'sms'
    ? clinic_sms_mask_phone((string) ($patient['phone'] ?? ''))
    : registration_mask_email((string) ($patient['email'] ?? ''));
$verificationLabel = $verificationChannel === 'sms' ? 'mobile number' : 'email';
$isVerificationModal = (($_GET['modal'] ?? '') === '1') || (($_POST['verification_modal'] ?? '') === '1');
$error = '';
$success = isset($_GET['sent']) && $_GET['sent'] === '1'
    ? 'We sent a 6-digit verification code to your ' . $verificationLabel . '.'
    : '';

function registration_mask_email(string $email): string {
    [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');
    if ($domain === '') {
        return $email;
    }
    $visible = substr($name, 0, min(2, strlen($name)));
    return $visible . str_repeat('*', max(1, strlen($name) - strlen($visible))) . '@' . $domain;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'cancel') {
        pwd_id_cleanup_pending_file($pending['data']['pwd_id_pending_path'] ?? null);
        unset($_SESSION['pending_patient_registration']);
        header('Location: register_patient' . ($isVerificationModal ? '?modal=1' : ''));
        exit();
    }

    if ($action === 'resend') {
        $wait = 60 - (time() - (int) ($pending['sent_at'] ?? 0));
        if ($wait > 0) {
            $error = 'Please wait ' . $wait . ' seconds before requesting another code.';
        } else {
            $code = (string) random_int(100000, 999999);
            $sent = clinic_notification_enabled('account_verification')
                ? clinic_send_verification_code_with_fallback(
                    $verificationChannel,
                    (string) $patient['email'],
                    (string) $patient['phone'],
                    (string) $patient['display_name'],
                    $code,
                    'registration'
                )
                : clinic_notification_disabled_result('Account verification');

            if (!$sent['ok']) {
                $error = $sent['error'];
            } else {
                if (($sent['channel'] ?? $verificationChannel) === 'sms' && $verificationChannel !== 'sms') {
                    $pending['data']['verification_channel'] = 'sms';
                    $verificationChannel = 'sms';
                    $verificationLabel = 'mobile number';
                    $verificationDestination = clinic_sms_mask_phone((string) ($patient['phone'] ?? ''));
                }
                $pending['code_hash'] = password_hash($code, PASSWORD_DEFAULT);
                $pending['expires_at'] = time() + 10 * 60;
                $pending['sent_at'] = time();
                $pending['attempts'] = 0;
                $success = 'A new verification code was sent to your ' . $verificationLabel . '.';
            }
        }
    }

    if ($action === 'verify') {
        $code = trim($_POST['code'] ?? '');
        if (!preg_match('/^\d{6}$/', $code)) {
            $error = 'Enter the complete 6-digit verification code.';
        } elseif ((int) ($pending['expires_at'] ?? 0) < time()) {
            $error = 'This verification code has expired. Request a new code.';
        } elseif ((int) ($pending['attempts'] ?? 0) >= 5) {
            $error = 'Too many incorrect attempts. Request a new verification code.';
        } elseif (!password_verify($code, (string) ($pending['code_hash'] ?? ''))) {
            $pending['attempts'] = (int) ($pending['attempts'] ?? 0) + 1;
            $remaining = max(0, 5 - $pending['attempts']);
            $error = 'Incorrect verification code. ' . $remaining . ' attempt' . ($remaining === 1 ? '' : 's') . ' remaining.';
        } else {
            $conn = getDBConnection();

            $username = (string) $patient['username'];
            $email = clinic_email_canonical((string) ($patient['email'] ?? ''));
            $emailForInsert = $email === '' ? null : $email;
            $emailCanonicalForInsert = $emailForInsert;
            $phoneForCheck = (string) ($patient['phone'] ?? '');
            $pwdType = trim((string) ($patient['pwd_type'] ?? ''));
            $pwdDetails = trim((string) ($patient['pwd_details'] ?? ''));
            $pwdPendingPath = trim((string) ($patient['pwd_id_pending_path'] ?? ''));
            $pregnancyStatus = trim((string) ($patient['pregnancy_status'] ?? ''));
            $pregnancyLmpDate = trim((string) ($patient['pregnancy_lmp_date'] ?? ''));
            $pregnancyEddDate = trim((string) ($patient['pregnancy_edd_date'] ?? ''));

            $exists = clinic_find_duplicate_user($conn, $username, $email, $phoneForCheck);

            if ($exists) {
                pwd_id_cleanup_pending_file($pwdPendingPath);
                $conn->close();
                unset($_SESSION['pending_patient_registration']);
                $error = clinic_duplicate_user_message($exists, $username, $email, $phoneForCheck);
            } else {
                $pregnancyError = clinic_pregnancy_validate(
                    (string) ($patient['gender'] ?? ''),
                    $pregnancyStatus,
                    $pregnancyLmpDate,
                    $pregnancyEddDate
                );
                if ($pregnancyError !== '') {
                    pwd_id_cleanup_pending_file($pwdPendingPath);
                    $conn->close();
                    unset($_SESSION['pending_patient_registration']);
                    $error = $pregnancyError . ' Please return to registration and try again.';
                } elseif (!pwd_disability_type_is_valid($pwdType)
                    || ($pwdType === 'Other (please specify)' && $pwdDetails === '')
                    || ($pwdType !== '' && pwd_id_file_path($pwdPendingPath) === null)
                ) {
                    pwd_id_cleanup_pending_file($pwdPendingPath);
                    $conn->close();
                    unset($_SESSION['pending_patient_registration']);
                    $error = 'The PWD information is incomplete. Please return to registration and upload the PWD ID again.';
                } else {
                $passwordHash = (string) $patient['password'];
                $displayName = (string) $patient['display_name'];
                $firstName = (string) ($patient['first_name'] ?? '');
                $middleName = (string) ($patient['middle_name'] ?? '');
                $lastName = (string) ($patient['last_name'] ?? '');
                $suffix = (string) ($patient['suffix'] ?? '');
                $role = (string) $patient['role'];
                $phone = clinic_sms_normalize_phone((string) $patient['phone']) ?? (string) $patient['phone'];
                $gender = (string) $patient['gender'];
                $dateOfBirth = (string) $patient['date_of_birth'];
                $age = (int) $patient['age'];
                $civilStatus = (string) $patient['civil_status'];
                $address = (string) $patient['address'];
                $barangay = (string) $patient['barangay'];
                $city = (string) $patient['city'];
                $emergencyName = (string) $patient['emergency_contact_name'];
                $emergencyRelationship = (string) $patient['emergency_contact_relationship'];
                $emergencyNumber = (string) $patient['emergency_contact_number'];
                $insert = $conn->prepare(
                    'INSERT INTO users (
                        username, password, first_name, middle_name, last_name, suffix, role, is_active, email, email_canonical, phone, gender,
                        date_of_birth, age, civil_status, pwd_type, pwd_details, pwd_id_path, address, barangay, city,
                        emergency_contact_name, emergency_contact_relationship,
                        emergency_contact_number, pregnancy_status, pregnancy_lmp_date, pregnancy_edd_date
                    ) VALUES (
                        ?, ?, ?, ?, ?, ?, ?, 1,
                        ?, ?, ?, ?, ?, ?, ?, ?, ?,
                        ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
                    )'
                );
                $pwdIdPath = $pwdType === '' ? null : $pwdPendingPath;
                $pregnancyStatusForInsert = $pregnancyStatus === 'Pregnant' ? 'Pregnant' : '';
                $pregnancyLmpForInsert = $pregnancyStatusForInsert !== '' && $pregnancyLmpDate !== '' ? $pregnancyLmpDate : null;
                $pregnancyEddForInsert = $pregnancyStatusForInsert !== '' && $pregnancyEddDate !== '' ? $pregnancyEddDate : null;
                $bindTypes = str_repeat('s', 12) . 'i' . str_repeat('s', 13);
                if (!$insert) {
                    $created = false;
                    $insertError = $conn->errno;
                } else {
                    $bound = $insert->bind_param(
                        $bindTypes,
                        $username,
                        $passwordHash,
                        $firstName,
                        $middleName,
                        $lastName,
                        $suffix,
                        $role,
                        $emailForInsert,
                        $emailCanonicalForInsert,
                        $phone,
                        $gender,
                        $dateOfBirth,
                        $age,
                        $civilStatus,
                        $pwdType,
                        $pwdDetails,
                        $pwdIdPath,
                        $address,
                        $barangay,
                        $city,
                        $emergencyName,
                        $emergencyRelationship,
                        $emergencyNumber,
                        $pregnancyStatusForInsert,
                        $pregnancyLmpForInsert,
                        $pregnancyEddForInsert
                    );
                    $created = $bound && $insert->execute();
                    $insertError = $insert->errno;
                    $newPatientId = $created ? (int) $insert->insert_id : 0;
                    $insert->close();
                }

                if ($created && $pwdType !== '') {
                    $promotedPwdPath = pwd_id_promote_pending_file($pwdPendingPath);
                    if ($promotedPwdPath === null) {
                        $deleteCreated = $conn->prepare("DELETE FROM users WHERE id = ? AND role = 'patient'");
                        if ($deleteCreated) {
                            $deleteCreated->bind_param('i', $newPatientId);
                            $deleteCreated->execute();
                            $deleteCreated->close();
                        }
                        $created = false;
                        $insertError = 0;
                        $error = 'The PWD ID could not be finalized. Please return to registration and upload it again.';
                    } else {
                        $pathUpdate = $conn->prepare('UPDATE users SET pwd_id_path = ? WHERE id = ? AND role = \'patient\'');
                        if (!$pathUpdate) {
                            pwd_id_delete_file($promotedPwdPath);
                            $created = false;
                            $insertError = 0;
                            $error = 'The PWD ID could not be linked to the account. Please try again.';
                        } else {
                            $pathUpdate->bind_param('si', $promotedPwdPath, $newPatientId);
                            $pathUpdated = $pathUpdate->execute();
                            $pathUpdate->close();
                            if (!$pathUpdated) {
                                pwd_id_delete_file($promotedPwdPath);
                                $deleteCreated = $conn->prepare("DELETE FROM users WHERE id = ? AND role = 'patient'");
                                if ($deleteCreated) {
                                    $deleteCreated->bind_param('i', $newPatientId);
                                    $deleteCreated->execute();
                                    $deleteCreated->close();
                                }
                                $created = false;
                                $insertError = 0;
                                $error = 'The PWD ID could not be linked to the account. Please try again.';
                            } else {
                                $pwdIdPath = $promotedPwdPath;
                            }
                        }
                    }
                }

                if (!$created) {
                    pwd_id_cleanup_pending_file($pwdPendingPath);
                    $duplicateAfterInsert = $insertError === 1062
                        ? clinic_find_duplicate_user($conn, $username, $email, $phoneForCheck)
                        : null;
                    $conn->close();
                    if ($insertError === 1062) {
                        // Re-check after a duplicate-key race so the user sees the actual conflicting field.
                        $error = $duplicateAfterInsert
                            ? clinic_duplicate_user_message($duplicateAfterInsert, $username, $email, $phoneForCheck)
                            : 'These registration details are already registered. Please start again.';
                    } else {
                        $error = 'We could not create your account. Please try again.';
                    }
                } else {
                    $verifiedColumn = $verificationChannel === 'sms' ? 'phone_verified_at' : 'email_verified_at';
                    $verifiedStmt = $conn->prepare("UPDATE users SET {$verifiedColumn} = NOW() WHERE id = ? AND role = 'patient'");
                    if ($verifiedStmt) {
                        $verifiedStmt->bind_param('i', $newPatientId);
                        $verifiedStmt->execute();
                        $verifiedStmt->close();
                    }
                    $registrationSource = (string) ($patient['registration_source'] ?? '');
                    $notificationMessage = $displayName . ' created a verified patient account';
                    if ($registrationSource === 'walkin_qr') {
                        $notificationMessage .= ' using the reception desk QR code.';
                    } else {
                        $notificationMessage .= '.';
                    }
                    create_admin_notification(
                        $conn,
                        'patient_registration',
                        'New patient account',
                        $notificationMessage,
                        $newPatientId
                    );
                    $conn->close();
                    $_SESSION['patient_pending_welcome'] = true;
                    $_SESSION['patient_registration_success'] = [
                        'username' => $patient['username'],
                        'display_name' => $displayName,
                    ];
                    unset($_SESSION['pending_patient_registration']);
                    header('Location: register_patient?created=1' . ($isVerificationModal ? '&modal=1' : ''));
                    exit();
                }
                }
            }
        }
    }
}

$pageTitle = 'Verify Account | Globalife Medical Laboratory & Polyclinic';
$headerBrandOnly = true;
$headerNavigationTarget = '_top';
$publicLoginHref = '/#patient-login';
$publicSignUpHref = 'register_patient';
$additionalStyles = '
    body { background:#eef7fc; min-height:100vh; }
    .verify-page { min-height:calc(100vh - 92px); display:grid; place-items:center; padding:34px 20px; box-sizing:border-box; }
    .verify-card { width:min(100%,500px); background:#fff; border:1px solid #d8eaf3; border-radius:8px; padding:32px; box-shadow:0 18px 42px rgba(20,79,123,.14); text-align:center; box-sizing:border-box; }
    .verify-logo { width:70px; height:70px; border-radius:50%; object-fit:cover; border:3px solid #48cae4; margin-bottom:14px; }
    .verify-card h2 { margin:0 0 8px; color:#073b4c; font-size:1.65rem; }
    .verify-card > p { color:#5e7380; line-height:1.6; margin:0 0 20px; }
    .destination-chip { display:inline-block; max-width:100%; box-sizing:border-box; background:#edf8fd; color:#00699b; border:1px solid #cbe8f5; border-radius:999px; padding:8px 14px; font-weight:700; margin-bottom:20px; overflow-wrap:anywhere; }
    .notice { padding:12px 14px; border-radius:8px; margin-bottom:16px; text-align:left; line-height:1.45; }
    .notice.error { background:#fff0f0; border:1px solid #ffd0d0; color:#8c1d2b; }
    .notice.success { background:#eefaf2; border:1px solid #c7ead2; color:#17652b; }
    .code-input { width:100%; box-sizing:border-box; padding:15px; border:2px solid #cfe2ed; border-radius:8px; text-align:center; font-size:1.5rem; font-weight:800; letter-spacing:.35em; margin-bottom:14px; }
    .code-input:focus { outline:none; border-color:#0077b6; box-shadow:0 0 0 4px rgba(0,119,182,.12); }
    .primary-btn { width:100%; border:0; border-radius:8px; padding:14px 18px; background:#0077b6; color:#fff; font:inherit; font-weight:800; cursor:pointer; }
    .secondary-actions { display:flex; justify-content:center; gap:18px; flex-wrap:wrap; margin-top:18px; }
    .link-btn { border:0; background:transparent; color:#0077b6; padding:4px; font:inherit; font-weight:700; cursor:pointer; text-decoration:underline; }
    .expiry-note { color:#6a7d88; font-size:.84rem; margin-top:14px; }
';

if ($isVerificationModal) {
    $additionalStyles .= '
        body.page-verify-patient-email { background:#fff; overflow:hidden; }
        body.page-verify-patient-email > header,
        body.page-verify-patient-email > footer { display:none; }
        body.page-verify-patient-email .verify-page {
            min-height:100%;
            padding:24px 28px 28px;
            box-sizing:border-box;
        }
        body.page-verify-patient-email .verify-card {
            width:100%;
            max-width:none;
            padding:0;
            border:0;
            border-radius:0;
            box-shadow:none;
        }
        body.page-verify-patient-email .verify-logo,
        body.page-verify-patient-email .verify-card h2 { display:none; }
        body.page-verify-patient-email .verify-card > p { margin-top:0; }
        @media (max-width:560px) {
            body.page-verify-patient-email .verify-page { padding:20px 16px 22px; }
        }
    ';
}

include 'includes/header.php';
?>
<main class="verify-page">
    <section class="verify-card">
        <img src="globalife.png" alt="Globalife" class="verify-logo">
        <h2>Verify your account</h2>
        <p>Enter the code sent to your <?php echo htmlspecialchars($verificationLabel); ?> to finish creating your patient account.</p>
        <div class="destination-chip"><?php echo htmlspecialchars($verificationDestination); ?></div>

        <?php if ($error): ?>
            <div class="notice error"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>
        <?php if ($success): ?>
            <div class="notice success"><?php echo htmlspecialchars($success); ?></div>
        <?php endif; ?>

        <form method="POST" action="verify_patient_email">
            <?php echo clinic_csrf_field(); ?>
            <input type="hidden" name="action" value="verify">
                <?php if ($isVerificationModal): ?>
                    <input type="hidden" name="verification_modal" value="1">
                <?php endif; ?>
            <input
                type="text"
                name="code"
                class="code-input"
                inputmode="numeric"
                autocomplete="one-time-code"
                pattern="[0-9]{6}"
                maxlength="6"
                placeholder="000000"
                aria-label="6-digit verification code"
                required
                autofocus
            >
            <button type="submit" class="primary-btn">Verify and Create Account</button>
        </form>

        <p class="expiry-note">
            The code expires after 10 minutes.
            <?php echo $verificationChannel === 'email'
                ? 'Check your spam folder if it is not in your inbox.'
                : 'Check that your mobile number has signal and can receive text messages.'; ?>
        </p>

        <div class="secondary-actions">
            <form method="POST" action="verify_patient_email">
                <?php echo clinic_csrf_field(); ?>
                <input type="hidden" name="action" value="resend">
                <?php if ($isVerificationModal): ?>
                    <input type="hidden" name="verification_modal" value="1">
                <?php endif; ?>
                <button type="submit" class="link-btn">Resend code</button>
            </form>
            <form method="POST" action="verify_patient_email">
                <?php echo clinic_csrf_field(); ?>
                <input type="hidden" name="action" value="cancel">
                <?php if ($isVerificationModal): ?>
                    <input type="hidden" name="verification_modal" value="1">
                <?php endif; ?>
                <button type="submit" class="link-btn">Change details</button>
            </form>
        </div>
    </section>
</main>
<?php include 'includes/footer.php'; ?>
