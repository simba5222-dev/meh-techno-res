<?php
/**
 * Приём отчётов от бота MAX. Каждое сообщение с триггером — отдельная
 * строка в max_reports (проверяется по одному, не склеивается за день).
 * daily_reports обновляется только для отметки присутствия (is_present).
 * Вызывается ботом (/home/claude/max), не браузером — вместо сессии/CSRF
 * проверяется заголовок X-Bot-Token (см. BOT_API_TOKEN в config.php).
 * Поддерживает ?dry_run=1 — прогоняет все проверки, ничего не пишет в БД.
 */
require __DIR__ . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

function json_fail(string $message, int $code = 400): void
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

$token = $_SERVER['HTTP_X_BOT_TOKEN'] ?? '';
if (!defined('BOT_API_TOKEN') || BOT_API_TOKEN === '' || !hash_equals(BOT_API_TOKEN, $token)) {
    json_fail('unauthorized', 401);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_fail('method_not_allowed', 405);
}

$action = $_POST['action'] ?? '';
$dryRun = ($_GET['dry_run'] ?? '') === '1';

if ($action === 'register') {
    $maxUserId = trim((string) ($_POST['max_user_id'] ?? ''));
    $displayName = trim((string) ($_POST['display_name'] ?? ''));
    if ($maxUserId === '') {
        json_fail('missing_fields', 400);
    }

    // user_max_accounts появляется миграцией archive/db-2026-10-07/migration_max_accounts.sql —
    // без неё регистрация пока недоступна, отвечаем понятной ошибкой, а не падаем.
    try {
        $row = db()->prepare(
            'SELECT u.* FROM users u JOIN user_max_accounts uma ON uma.user_id = u.id WHERE uma.max_user_id = ?'
        );
        $row->execute([$maxUserId]);
    } catch (PDOException $ex) {
        json_fail('not_ready', 503);
    }
    $existing = $row->fetch();
    if ($existing) {
        echo json_encode(['ok' => true, 'already_registered' => true, 'full_name' => $existing['full_name']], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $fullName = $displayName !== '' ? $displayName : ('Слесарь MAX ' . $maxUserId);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("INSERT INTO users (full_name, role, can_login, auto_created) VALUES (?, 'fitter', 0, 1)");
        $stmt->execute([$fullName]);
        $newId = (int) $pdo->lastInsertId();
        if (!add_user_max_account($newId, $maxUserId, null, 'через кнопку «Регистрация» в MAX')) {
            throw new RuntimeException('user_max_accounts недоступна');
        }
        $pdo->commit();
        echo json_encode(['ok' => true, 'full_name' => $fullName], JSON_UNESCAPED_UNICODE);
    } catch (Exception $ex) {
        $pdo->rollBack();
        json_fail('save_failed', 500);
    }
    exit;
}

if ($action === 'link_account') {
    $code = trim((string) ($_POST['code'] ?? ''));
    $maxUserId = trim((string) ($_POST['max_user_id'] ?? ''));
    if ($code === '' || $maxUserId === '') {
        json_fail('missing_fields', 400);
    }
    $result = consume_max_link_code($code, $maxUserId);
    if (!$result['ok']) {
        json_fail($result['error'], 404);
    }
    echo json_encode(['ok' => true, 'full_name' => $result['user']['full_name']], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action !== 'submit_report') {
    json_fail('unknown_action', 400);
}

$maxUserId = trim((string) ($_POST['max_user_id'] ?? ''));
$text = trim((string) ($_POST['text'] ?? ''));
$maxMessageId = trim((string) ($_POST['max_message_id'] ?? ''));
$maxChatId = trim((string) ($_POST['max_chat_id'] ?? ''));

if ($maxUserId === '' || $text === '' || $maxMessageId === '' || $maxChatId === '') {
    json_fail('missing_fields', 400);
}

// user_max_accounts появляется миграцией archive/db-2026-10-07/migration_max_accounts.sql —
// до её применения ищем по старому единственному полю users.max_user_id.
try {
    $stmt = db()->prepare(
        "SELECT u.* FROM users u
         JOIN user_max_accounts uma ON uma.user_id = u.id
         WHERE uma.max_user_id = ? AND u.role IN ('mechanic','fitter') AND u.is_active = 1"
    );
    $stmt->execute([$maxUserId]);
    $sender = $stmt->fetch();
} catch (PDOException $ex) {
    $stmt = db()->prepare(
        "SELECT * FROM users WHERE max_user_id = ? AND role IN ('mechanic','fitter') AND is_active = 1"
    );
    $stmt->execute([$maxUserId]);
    $sender = $stmt->fetch();
}

if (!$sender) {
    json_fail('unlinked_sender', 404);
}

if ($dryRun) {
    echo json_encode([
        'ok' => true,
        'dry_run' => true,
        'would_record_for' => $sender['full_name'],
        'user_id' => (int) $sender['id'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$pdo = db();
$userId = (int) $sender['id'];

// report_date — необязательное поле, только для довосстановления отчётов,
// потерянных при сбое сети между ботом и сайтом (03.11.2026): бот находит
// исходное сообщение в истории MAX и присылает его повторно с настоящей
// датой, вместо того чтобы задним числом записать её сегодняшней. Поле не
// приходит от пользователя MAX, только от самого бота — доверяем ему, но
// всё равно не шире месяца назад и не в будущее, на случай опечатки.
$reportDateInput = trim((string) ($_POST['report_date'] ?? ''));
if ($reportDateInput !== '') {
    $parsed = DateTime::createFromFormat('Y-m-d', $reportDateInput);
    $validRange = $parsed
        && $parsed->format('Y-m-d') === $reportDateInput
        && $reportDateInput <= date('Y-m-d')
        && $reportDateInput >= date('Y-m-d', strtotime('-31 days'));
    if (!$validRange) {
        json_fail('bad_report_date', 400);
    }
    $today = $reportDateInput;
} else {
    $today = date('Y-m-d');
}

// Отмечаем присутствие на сегодня, текст сюда больше не пишем — он теперь
// живёт отдельной строкой в max_reports (см. ниже), чтобы каждое сообщение
// проверялось по отдельности.
$pdo->prepare(
    "INSERT INTO daily_reports (user_id, report_date, is_present) VALUES (?, ?, 1)
     ON DUPLICATE KEY UPDATE is_present = 1"
)->execute([$userId, $today]);

try {
    $ins = $pdo->prepare(
        'INSERT INTO max_reports (user_id, report_date, text, max_chat_id, max_message_id)
         VALUES (?, ?, ?, ?, ?)'
    );
    $ins->execute([$userId, $today, $text, $maxChatId, $maxMessageId]);
    $reportId = (int) $pdo->lastInsertId();
} catch (PDOException $ex) {
    if ($ex->getCode() === '23000') {
        // Дубликат max_message_id — это сообщение уже приходило раньше
        // (например, бот переопросил его после перезапуска). Не ошибка.
        echo json_encode(['ok' => true, 'duplicate' => true], JSON_UNESCAPED_UNICODE);
        exit;
    }
    throw $ex;
}

$filesResult = save_max_report_files($reportId, $_FILES['files'] ?? []);

echo json_encode([
    'ok' => true,
    'report_id' => $reportId,
    'files_saved' => $filesResult['saved'],
    'file_errors' => $filesResult['errors'],
], JSON_UNESCAPED_UNICODE);
