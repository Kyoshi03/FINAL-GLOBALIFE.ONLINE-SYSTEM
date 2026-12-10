<?php
declare(strict_types=1);

if (($_GET['token'] ?? '') !== 'gl-email-scan-20261210') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/user_registration.php';

$conn = @new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
if ($conn->connect_error) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'database connection failed']);
    exit;
}
$conn->set_charset('utf8mb4');

$hasColumn = false;
$columnResult = $conn->query("SHOW COLUMNS FROM users LIKE 'email_canonical'");
$hasColumn = (bool) ($columnResult && $columnResult->num_rows > 0);
$indexResult = $conn->query("SHOW INDEX FROM users WHERE Key_name = 'uq_users_email_canonical'");
$hasIndex = (bool) ($indexResult && $indexResult->num_rows > 0);

$groups = [];
$result = $conn->query("SELECT id, first_name, last_name, email FROM users WHERE email IS NOT NULL AND TRIM(email) <> '' ORDER BY id ASC");
if ($result) {
    while ($row = $result->fetch_assoc()) {
        $canonical = clinic_email_canonical((string) ($row['email'] ?? ''));
        $groups[$canonical][] = [
            'id' => (int) $row['id'],
            'name' => trim((string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? '')),
            'email' => (string) ($row['email'] ?? ''),
        ];
    }
}

$duplicates = [];
foreach ($groups as $canonical => $records) {
    if (count($records) > 1) {
        $duplicates[$canonical] = $records;
    }
}

$selected = [];
$selectedResult = $conn->query("SELECT id, first_name, last_name, email, email_canonical FROM users WHERE id IN (66,67,68,69,70) ORDER BY id ASC");
if ($selectedResult) {
    while ($row = $selectedResult->fetch_assoc()) {
        $selected[] = $row;
    }
}

$duplicateTest = null;
$duplicateTestMessage = null;
$appConn = getDBConnection();
$duplicateTest = clinic_find_duplicate_user($appConn, 'fresh-test-user-2026', 'ana.de.castro@gmail.com', '');
if ($duplicateTest) {
    $duplicateTestMessage = clinic_duplicate_user_message($duplicateTest, 'fresh-test-user-2026', 'ana.de.castro@gmail.com', '');
}
$appConn->close();

header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'ok' => true,
    'email_canonical_column' => $hasColumn,
    'unique_index' => $hasIndex,
    'duplicate_groups' => $duplicates,
    'selected_test_accounts' => $selected,
    'duplicate_detection_test' => [
        'matched_user_id' => $duplicateTest ? (int) ($duplicateTest['id'] ?? 0) : null,
        'message' => $duplicateTestMessage,
    ],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
$conn->close();
