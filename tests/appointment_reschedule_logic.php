<?php

require_once __DIR__ . '/../includes/appointment_reschedule.php';

function expect_true(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$now = new DateTimeImmutable('2026-12-17 09:00:00', new DateTimeZone('Asia/Manila'));
$future = [
    'appointment_date' => '2026-12-18',
    'appointment_time' => '10:00:00',
    'status' => 'confirmed',
    'queue_status' => 'waiting',
];

expect_true(
    appointment_reschedule_is_approvable($future, 'doctor', 'patient', $now),
    'A future confirmed appointment should remain approvable.'
);

$pendingDoctorRequest = $future;
$pendingDoctorRequest['status'] = 'pending';
expect_true(
    appointment_reschedule_is_approvable($pendingDoctorRequest, 'doctor', 'doctor', $now),
    'A doctor-created future pending consultation should be approvable.'
);
expect_true(
    !appointment_reschedule_is_approvable($pendingDoctorRequest, 'doctor', 'patient', $now),
    'A patient-created pending appointment should not bypass the confirmed-status rule.'
);

$serving = $future;
$serving['queue_status'] = 'serving';
expect_true(
    !appointment_reschedule_is_approvable($serving, 'doctor', 'doctor', $now),
    'A consultation that is already serving should not be rescheduled.'
);

$expired = $future;
$expired['appointment_date'] = '2026-12-16';
expect_true(
    !appointment_reschedule_is_approvable($expired, 'doctor', 'patient', $now),
    'An expired appointment should not be rescheduled.'
);

echo "appointment_reschedule_logic: PASS\n";
