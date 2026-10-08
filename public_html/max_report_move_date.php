<?php
/**
 * Перенос сообщения-отчёта из MAX на вчерашний день — для случая «слесарь
 * скидывает отчёт сегодня, но пишет про вчерашнюю смену». Решение владельца
 * 08.10.2026: перенос разрешён ровно на один день назад и только если
 * сообщение датировано сегодняшним днём. Переносить «вчера» в «позавчера»
 * нельзя — report_date после переноса уже не равен сегодняшней дате, и
 * проверка ниже сама не даст сделать это второй раз.
 */
require __DIR__ . '/includes/bootstrap.php';

$user = require_login();
if (!in_array($user['role'], ['admin', 'operations', 'mechanic'], true)) {
    http_response_code(403);
    die('Доступ запрещён.');
}

$returnTo = (string) ($_POST['return_to'] ?? 'report_today.php');
$allowedReturn = '/^(report_today\.php|timesheet\.php(\?year=\d{4}&month=\d{1,2})?|daily_report_view\.php\?user_id=\d+&date=\d{4}-\d{2}-\d{2})$/';
if (!preg_match($allowedReturn, $returnTo)) {
    $returnTo = 'report_today.php';
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect($returnTo);
}

csrf_verify();

$reportId = (int) ($_POST['report_id'] ?? 0);
if (!$reportId) {
    flash('error', 'Не передан отчёт.');
    redirect($returnTo);
}

$stmt = db()->prepare('SELECT * FROM max_reports WHERE id = ?');
$stmt->execute([$reportId]);
$report = $stmt->fetch();

if (!$report) {
    flash('error', 'Сообщение не найдено.');
    redirect($returnTo);
}
if ((int) $report['user_id'] === (int) $user['id']) {
    flash('error', 'Нельзя переносить дату собственного сообщения.');
    redirect($returnTo);
}

$today = date('Y-m-d');
if ($report['report_date'] !== $today) {
    // Главная защита правила «не дальше вчера»: перенос разрешён только
    // с сегодняшней даты. Уже перенесённое (или изначально более старое)
    // сообщение сюда не попадёт, что бы ни пришло в запросе.
    flash('error', 'Перенести можно только сообщение, датированное сегодняшним днём.');
    redirect($returnTo);
}
$yesterday = date('Y-m-d', strtotime('-1 day'));

$pdo = db();
$pdo->beginTransaction();
try {
    $pdo->prepare('UPDATE max_reports SET report_date = ? WHERE id = ?')
        ->execute([$yesterday, $reportId]);

    // Отмечаем присутствие за вчера — ровно так же, как это делает
    // bot_api.php при приёме отчёта, только с другой датой. Сегодняшнюю
    // отметку присутствия не трогаем: если за сегодня есть и другие
    // основания считать человека присутствующим, снимать её не наше дело.
    $pdo->prepare(
        'INSERT INTO daily_reports (user_id, report_date, is_present) VALUES (?, ?, 1)
         ON DUPLICATE KEY UPDATE is_present = 1'
    )->execute([(int) $report['user_id'], $yesterday]);

    $pdo->commit();
} catch (PDOException $ex) {
    $pdo->rollBack();
    flash('error', 'Не удалось перенести дату, попробуйте ещё раз.');
    redirect($returnTo);
}

// Метка «отчёт сдан на следующий день» — отдельно от основного переноса:
// late_reported появляется миграцией archive/db-2026-10-08/, без неё просто
// не отмечаем, перенос самой даты уже случился и откатывать его не за что.
try {
    $pdo->prepare('UPDATE daily_reports SET late_reported = 1 WHERE user_id = ? AND report_date = ?')
        ->execute([(int) $report['user_id'], $yesterday]);
} catch (PDOException $ex) {
    // колонки ещё нет — отметка появится после миграции
}

log_daily_report_change(
    (int) $report['user_id'], $yesterday, (int) $user['id'],
    null, null, null, null,
    "перенос сообщения #$reportId с $today на $yesterday (отчёт сдан сегодня за вчерашнюю смену)"
);

flash('success', 'Сообщение перенесено на вчера.');
redirect($returnTo);
