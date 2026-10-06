<?php
/**
 * Проверка ежедневного отчёта (принято / не принято / частично + комментарий).
 * Обычная форма (как остальные действия на report_today.php) — не AJAX.
 * Доступно admin и mechanic. Если отчёт пришёл из группы MAX — комментарий
 * уходит туда же ответом на исходное сообщение (includes/max_client.php).
 */
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/max_client.php';

$user = require_login();
if (!in_array($user['role'], ['admin', 'operations', 'mechanic'], true)) {
    http_response_code(403);
    die('Доступ запрещён.');
}

// Куда вернуться после проверки — со страницы отчёта или из табеля за
// конкретный месяц. Разрешён только короткий список локальных страниц,
// чтобы нельзя было подсунуть редирект на чужой сайт.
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

$stmt = db()->prepare('SELECT * FROM daily_reports WHERE id = ?');
$stmt->execute([$reportId]);
$report = $stmt->fetch();

if (!$report) {
    flash('error', 'Отчёт не найден.');
    redirect($returnTo);
}
if ((int) $report['user_id'] === (int) $user['id']) {
    flash('error', 'Нельзя проверять собственный отчёт.');
    redirect($returnTo);
}

// Доля ставки выбирается в той же форме, что и вердикт «Принято»/«Частично»
// (решение владельца 05.10.2026) — пишем вместе с проверкой, если поле прислано.
$oldReviewStatus = $report['review_status'] ?? 'pending';
$oldRateFraction = $report['rate_fraction'] ?? null;

if (in_array($verdict, ['approved', 'partial'], true) && array_key_exists($rateFraction, rate_fraction_options())) {
    try {
        $upd = db()->prepare(
            'UPDATE daily_reports
                SET review_status = ?, review_comment = ?, reviewed_by = ?, reviewed_at = NOW(), rate_fraction = ?
              WHERE id = ?'
        );
        $upd->execute([$verdict, $comment ?: null, $user['id'], $rateFraction, $reportId]);
        log_daily_report_change(
            (int) $report['user_id'], $report['report_date'], (int) $user['id'],
            $oldRateFraction, $rateFraction, $oldReviewStatus, $verdict, $comment
        );
    } catch (PDOException $ex) {
        // rate_fraction появляется миграцией archive/db-2026-10-05/ — без неё пишем без доли.
        $upd = db()->prepare(
            'UPDATE daily_reports SET review_status = ?, review_comment = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?'
        );
        $upd->execute([$verdict, $comment ?: null, $user['id'], $reportId]);
        log_daily_report_change(
            (int) $report['user_id'], $report['report_date'], (int) $user['id'],
            null, null, $oldReviewStatus, $verdict, $comment
        );
    }
} else {
    $upd = db()->prepare(
        'UPDATE daily_reports
            SET review_status = ?, review_comment = ?, reviewed_by = ?, reviewed_at = NOW()
          WHERE id = ?'
    );
    $upd->execute([$verdict, $comment ?: null, $user['id'], $reportId]);
    log_daily_report_change(
        (int) $report['user_id'], $report['report_date'], (int) $user['id'],
        null, null, $oldReviewStatus, $verdict, $comment
    );
}

$notified = false;
if (!empty($report['max_chat_id']) && !empty($report['max_message_id'])) {
    $verdictText = match ($verdict) {
        'approved' => 'Отчёт принят.',
        'rejected' => 'Отчёт не принят: ' . $comment,
        'partial' => 'Принято частично: ' . $comment,
    };
    $notified = max_send_reply($report['max_chat_id'], $verdictText, $report['max_message_id']);
}

$flashMessage = 'Проверка сохранена.';
if (!empty($report['max_chat_id']) && !$notified) {
    $flashMessage .= ' Не удалось отправить ответ в MAX — смотрите лог сайта.';
}
flash('success', $flashMessage);
redirect($returnTo);
