<?php
/**
 * Карточка одного сотрудника за один день — открывается кликом по ячейке
 * табеля (timesheet.php). Показывает отметку присутствия/самостоятельный
 * отчёт (daily_reports) и отдельно — каждое сообщение из чата MAX за этот
 * день (max_reports), каждое со своей кнопкой проверки.
 */
require __DIR__ . '/includes/bootstrap.php';

$user = require_login();
if (!in_array($user['role'], ['admin', 'operations', 'mechanic'], true)) {
    http_response_code(403);
    die('Доступ запрещён.');
}

$targetUserId = (int) ($_GET['user_id'] ?? (int) ($_POST['user_id'] ?? 0));
$date = (string) ($_GET['date'] ?? (string) ($_POST['date'] ?? ''));
if (!$targetUserId || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    flash('error', 'Некорректный запрос.');
    redirect('timesheet.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'set_rate' && has_full_access()) {
    csrf_verify();
    $rateCode = $_POST['rate_fraction'] ?? 'full';
    if (!array_key_exists($rateCode, rate_fraction_options())) {
        $rateCode = 'full';
    }
    try {
        $beforeStmt = db()->prepare('SELECT rate_fraction FROM daily_reports WHERE user_id = ? AND report_date = ?');
        $beforeStmt->execute([$targetUserId, $date]);
        $oldRate = $beforeStmt->fetchColumn();
        $oldRate = $oldRate !== false ? ($oldRate ?: 'full') : null;

        $upd = db()->prepare('UPDATE daily_reports SET rate_fraction = ? WHERE user_id = ? AND report_date = ?');
        $upd->execute([$rateCode, $targetUserId, $date]);

        if ($oldRate !== null && $oldRate !== $rateCode) {
            log_daily_report_change($targetUserId, $date, (int) $user['id'], $oldRate, $rateCode, null, null);
        }
        flash('success', 'Доля ставки сохранена.');
    } catch (PDOException $ex) {
        // Столбец rate_fraction появляется миграцией archive/db-2026-10-05/.
        // Текст настоящей ошибки БД показываем админу прямо — страница не
        // публичная, а гадать «миграция или что-то другое» дольше, чем
        // прочитать её своими глазами (найдено 06.10.2026 — владелец
        // применил миграцию, а ошибка осталась прежней, причина оказалась
        // не в колонке).
        flash('error', 'Не удалось сохранить: ' . $ex->getMessage());
    }
    redirect('daily_report_view.php?user_id=' . $targetUserId . '&date=' . $date);
}

$targetStmt = db()->prepare('SELECT * FROM users WHERE id = ?');
$targetStmt->execute([$targetUserId]);
$target = $targetStmt->fetch();
if (!$target) {
    flash('error', 'Сотрудник не найден.');
    redirect('timesheet.php');
}

$dayStmt = db()->prepare('SELECT * FROM daily_reports WHERE user_id = ? AND report_date = ?');
$dayStmt->execute([$targetUserId, $date]);
$dayRecord = $dayStmt->fetch();

$msgStmt = db()->prepare(
    'SELECT * FROM max_reports WHERE user_id = ? AND report_date = ? ORDER BY created_at ASC'
);
$msgStmt->execute([$targetUserId, $date]);
$messages = $msgStmt->fetchAll();

$dayTasks = tasks_due_for_user_on($targetUserId, $date);
$dayTaskEvents = task_events_for_user_on($targetUserId, $date);

$isOwn = $targetUserId === (int) $user['id'];
$backUrl = 'timesheet.php?year=' . (int) substr($date, 0, 4) . '&month=' . (int) substr($date, 5, 2);
$returnParam = 'daily_report_view.php?user_id=' . $targetUserId . '&date=' . $date;
$changeLog = has_full_access() ? daily_report_log($targetUserId, $date) : [];

// Доля ставки — одна на весь день (daily_reports.rate_fraction), а не на
// каждое проверяемое сообщение. Если за день несколько сообщений из MAX,
// спрашивать её при подтверждении каждого — путать одно и то же вопросом
// по два-три раза подряд. Показываем выбор ровно в первой форме проверки
// на странице (общий отчёт, если ждёт проверки, иначе первое сообщение);
// остальные подтверждаются без него.
$rateAskedOnce = false;

require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
    <h1><?= e($target['full_name']) ?> — <?= fmt_date($date) ?></h1>
    <a href="<?= e($backUrl) ?>" class="btn-link">← Назад к табелю</a>
</div>

<div class="form-card">
    <div class="mechanic-card-head">
        <strong>Присутствие</strong>
        <span class="badge <?= ($dayRecord && $dayRecord['is_present']) ? 'badge-verified' : 'badge-rejected' ?>">
            <?= ($dayRecord && $dayRecord['is_present']) ? 'Был на работе' : 'Не был' ?>
        </span>
    </div>

    <?php if ($dayRecord && has_full_access() && $dayRecord['is_present']): ?>
        <div class="rate-display">
            Доля ставки за день: <b><?= e(rate_fraction_label($dayRecord['rate_fraction'] ?? 'full')) ?></b>
            <button type="button" class="btn-link" data-toggle="rateEditor">изменить</button>
        </div>
        <form method="post" id="rateEditor" class="inline-form-row rate-editor" hidden>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="set_rate">
            <input type="hidden" name="user_id" value="<?= (int) $targetUserId ?>">
            <input type="hidden" name="date" value="<?= e($date) ?>">
            <select name="rate_fraction" onchange="this.form.submit()">
                <?php foreach (rate_fraction_options() as $code => $label): ?>
                    <option value="<?= e($code) ?>" <?= ($dayRecord['rate_fraction'] ?? 'full') === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </form>
    <?php endif; ?>

    <?php if ($dayRecord && $dayRecord['summary']): ?>
        <div class="review-block">
            <p class="report-summary-cell"><?= nl2br(e($dayRecord['summary'])) ?></p>
            <p>
                <span class="badge <?= daily_report_review_class($dayRecord['review_status'] ?? 'pending') ?>">
                    <?= e(daily_report_review_label($dayRecord['review_status'] ?? 'pending')) ?>
                </span>
            </p>
            <?php if (!empty($dayRecord['review_comment'])): ?>
                <p class="hint">Комментарий: <?= nl2br(e($dayRecord['review_comment'])) ?></p>
            <?php endif; ?>
            <?php if (!$isOwn && ($dayRecord['review_status'] ?? 'pending') === 'pending'): ?>
                <form method="post" action="daily_report_review.php" class="review-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="report_id" value="<?= (int) $dayRecord['id'] ?>">
                    <input type="hidden" name="return_to" value="<?= e($returnParam) ?>">
                    <input type="hidden" name="verdict" value="">
                    <input type="hidden" name="rate_fraction" value="">
                    <div class="inline-form-row review-step-main">
                        <input type="text" name="comment" placeholder="Комментарий" style="flex:1;min-width:220px;">
                        <button type="button" class="btn btn-success" data-verdict="approved">Принято</button>
                        <button type="button" class="btn btn-warn" data-verdict="partial">Частично</button>
                        <button type="button" class="btn btn-danger" data-verdict="rejected">Не принято</button>
                    </div>
                    <?php if (!$rateAskedOnce): $rateAskedOnce = true; ?>
                    <div class="review-step-rate" hidden>
                        <label>Доля ставки за день
                            <select class="rate-select">
                                <?php foreach (rate_fraction_options() as $code => $label): ?>
                                    <option value="<?= e($code) ?>"><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <button type="button" class="btn btn-primary" data-rate-confirm>Подтвердить</button>
                        <button type="button" class="btn" data-rate-cancel>Назад</button>
                    </div>
                    <?php endif; ?>
                </form>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($messages): ?>
        <?php foreach ($messages as $m): $files = max_report_files((int) $m['id']); ?>
            <div class="review-block">
                <div class="mechanic-card-head">
                    <span class="hint">Сообщение из MAX, <?= fmt_datetime($m['created_at']) ?></span>
                    <span class="badge <?= daily_report_review_class($m['review_status']) ?>"><?= e(daily_report_review_label($m['review_status'])) ?></span>
                </div>
                <p class="report-summary-cell"><?= nl2br(e($m['text'])) ?></p>
                <?php if ($files): ?>
                    <div class="report-attachments">
                        <?php foreach ($files as $f): ?>
                            <?php if ($f['file_type'] === 'image'): ?>
                                <a href="<?= e($f['file_path']) ?>" target="_blank"><img src="<?= e($f['file_path']) ?>" alt="" class="report-thumb"></a>
                            <?php else: ?>
                                <a href="<?= e($f['file_path']) ?>" target="_blank">🎬 видео</a>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <?php if ($m['review_comment']): ?>
                    <p class="hint">Комментарий: <?= nl2br(e($m['review_comment'])) ?></p>
                <?php endif; ?>
                <?php if (!$isOwn && $m['review_status'] === 'pending'): ?>
                    <form method="post" action="max_report_review.php" class="review-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="report_id" value="<?= (int) $m['id'] ?>">
                        <input type="hidden" name="return_to" value="<?= e($returnParam) ?>">
                        <input type="hidden" name="verdict" value="">
                        <input type="hidden" name="rate_fraction" value="">
                        <div class="inline-form-row review-step-main">
                            <input type="text" name="comment" placeholder="Комментарий" value="<?= e($m['review_comment'] ?? '') ?>" style="flex:1;min-width:220px;">
                            <button type="button" class="btn btn-success" data-verdict="approved">Принято</button>
                            <button type="button" class="btn btn-warn" data-verdict="partial">Частично</button>
                            <button type="button" class="btn btn-danger" data-verdict="rejected">Не принято</button>
                        </div>
                        <?php if (!$rateAskedOnce): $rateAskedOnce = true; ?>
                        <div class="review-step-rate" hidden>
                            <label>Доля ставки за день
                                <select class="rate-select">
                                    <?php foreach (rate_fraction_options() as $code => $label): ?>
                                        <option value="<?= e($code) ?>"><?= e($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <button type="button" class="btn btn-primary" data-rate-confirm>Подтвердить</button>
                            <button type="button" class="btn" data-rate-cancel>Назад</button>
                        </div>
                        <?php endif; ?>
                    </form>
                <?php endif; ?>
                <?php if (!$isOwn && $m['report_date'] === date('Y-m-d')): ?>
                    <form method="post" action="max_report_move_date.php" class="inline-form-row"
                          onsubmit="return confirm('Перенести это сообщение на вчера? Отменить перенос будет нельзя.');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="report_id" value="<?= (int) $m['id'] ?>">
                        <input type="hidden" name="return_to" value="<?= e($returnParam) ?>">
                        <button type="submit" class="btn">Это за вчера — перенести</button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    <?php elseif (!$dayRecord || !$dayRecord['summary']): ?>
        <p class="empty-cell">За этот день ничего не отмечено: ни своего отчёта, ни сообщений из MAX.</p>
    <?php endif; ?>
</div>

<?php if ($dayTasks || $dayTaskEvents): ?>
<div class="form-card">
    <?php if ($dayTasks): ?>
        <h3>Задачи на этот день</h3>
        <?php foreach ($dayTasks as $t): ?>
            <div class="task-card <?= task_is_overdue($t) ? 'task-card-overdue' : '' ?>">
                <a class="task-card-link" href="task_view.php?id=<?= (int) $t['id'] ?>">
                    <div class="task-card-title">#<?= (int) $t['id'] ?> <?= e($t['title']) ?></div>
                    <div class="task-card-meta">
                        <span class="badge <?= priority_class($t['priority']) ?>"><?= priority_label($t['priority']) ?></span>
                        <span class="badge" style="<?= e(task_status_style($t['status'])) ?>"><?= task_status_label($t['status']) ?></span>
                    </div>
                    <div class="task-card-due <?= task_is_overdue($t) ? 'overdue-text' : '' ?>">
                        срок: <?= fmt_date($t['due_date']) ?><?= task_is_overdue($t) ? ' ⚠ просрочено' : '' ?>
                    </div>
                </a>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>

    <?php if ($dayTaskEvents): ?>
        <h3>Что произошло по задачам в этот день</h3>
        <ul class="history-list">
            <?php foreach ($dayTaskEvents as $ev): ?>
                <li>
                    <div class="history-meta">
                        <a href="task_view.php?id=<?= (int) $ev['task_id'] ?>">#<?= (int) $ev['task_id'] ?> <?= e($ev['title']) ?></a>
                        · <?= fmt_datetime($ev['created_at']) ?>
                        <?php if ($ev['old_status'] !== $ev['new_status']): ?>
                            · <?= task_status_label($ev['old_status'] ?? '') ?> → <span class="badge" style="<?= e(task_status_style($ev['new_status'])) ?>"><?= task_status_label($ev['new_status']) ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if ($ev['comment']): ?><div class="history-comment"><?= nl2br(e($ev['comment'])) ?></div><?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if (has_full_access()): ?>
    <h2>История изменений</h2>
    <?php if (!$changeLog): ?>
        <p class="hint">Пока не менялось — либо изменений не было, либо ещё не применена миграция
            <code>archive/db-2026-10-06/migration_daily_report_log.sql</code>.</p>
    <?php else: ?>
        <div class="table-wrap">
        <table class="data-table">
            <thead><tr><th>Когда</th><th>Кто</th><th>Доля ставки</th><th>Проверка</th><th>Комментарий</th></tr></thead>
            <tbody>
            <?php foreach ($changeLog as $l): ?>
                <tr>
                    <td><?= fmt_datetime($l['created_at']) ?></td>
                    <td><?= e($l['changed_by_name']) ?></td>
                    <td>
                        <?php if ($l['new_rate_fraction']): ?>
                            <?= e(rate_fraction_label($l['old_rate_fraction'] ?? '—')) ?> → <b><?= e(rate_fraction_label($l['new_rate_fraction'])) ?></b>
                        <?php else: ?>—<?php endif; ?>
                    </td>
                    <td>
                        <?php if ($l['new_review_status']): ?>
                            <?= $l['old_review_status'] ? e(daily_report_review_label($l['old_review_status'])) : '—' ?> → <b><?= e(daily_report_review_label($l['new_review_status'])) ?></b>
                        <?php else: ?>—<?php endif; ?>
                    </td>
                    <td class="report-summary-cell"><?= $l['comment'] ? nl2br(e($l['comment'])) : '—' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
