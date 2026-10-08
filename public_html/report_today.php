<?php
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();

if ($user['role'] === 'manager') {
    redirect('equipment.php');
}

$pdo = db();

$today = date('Y-m-d');
$reportDate = $_GET['date'] ?? $today;
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $reportDate)) {
    $reportDate = $today;
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $postDate = $_POST['report_date'] ?? $today;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $postDate)) {
        $postDate = $today;
    }
    if ($postDate > $today) {
        $errors[] = 'Нельзя отправить отчёт за будущую дату.';
    }

    $isPresent = isset($_POST['is_present']) ? 1 : 0;
    $summary = trim($_POST['summary'] ?? '');

    if ($isPresent && $summary === '') {
        $errors[] = 'Опишите, что было сделано за день.';
    }

    if (!$errors) {
        $stmt = $pdo->prepare(
            'INSERT INTO daily_reports (user_id, report_date, is_present, summary)
             VALUES (?,?,?,?)
             ON DUPLICATE KEY UPDATE is_present = VALUES(is_present), summary = VALUES(summary), updated_at = CURRENT_TIMESTAMP'
        );
        $stmt->execute([$user['id'], $postDate, $isPresent, $summary ?: null]);
        flash('success', 'Отчёт за ' . fmt_date($postDate) . ' сохранён.');
        redirect('report_today.php?date=' . urlencode($postDate));
    }
    $reportDate = $postDate;
}

$stmt = $pdo->prepare('SELECT * FROM daily_reports WHERE user_id = ? AND report_date = ?');
$stmt->execute([$user['id'], $reportDate]);
$current = $stmt->fetch();

$currentIsPresent = $current ? (bool) $current['is_present'] : true;
$currentSummary = $current['summary'] ?? '';

$historyStmt = $pdo->prepare(
    'SELECT * FROM daily_reports WHERE user_id = ? ORDER BY report_date DESC LIMIT 30'
);
$historyStmt->execute([$user['id']]);
$history = $historyStmt->fetchAll();

$canReview = in_array($user['role'], ['admin', 'operations', 'mechanic'], true);
$pendingMaxReports = [];
$pendingSiteReports = [];
if ($canReview) {
    $pendingMaxStmt = $pdo->prepare(
        "SELECT mr.*, u.full_name, u.role AS author_role
           FROM max_reports mr
           JOIN users u ON u.id = mr.user_id
          WHERE mr.review_status = 'pending' AND mr.user_id != ?
          ORDER BY mr.created_at ASC"
    );
    $pendingMaxStmt->execute([$user['id']]);
    $pendingMaxReports = $pendingMaxStmt->fetchAll();

    $pendingSiteStmt = $pdo->prepare(
        "SELECT dr.*, u.full_name, u.role AS author_role
           FROM daily_reports dr
           JOIN users u ON u.id = dr.user_id
          WHERE dr.review_status = 'pending' AND dr.user_id != ? AND dr.summary IS NOT NULL AND dr.summary != ''
          ORDER BY dr.report_date DESC, dr.updated_at DESC"
    );
    $pendingSiteStmt->execute([$user['id']]);
    $pendingSiteReports = $pendingSiteStmt->fetchAll();
}

// Доля ставки — одна на день, а сообщение из MAX и отчёт с сайта у одного
// и того же человека за один день могут оба ждать проверки. Как и на
// карточке дня, спрашиваем долю ровно один раз на пару (сотрудник, дата),
// не на каждую форму.
$rateAskedFor = [];

require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
    <h1>Мой отчёт</h1>
</div>

<?php foreach ($errors as $err): ?>
    <div class="flash flash-error"><?= e($err) ?></div>
<?php endforeach; ?>

<?php if ($canReview): ?>
<h2>Сообщения из чата MAX на проверке<?= $pendingMaxReports ? ' <span class="count-pill">' . count($pendingMaxReports) . '</span>' : '' ?></h2>
<?php if (!$pendingMaxReports): ?>
    <p class="empty-cell">Непроверенных сообщений нет.</p>
<?php else: ?>
    <div class="table-wrap">
    <?php foreach ($pendingMaxReports as $r): $files = max_report_files((int) $r['id']); ?>
        <div class="form-card">
            <div class="mechanic-card-head">
                <strong><?= e($r['full_name']) ?></strong>
                <span class="hint"><?= e(role_label($r['author_role'])) ?> · <?= fmt_datetime($r['created_at']) ?></span>
            </div>
            <p class="report-summary-cell"><?= nl2br(e($r['text'])) ?></p>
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
            <?php if (has_full_access()): ?>
                <form method="post" action="max_report_review.php" class="review-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="report_id" value="<?= (int) $r['id'] ?>">
                    <input type="hidden" name="verdict" value="">
                    <input type="hidden" name="rate_fraction" value="">
                    <div class="inline-form-row review-step-main">
                        <input type="text" name="comment" placeholder="Комментарий (нужен при «не принято»/«частично»)" style="flex:1;min-width:220px;">
                        <button type="button" class="btn btn-success" data-verdict="approved">Принято</button>
                        <button type="button" class="btn btn-warn" data-verdict="partial">Частично</button>
                        <button type="button" class="btn btn-danger" data-verdict="rejected">Не принято</button>
                    </div>
                    <?php $rateKey = $r['user_id'] . ':' . $r['report_date']; ?>
                    <?php if (empty($rateAskedFor[$rateKey])): $rateAskedFor[$rateKey] = true; ?>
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
            <?php else: ?>
                <form method="post" action="max_report_review.php" class="inline-form-row">
                    <?= csrf_field() ?>
                    <input type="hidden" name="report_id" value="<?= (int) $r['id'] ?>">
                    <input type="text" name="comment" placeholder="Комментарий (нужен при «не принято»/«частично»)" style="flex:1;min-width:220px;">
                    <button type="submit" name="verdict" value="approved" class="btn btn-success">Принято</button>
                    <button type="submit" name="verdict" value="partial" class="btn btn-warn">Частично</button>
                    <button type="submit" name="verdict" value="rejected" class="btn btn-danger">Не принято</button>
                </form>
            <?php endif; ?>
            <?php if ($r['report_date'] === date('Y-m-d')): ?>
                <form method="post" action="max_report_move_date.php" class="inline-form-row"
                      onsubmit="return confirm('Перенести это сообщение на вчера? Отменить перенос будет нельзя.');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="report_id" value="<?= (int) $r['id'] ?>">
                    <button type="submit" class="btn">Это за вчера — перенести</button>
                </form>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if ($pendingSiteReports): ?>
<h2>Отчёты, внесённые на сайте <span class="count-pill"><?= count($pendingSiteReports) ?></span></h2>
    <div class="table-wrap">
    <?php foreach ($pendingSiteReports as $r): ?>
        <div class="form-card">
            <div class="mechanic-card-head">
                <strong><?= e($r['full_name']) ?></strong>
                <span class="hint"><?= e(role_label($r['author_role'])) ?> · <?= fmt_date($r['report_date']) ?></span>
            </div>
            <p class="report-summary-cell"><?= nl2br(e($r['summary'])) ?></p>
            <?php if (has_full_access()): ?>
                <form method="post" action="daily_report_review.php" class="review-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="report_id" value="<?= (int) $r['id'] ?>">
                    <input type="hidden" name="verdict" value="">
                    <input type="hidden" name="rate_fraction" value="">
                    <div class="inline-form-row review-step-main">
                        <input type="text" name="comment" placeholder="Комментарий (нужен при «не принято»/«частично»)" style="flex:1;min-width:220px;">
                        <button type="button" class="btn btn-success" data-verdict="approved">Принято</button>
                        <button type="button" class="btn btn-warn" data-verdict="partial">Частично</button>
                        <button type="button" class="btn btn-danger" data-verdict="rejected">Не принято</button>
                    </div>
                    <?php $rateKey = $r['user_id'] . ':' . $r['report_date']; ?>
                    <?php if (empty($rateAskedFor[$rateKey])): $rateAskedFor[$rateKey] = true; ?>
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
            <?php else: ?>
                <form method="post" action="daily_report_review.php" class="inline-form-row">
                    <?= csrf_field() ?>
                    <input type="hidden" name="report_id" value="<?= (int) $r['id'] ?>">
                    <input type="text" name="comment" placeholder="Комментарий (нужен при «не принято»/«частично»)" style="flex:1;min-width:220px;">
                    <button type="submit" name="verdict" value="approved" class="btn btn-success">Принято</button>
                    <button type="submit" name="verdict" value="partial" class="btn btn-warn">Частично</button>
                    <button type="submit" name="verdict" value="rejected" class="btn btn-danger">Не принято</button>
                </form>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php endif; ?>

<form method="post" class="form-card">
    <?= csrf_field() ?>
    <div class="form-row">
        <label>Дата
            <input type="date" name="report_date" max="<?= e($today) ?>" value="<?= e($reportDate) ?>" onchange="location='report_today.php?date='+this.value">
        </label>
    </div>
    <label class="checkbox-label"><input type="checkbox" name="is_present" value="1" <?= $currentIsPresent ? 'checked' : '' ?>> был(а) на работе в этот день</label>
    <label>Что сделано за день
        <textarea name="summary" rows="4" placeholder="Опишите выполненные работы"><?= e($currentSummary) ?></textarea>
    </label>
    <button type="submit" class="btn btn-primary"><?= $current ? 'Сохранить изменения' : 'Отправить отчёт' ?></button>
</form>

<h2>История моих отчётов</h2>
<div class="table-wrap">
<table class="data-table">
    <thead><tr><th>Дата</th><th>Присутствие</th><th>Отчёт</th><th>Проверка</th></tr></thead>
    <tbody>
    <?php if (!$history): ?>
        <tr><td colspan="4" class="empty-cell">Отчётов пока нет.</td></tr>
    <?php endif; ?>
    <?php foreach ($history as $h): ?>
        <tr>
            <td><a href="report_today.php?date=<?= e($h['report_date']) ?>"><?= fmt_date($h['report_date']) ?></a></td>
            <td><span class="badge <?= $h['is_present'] ? 'badge-verified' : 'badge-rejected' ?>"><?= $h['is_present'] ? 'Был' : 'Не был' ?></span></td>
            <td class="report-summary-cell"><?= $h['summary'] ? nl2br(e($h['summary'])) : '—' ?></td>
            <td>
                <span class="badge <?= daily_report_review_class($h['review_status'] ?? 'pending') ?>"><?= e(daily_report_review_label($h['review_status'] ?? 'pending')) ?></span>
                <?php if (!empty($h['review_comment'])): ?>
                    <div class="hint"><?= nl2br(e($h['review_comment'])) ?></div>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
