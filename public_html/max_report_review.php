<?php
/**
 * Проверка ОДНОГО сообщения-отчёта из чата MAX (принято/частично/не принято
 * + комментарий). Каждое сообщение проверяется отдельно — см. bot_api.php,
 * где каждое сообщение с триггером создаёт свою строку в max_reports.
 */
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/max_client.php';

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
$verdict = (string) ($_POST['verdict'] ?? '');
$comment = trim((string) ($_POST['comment'] ?? ''));
$rateFraction = (string) ($_POST['rate_fraction'] ?? '');

$allowedVerdicts = ['approved', 'rejected', 'partial'];
if (!$reportId || !in_array($verdict, $allowedVerdicts, true)) {
    flash('error', 'Не переданы данные проверки.');
    redirect($returnTo);
}
if (in_array($verdict, ['rejected', 'partial'], true) && $comment === '') {
    flash('error', 'При отклонении или частичной приёмке нужен комментарий.');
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
    flash('error', 'Нельзя проверять собственное сообщение.');
    redirect($returnTo);
}
if ($report['review_status'] !== 'pending') {
    // Защита от повторной проверки: форма должна скрываться сама (см.
    // daily_report_view.php), но старая открытая вкладка или «назад» в
    // браузере всё равно шлёт тот же POST — без этой проверки отчёт
    // переодобрялся заново и в MAX уходило повторное уведомление с
    // новой долей ставки. Решение владельца 08.10.2026.
    flash('error', 'Это сообщение уже проверено — повторная проверка не выполнена.');
    redirect($returnTo);
}

$upd = db()->prepare(
    'UPDATE max_reports SET review_status = ?, review_comment = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?'
);
$upd->execute([$verdict, $comment ?: null, $user['id'], $reportId]);

// Доля ставки выбирается в той же форме, что и вердикт «Принято»/«Частично»
// (решение владельца 05.10.2026) — пишем в daily_reports того же человека/дня.
if (in_array($verdict, ['approved', 'partial'], true) && array_key_exists($rateFraction, rate_fraction_options())) {
    try {
        $beforeStmt = db()->prepare('SELECT rate_fraction FROM daily_reports WHERE user_id = ? AND report_date = ?');
        $beforeStmt->execute([$report['user_id'], $report['report_date']]);
        $oldRate = $beforeStmt->fetchColumn();
        $oldRate = $oldRate !== false ? ($oldRate ?: 'full') : null;

        $rateUpd = db()->prepare('UPDATE daily_reports SET rate_fraction = ? WHERE user_id = ? AND report_date = ?');
        $rateUpd->execute([$rateFraction, $report['user_id'], $report['report_date']]);

        if ($oldRate !== null && $oldRate !== $rateFraction) {
            log_daily_report_change(
                (int) $report['user_id'], $report['report_date'], (int) $user['id'],
                $oldRate, $rateFraction, null, null, 'при проверке сообщения из MAX: ' . $comment
            );
        }
    } catch (PDOException $ex) {
        // rate_fraction появляется миграцией archive/db-2026-10-05/ — без нее просто не пишем долю.
    }
}

// Ставка известна, только если её выбрали в той же форме — не выдумываем
// её для «не принят», там rate_fraction не пишется (см. выше).
$rateSuffix = '';
if (in_array($verdict, ['approved', 'partial'], true) && array_key_exists($rateFraction, rate_fraction_options())) {
    $rateSuffix = ' Ставка: ' . rate_fraction_label($rateFraction) . '.';
}

$verdictText = match ($verdict) {
    'approved' => 'Отчёт принят.' . $rateSuffix,
    'rejected' => 'Отчёт не принят: ' . $comment,
    'partial' => 'Принято частично: ' . $comment . $rateSuffix,
};
$notified = max_send_reply($report['max_chat_id'], $verdictText, $report['max_message_id']);

$flashMessage = 'Проверка сохранена.';
if (!$notified) {
    $flashMessage .= ' Не удалось отправить ответ в MAX — смотрите лог сайта.';
}
flash('success', $flashMessage);
redirect($returnTo);
