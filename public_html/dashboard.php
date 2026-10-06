<?php
require __DIR__ . '/includes/bootstrap.php';
$user = require_admin();

$pdo = db();

$activeTasks = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE " . sql_not_final())->fetchColumn();
$overdueCount = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE due_date IS NOT NULL AND due_date < CURDATE() AND " . sql_not_final())->fetchColumn();
$newUnassigned = (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE status = " . $pdo->quote(task_status_initial()) . " AND assignee_id IS NULL")->fetchColumn();

// Просроченные задачи (все)
// task_equipment появляется миграцией archive/db-2026-10-07/migration_task_equipment.sql —
// до её применения на хостинге страница не должна падать, просто без списка техники в карточке.
try {
    $overdueStmt = $pdo->query(
        "SELECT t.*, u.full_name AS assignee_name,
                (SELECT GROUP_CONCAT(ee.inventory_number SEPARATOR ', ')
                   FROM task_equipment te JOIN equipment ee ON ee.id = te.equipment_id
                  WHERE te.task_id = t.id) AS equipment_names
         FROM tasks t
         LEFT JOIN users u ON u.id = t.assignee_id
         WHERE t.due_date IS NOT NULL AND t.due_date < CURDATE() AND " . sql_not_final('t') . "
         ORDER BY t.due_date ASC"
    );
    $overdueTasks = $overdueStmt->fetchAll();
} catch (PDOException $ex) {
    $overdueStmt = $pdo->query(
        "SELECT t.*, u.full_name AS assignee_name
         FROM tasks t
         LEFT JOIN users u ON u.id = t.assignee_id
         WHERE t.due_date IS NOT NULL AND t.due_date < CURDATE() AND " . sql_not_final('t') . "
         ORDER BY t.due_date ASC"
    );
    $overdueTasks = $overdueStmt->fetchAll();
}

// Техника на ремонте
$repairStmt = $pdo->query("SELECT * FROM equipment WHERE is_active=1 AND status='repair' ORDER BY name");
$repairList = $repairStmt->fetchAll();

// Новые задачи, ожидающие реакции механика (новые или возвращённые)
try {
    $pendingStmt = $pdo->query(
        "SELECT t.*, u.full_name AS assignee_name,
                (SELECT GROUP_CONCAT(ee.inventory_number SEPARATOR ', ')
                   FROM task_equipment te JOIN equipment ee ON ee.id = te.equipment_id
                  WHERE te.task_id = t.id) AS equipment_names
         FROM tasks t
         LEFT JOIN users u ON u.id = t.assignee_id
         WHERE t.assignee_id IS NULL AND " . sql_not_final('t') . "
         ORDER BY t.created_at DESC"
    );
    $pendingTasks = $pendingStmt->fetchAll();
} catch (PDOException $ex) {
    $pendingStmt = $pdo->query(
        "SELECT t.*, u.full_name AS assignee_name
         FROM tasks t
         LEFT JOIN users u ON u.id = t.assignee_id
         WHERE t.assignee_id IS NULL AND " . sql_not_final('t') . "
         ORDER BY t.created_at DESC"
    );
    $pendingTasks = $pendingStmt->fetchAll();
}

require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
    <h1>Дашборд</h1>
    <a href="tasks.php" class="btn-link">Все задачи →</a>
</div>

<div class="stat-row">
    <a class="stat-tile stat-tile-link" href="tasks.php">
        <div class="stat-num"><?= $activeTasks ?></div><div class="stat-label">Активных задач</div>
    </a>
    <a class="stat-tile stat-tile-link <?= $overdueCount > 0 ? 'stat-danger' : '' ?>" href="tasks.php?overdue=1">
        <div class="stat-num"><?= $overdueCount ?></div><div class="stat-label">Просрочено</div>
    </a>
    <a class="stat-tile stat-tile-link <?= $newUnassigned > 0 ? 'stat-warn' : '' ?>" href="tasks.php?unassigned=1">
        <div class="stat-num"><?= $newUnassigned ?></div><div class="stat-label">Без исполнителя</div>
    </a>
</div>

<?php if ($overdueTasks): ?>
<h2>Просроченные задачи</h2>
<div class="table-wrap">
<table class="data-table">
    <thead><tr><th>№</th><th>Задача</th><th>Техника</th><th>Исполнитель</th><th>Срок</th><th>Статус</th></tr></thead>
    <tbody>
    <?php foreach ($overdueTasks as $t): ?>
        <tr class="row-overdue" data-href="task_view.php?id=<?= (int) $t['id'] ?>">
            <td>#<?= (int) $t['id'] ?></td>
            <td><a href="task_view.php?id=<?= (int) $t['id'] ?>"><?= e($t['title']) ?></a></td>
            <td><?= e($t['equipment_names'] ?? '—') ?></td>
            <td><?= e($t['assignee_name'] ?? 'не назначен') ?></td>
            <td class="overdue-text"><?= fmt_date($t['due_date']) ?></td>
            <td><span class="badge" style="<?= e(task_status_style($t['status'])) ?>"><?= task_status_label($t['status']) ?></span></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>

<?php if ($pendingTasks): ?>
<h2>Ожидают реакции механика (новые / возвращённые)</h2>
<div class="table-wrap">
<table class="data-table">
    <thead><tr><th>№</th><th>Задача</th><th>Техника</th><th>Исполнитель</th><th>Статус</th><th>Создана</th></tr></thead>
    <tbody>
    <?php foreach ($pendingTasks as $t): ?>
        <tr data-href="task_view.php?id=<?= (int) $t['id'] ?>">
            <td>#<?= (int) $t['id'] ?></td>
            <td><a href="task_view.php?id=<?= (int) $t['id'] ?>"><?= e($t['title']) ?></a></td>
            <td><?= e($t['equipment_names'] ?? '—') ?></td>
            <td><?= e($t['assignee_name'] ?? 'не назначен') ?></td>
            <td><span class="badge" style="<?= e(task_status_style($t['status'])) ?>"><?= task_status_label($t['status']) ?></span></td>
            <td><?= fmt_datetime($t['created_at']) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>

<?php if ($repairList): ?>
<h2>Техника на ремонте</h2>
<div class="table-wrap">
<table class="data-table">
    <thead><tr><th>Инв. №</th><th>Наименование</th><th>Локация</th></tr></thead>
    <tbody>
    <?php foreach ($repairList as $eq): ?>
        <tr data-href="equipment_view.php?id=<?= (int) $eq['id'] ?>">
            <td><?= e($eq['inventory_number']) ?></td>
            <td><a href="equipment_view.php?id=<?= (int) $eq['id'] ?>"><?= e($eq['name']) ?></a></td>
            <td><?= e($eq['location'] ?? '—') ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
