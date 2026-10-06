<?php
/**
 * Все отчёты одного сотрудника списком — открывается кликом по имени
 * в табеле (timesheet.php). В отличие от дня (daily_report_view.php),
 * здесь видна вся история и быстрый итог по дням/доле ставки за период.
 */
require __DIR__ . '/includes/bootstrap.php';

$user = require_login();
if (!in_array($user['role'], ['admin', 'operations', 'mechanic'], true)) {
    http_response_code(403);
    die('Доступ запрещён.');
}

$targetUserId = (int) ($_GET['user_id'] ?? 0);
if (!$targetUserId) {
    flash('error', 'Некорректный запрос.');
    redirect('timesheet.php');
}

$targetStmt = db()->prepare('SELECT * FROM users WHERE id = ?');
$targetStmt->execute([$targetUserId]);
$target = $targetStmt->fetch();
if (!$target) {
    flash('error', 'Сотрудник не найден.');
    redirect('timesheet.php');
}

$dateFrom = $_GET['from'] ?? date('Y-01-01');
$dateTo = $_GET['to'] ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
    $dateFrom = date('Y-01-01');
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    $dateTo = date('Y-m-d');
}

$reportsStmt = db()->prepare(
    'SELECT * FROM daily_reports WHERE user_id = ? AND report_date BETWEEN ? AND ? ORDER BY report_date DESC'
);
$reportsStmt->execute([$targetUserId, $dateFrom, $dateTo]);
$reports = $reportsStmt->fetchAll();

$presentDays = 0;
$payableDays = 0.0;
foreach ($reports as $r) {
    if ($r['is_present']) {
        $presentDays++;
        $payableDays += rate_fraction_value($r['rate_fraction'] ?? 'full');
    }
}
$payableLabel = fmt_days($payableDays);

require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
    <h1><?= e($target['full_name']) ?> — все отчёты</h1>
    <a href="timesheet.php" class="btn-link">← К табелю</a>
</div>

<p class="hint">Объект(ы): <?= e(user_objects_label($targetUserId)) ?></p>

<form method="get" class="filter-bar">
    <input type="hidden" name="user_id" value="<?= (int) $targetUserId ?>">
    <label class="hint">С <input type="date" name="from" value="<?= e($dateFrom) ?>"></label>
    <label class="hint">По <input type="date" name="to" value="<?= e($dateTo) ?>"></label>
    <button type="submit" class="btn">Применить</button>
</form>

<div class="stat-row">
    <div class="stat-tile"><div class="stat-num"><?= count($reports) ?></div><div class="stat-label">Отчётов за период</div></div>
    <div class="stat-tile"><div class="stat-num"><?= $presentDays ?></div><div class="stat-label">Дней на работе</div></div>
    <div class="stat-tile"><div class="stat-num"><?= e($payableLabel) ?></div><div class="stat-label">Дней к оплате</div></div>
</div>

<div class="table-wrap">
<table class="data-table">
    <thead><tr><th>Дата</th><th>Присутствие</th><th>Доля ставки</th><th>Проверка</th><th>Отчёт</th></tr></thead>
    <tbody>
    <?php if (!$reports): ?>
        <tr><td colspan="5" class="empty-cell">За этот период отчётов нет.</td></tr>
    <?php endif; ?>
    <?php foreach ($reports as $r): ?>
        <tr data-href="daily_report_view.php?user_id=<?= (int) $targetUserId ?>&date=<?= e($r['report_date']) ?>">
            <td><a href="daily_report_view.php?user_id=<?= (int) $targetUserId ?>&date=<?= e($r['report_date']) ?>"><?= fmt_date($r['report_date']) ?></a></td>
            <td><span class="badge <?= $r['is_present'] ? 'badge-verified' : 'badge-rejected' ?>"><?= $r['is_present'] ? 'Был' : 'Не был' ?></span></td>
            <td><?= $r['is_present'] ? e(rate_fraction_label($r['rate_fraction'] ?? 'full')) : '—' ?></td>
            <td><span class="badge <?= daily_report_review_class($r['review_status'] ?? 'pending') ?>"><?= e(daily_report_review_label($r['review_status'] ?? 'pending')) ?></span></td>
            <td class="report-summary-cell"><?= $r['summary'] ? nl2br(e($r['summary'])) : '—' ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
