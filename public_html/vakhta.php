<?php
/**
 * Вахтовый журнал: у кого какой график (30/15, 40/20, 60/30), кто сейчас
 * на вахте, кто в межвахтовом отдыхе — решение владельца 08.10.2026.
 *
 * Расчёт персональный, по датам (см. vakhta_status() в includes/functions.php).
 * «Кто кого сменяет на объекте» сюда сознательно не входит — отдельная
 * задача, владелец попросил сперва продумать её устройство.
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
if (!has_full_access() && !is_mechanic()) {
    http_response_code(403);
    die('Доступ запрещён.');
}

$rows = db()->query(
    "SELECT * FROM users WHERE role IN ('mechanic','fitter') AND is_active = 1
     ORDER BY FIELD(role,'mechanic','fitter'), full_name"
)->fetchAll();

require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
    <h1>Вахтовый журнал</h1>
</div>
<p class="hint">«В отпуске» здесь — межвахтовый отдых по графику (дни дома между вахтами), не ежегодный отпуск.</p>

<div class="table-wrap">
<table class="data-table">
    <thead>
        <tr>
            <th>ФИО</th>
            <th>Роль</th>
            <th>Объекты</th>
            <th>График</th>
            <th>День цикла</th>
            <th>Статус</th>
            <th>Смена статуса</th>
        </tr>
    </thead>
    <tbody>
    <?php if (!$rows): ?>
        <tr><td colspan="7" class="empty-cell">Механиков и слесарей пока нет.</td></tr>
    <?php endif; ?>
    <?php foreach ($rows as $r): ?>
        <?php $status = vakhta_status($r['vakhta_pattern'] ?? null, $r['vakhta_start'] ?? null); ?>
        <tr data-href="user_edit.php?id=<?= (int) $r['id'] ?>">
            <td><?= e($r['full_name']) ?></td>
            <td><?= e(role_label($r['role'])) ?></td>
            <td><?= e(user_objects_label((int) $r['id'])) ?></td>
            <td><?= !empty($r['vakhta_pattern']) ? e(vakhta_patterns()[$r['vakhta_pattern']] ?? $r['vakhta_pattern']) : '—' ?></td>
            <td><?= $status ? (int) $status['day_in_cycle'] : '—' ?></td>
            <td>
                <?php if (!$status): ?>
                    <span class="hint">график не задан</span>
                <?php else: ?>
                    <span class="badge <?= $status['on_shift'] ? 'badge-verified' : 'badge-progress' ?>">
                        <?= $status['on_shift'] ? 'На вахте' : 'В отпуске' ?>
                    </span>
                <?php endif; ?>
            </td>
            <td><?= $status ? e(fmt_date($status['phase_ends'])) . ' (через ' . (int) $status['days_left'] . ' дн.)' : '—' ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
