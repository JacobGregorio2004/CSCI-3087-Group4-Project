<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

$userId = current_user_id();
$db = database();

function rows_for_user(PDO $db, string $sql, int $userId): array {
    $stmt = $db->prepare($sql);
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

function read_json(?string $value, array $fallback): array {
    $decoded = json_decode($value ?? '', true);
    return is_array($decoded) ? $decoded : $fallback;
}

function ensure_preferences(PDO $db, int $userId): void {
    execute($db, 'INSERT IGNORE INTO planner_preferences
                  (user_id, starting_balance, board_stickers, calendar_decorations)
                  VALUES (?, 0.00, ?, ?)', [$userId, '[]', '{}']);
}

function validate_photo($image): void {
    if (!is_string($image) || strlen($image) > 4 * 1024 * 1024 ||
        !preg_match('~^data:image/jpeg;base64,[A-Za-z0-9+/=]+$~D', $image)) {
        json_response(422, ['error' => 'Invalid photo sticker.']);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $events = [];
    foreach (rows_for_user($db, 'SELECT * FROM events WHERE user_id = ? ORDER BY event_date, event_id', $userId) as $row) {
        $events[] = [
            'id' => $row['client_id'] ?: 'legacy_event_' . $row['event_id'],
            'title' => $row['title'], 'date' => $row['event_date'],
            'time' => $row['start_time'] ? substr($row['start_time'], 0, 5) : '',
            'endTime' => $row['end_time'] ? substr($row['end_time'], 0, 5) : '',
            'description' => $row['description'], 'category' => $row['category'] ?: 'other',
            'weekTaskDone' => (bool)$row['week_task_done']
        ];
    }

    $tasks = [];
    foreach (rows_for_user($db, 'SELECT * FROM tasks WHERE user_id = ? ORDER BY task_id', $userId) as $row) {
        $tasks[] = [
            'id' => $row['client_id'] ?: 'legacy_task_' . $row['task_id'],
            'text' => $row['task_text'], 'description' => $row['description'],
            'category' => $row['category'] ?: 'school', 'dueDate' => $row['due_date'],
            'done' => (bool)$row['completed']
        ];
    }

    $transactions = [];
    foreach (rows_for_user($db, 'SELECT * FROM transactions WHERE user_id = ? ORDER BY transaction_date, transaction_id', $userId) as $row) {
        $transactions[] = [
            'id' => $row['client_id'] ?: 'legacy_transaction_' . $row['transaction_id'],
            'type' => $row['transaction_type'],
            'title' => $row['description'] ?: $row['category'],
            'category' => $row['category'],
            'date' => $row['transaction_date'],
            'amountCents' => decimal_to_cents($row['amount'])
        ];
    }

    $budgets = [];
    foreach (rows_for_user($db, 'SELECT period_type, start_date, budget_amount FROM budgets WHERE user_id = ? ORDER BY budget_id', $userId) as $row) {
        $period = $row['period_type'] === 'weekly' ? 'week' : 'month';
        $budgets[$period . ':' . $row['start_date']] = decimal_to_cents($row['budget_amount']);
    }

    $folders = [];
    foreach (rows_for_user($db, 'SELECT folder_id, folder_name, folder_key FROM folders WHERE user_id = ? ORDER BY folder_id', $userId) as $row) {
        $folders[] = [
            'key' => $row['folder_key'] ?: 'custom_legacy_' . $row['folder_id'],
            'name' => $row['folder_name']
        ];
    }
    $prefs = rows_for_user($db, 'SELECT * FROM planner_preferences WHERE user_id = ?', $userId);
    $pref = $prefs[0] ?? null;

    json_response(200, ['ok' => true, 'state' => [
        'events' => $events,
        'tasks' => $tasks,
        'customCategories' => $folders,
        'boardStickers' => read_json($pref['board_stickers'] ?? null, []),
        'boardSettings' => ['background' => $pref['board_background'] ?? '#fffdf8'],
        'calendarDecorations' => (object)read_json($pref['calendar_decorations'] ?? null, []),
        'finance' => [
            'startingBalanceCents' => $pref ? decimal_to_cents($pref['starting_balance']) : 0,
            'budgets' => (object)$budgets,
            'transactions' => $transactions
        ]
    ]]);
}
