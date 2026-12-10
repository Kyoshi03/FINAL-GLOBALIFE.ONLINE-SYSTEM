<?php
declare(strict_types=1);

if (!hash_equals('gl-normalize-emails-20261210', (string) ($_GET['token'] ?? ''))) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/config/database.php';
header('Content-Type: application/json; charset=utf-8');

$targets = [
    66 => ['name' => 'Ana Lon D Gumapon', 'old' => 'ana.lon.gumapon@gmail.com', 'new' => 'analongumapon@gmail.com'],
    67 => ['name' => 'Norie Ann A Iso', 'old' => 'norie.ann.iso@gmail.com', 'new' => 'norieanniso@gmail.com'],
    68 => ['name' => 'Maricar B Montoya', 'old' => 'maricar.montoya@gmail.com', 'new' => 'maricarmontoya@gmail.com'],
    69 => ['name' => 'Jonalyn T Salamanca', 'old' => 'jonalyn.salamanca@gmail.com', 'new' => 'jonalynsalamanca@gmail.com'],
    70 => ['name' => 'Ana B De Castro', 'old' => 'ana.de.castro@gmail.com', 'new' => 'anadecastro@gmail.com'],
];

function normalize_email_rows(mysqli $conn, array $targets): array {
    $ids = implode(',', array_map('intval', array_keys($targets)));
    $result = $conn->query("SELECT id, username, first_name, middle_name, last_name, email, email_verified_at
                            FROM users
                            WHERE role = 'patient' AND id IN ({$ids})
                            ORDER BY id");
    return $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
}

try {
    $conn = getDBConnection();
    $mode = strtolower(trim((string) ($_GET['mode'] ?? 'dry-run')));
    $rows = normalize_email_rows($conn, $targets);
    $byId = [];
    foreach ($rows as $row) $byId[(int) $row['id']] = $row;
    $conflicts = [];
    foreach ($targets as $id => $target) {
        $stmt = $conn->prepare('SELECT id, username FROM users WHERE LOWER(email) = LOWER(?) AND id <> ? LIMIT 1');
        $stmt->bind_param('si', $target['new'], $id);
        $stmt->execute();
        $conflict = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($conflict) $conflicts[] = ['email' => $target['new'], 'existing_user_id' => (int) $conflict['id'], 'username' => (string) $conflict['username']];
    }

    if ($mode === 'dry-run') {
        $plan = [];
        foreach ($targets as $id => $target) {
            $row = $byId[$id] ?? null;
            $plan[] = [
                'patient_id' => $id,
                'name' => $target['name'],
                'current_email' => $row['email'] ?? null,
                'new_email' => $target['new'],
                'guard_matches' => $row && strtolower((string) ($row['email'] ?? '')) === $target['old'],
                'format_valid' => (bool) preg_match('/^[a-z0-9]+@gmail\.com$/', $target['new']),
            ];
        }
        echo json_encode(['ok' => count($rows) === count($targets) && $conflicts === [], 'mode' => 'dry-run', 'plan' => $plan, 'conflicts' => $conflicts, 'note' => 'Read-only inspection. No data was changed or sent.'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($mode !== 'execute') throw new RuntimeException('Unsupported mode.');
    if (count($rows) !== count($targets)) throw new RuntimeException('One or more target patients could not be found.');
    if ($conflicts !== []) throw new RuntimeException('A target email already belongs to another user.');

    $conn->begin_transaction();
    $locked = normalize_email_rows($conn, $targets);
    $lockedById = [];
    foreach ($locked as $row) $lockedById[(int) $row['id']] = $row;
    $before = [];
    foreach ($targets as $id => $target) {
        $row = $lockedById[$id] ?? null;
        if (!$row || strtolower((string) ($row['email'] ?? '')) !== $target['old']) {
            throw new RuntimeException('Guard check failed for patient #' . $id . '; nothing was changed.');
        }
        $before[] = $row;
    }

    $update = $conn->prepare("UPDATE users SET email = ? WHERE id = ? AND role = 'patient' AND LOWER(email) = LOWER(?)");
    if (!$update) throw new RuntimeException('Could not prepare the email update.');
    $updated = [];
    foreach ($targets as $id => $target) {
        $newEmail = $target['new'];
        $oldEmail = $target['old'];
        $update->bind_param('sis', $newEmail, $id, $oldEmail);
        if (!$update->execute() || $update->affected_rows !== 1) throw new RuntimeException('Could not update patient #' . $id . '.');
        $updated[] = ['patient_id' => $id, 'name' => $target['name'], 'email' => $newEmail];
    }
    $update->close();
    $conn->commit();
    echo json_encode(['ok' => true, 'mode' => 'execute', 'before' => $before, 'updated' => $updated, 'note' => 'Only the five email fields were changed. No email or SMS was sent.'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    if (isset($conn) && $conn instanceof mysqli) @$conn->rollback();
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
}
