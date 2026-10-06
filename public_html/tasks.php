<?php
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();

if ($user['role'] === 'manager') {
    redirect('equipment.php');
}

$isAdmin = has_full_access();

$assigneeFilter  = $isAdmin ? ($_GET['assignee_id'] ?? '') : (string) $user['id'];
$objectFilter    = (int) ($_GET['object_id'] ?? 0);
$equipmentFilter = trim($_GET['equipment'] ?? '');
$showClosed      = isset($_GET['show_closed']);
$overdueOnly     = isset($_GET['overdue']);
$unassignedOnly  = $isAdmin && isset($_GET['unassigned']);
$view            = ($_GET['view'] ?? 'board') === 'list' ? 'list' : 'board';

$sql = "SELECT t.*,
        u1.full_name AS assignee_name, u2.full_name AS creator_name,
        o.name AS object_name,
        (SELECT COUNT(*) FROM task_photos p WHERE p.task_id = t.id) AS photo_count,
        (SELECT GROUP_CONCAT(uu.full_name ORDER BY uu.full_name SEPARATOR ', ')
           FROM task_assignees ta JOIN users uu ON uu.id = ta.user_id
          WHERE ta.task_id = t.id) AS fitters,
        (SELECT GROUP_CONCAT(ee.inventory_number SEPARATOR ', ')
           FROM task_equipment te JOIN equipment ee ON ee.id = te.equipment_id
          WHERE te.task_id = t.id) AS equipment_names
        FROM tasks t
        LEFT JOIN users u1 ON u1.id = t.assignee_id
        LEFT JOIN users u2 ON u2.id = t.created_by
        LEFT JOIN objects o ON o.id = t.object_id
        WHERE 1=1";
$params = [];

if ($unassignedOnly) {
    $sql .= ' AND t.assignee_id IS NULL';
} elseif ($assigneeFilter !== '') {
    $sql .= ' AND t.assignee_id = ?';
    $params[] = (int) $assigneeFilter;
}

if ($overdueOnly) {
    $sql .= ' AND t.due_date IS NOT NULL AND t.due_date < CURDATE()';
}

if ($objectFilter) {
    $sql .= ' AND t.object_id = ?';
    $params[] = $objectFilter;
}

if ($equipmentFilter !== '') {
    $sql .= ' AND EXISTS (SELECT 1 FROM task_equipment te JOIN equipment ee ON ee.id = te.equipment_id
                            WHERE te.task_id = t.id AND (ee.name LIKE ? OR ee.inventory_number LIKE ?))';
    $like = '%' . $equipmentFilter . '%';
    $params[] = $like;
    $params[] = $like;
}

if (!$showClosed) {
    $sql .= ' AND ' . sql_not_final('t');
}

$sql .= ' ORDER BY FIELD(t.priority,\'urgent\',\'high\',\'normal\',\'low\'), t.due_date IS NULL, t.due_date ASC, t.created_at DESC';

// task_equipment появляется миграцией archive/db-2026-10-07/migration_task_equipment.sql —
// до её применения страница не должна падать, просто без мультивыбора техники (как раньше).
try {
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $allTasks = $stmt->fetchAll();
} catch (PDOException $ex) {
    $legacySql = "SELECT t.*, e.inventory_number AS equipment_names,
            u1.full_name AS assignee_name, u2.full_name AS creator_name,
            o.name AS object_name,
            (SELECT COUNT(*) FROM task_photos p WHERE p.task_id = t.id) AS photo_count,
            (SELECT GROUP_CONCAT(uu.full_name ORDER BY uu.full_name SEPARATOR ', ')
               FROM task_assignees ta JOIN users uu ON uu.id = ta.user_id
              WHERE ta.task_id = t.id) AS fitters
            FROM tasks t
            LEFT JOIN equipment e ON e.id = t.equipment_id
            LEFT JOIN users u1 ON u1.id = t.assignee_id
            LEFT JOIN users u2 ON u2.id = t.created_by
            LEFT JOIN objects o ON o.id = t.object_id
            WHERE 1=1";
    $legacyParams = [];
    if ($unassignedOnly) {
        $legacySql .= ' AND t.assignee_id IS NULL';
    } elseif ($assigneeFilter !== '') {
        $legacySql .= ' AND t.assignee_id = ?';
        $legacyParams[] = (int) $assigneeFilter;
    }
    if ($overdueOnly) {
        $legacySql .= ' AND t.due_date IS NOT NULL AND t.due_date < CURDATE()';
    }
    if ($objectFilter) {
        $legacySql .= ' AND t.object_id = ?';
        $legacyParams[] = $objectFilter;
    }
    if ($equipmentFilter !== '') {
        $legacySql .= ' AND (e.name LIKE ? OR e.inventory_number LIKE ?)';
        $like = '%' . $equipmentFilter . '%';
        $legacyParams[] = $like;
        $legacyParams[] = $like;
    }
    if (!$showClosed) {
        $legacySql .= ' AND ' . sql_not_final('t');
    }
    $legacySql .= ' ORDER BY FIELD(t.priority,\'urgent\',\'high\',\'normal\',\'low\'), t.due_date IS NULL, t.due_date ASC, t.created_at DESC';
    $stmt = db()->prepare($legacySql);
    $stmt->execute($legacyParams);
    $allTasks = $stmt->fetchAll();
}

// Колонки строятся из справочника статусов
$statuses = task_statuses_all();
$columns = [];
foreach ($statuses as $code => $row) {
    if (!$showClosed && $row['is_final']) {
        continue;
    }
    $columns[$code] = [];
}

// Статусы, которых нет в справочнике (например отключённые), не теряем
foreach ($allTasks as $t) {
    if (!isset($columns[$t['status']])) {
        $columns[$t['status']] = [];
    }
    $columns[$t['status']][] = $t;
}

$allowedStatuses = statuses_allowed_for_role($user['role']);

$mechanicsForFilter = $isAdmin ? users_of_role('mechanic') : [];
$objectsForFilter = objects_list(true);

$viewParams = $_GET;
unset($viewParams['view']);
$boardUrl = 'tasks.php?' . http_build_query(array_merge($viewParams, ['view' => 'board']));
$listUrl  = 'tasks.php?' . http_build_query(array_merge($viewParams, ['view' => 'list']));

require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
    <h1><?= $isAdmin ? 'Задачи' : 'Мои задачи' ?></h1>
    <div class="page-head-actions">
        <div class="view-toggle">
            <a href="<?= e($boardUrl) ?>" class="view-toggle-btn <?= $view === 'board' ? 'active' : '' ?>">Канбан</a>
            <a href="<?= e($listUrl) ?>" class="view-toggle-btn <?= $view === 'list' ? 'active' : '' ?>">Список</a>
        </div>
        <?php if ($isAdmin || is_mechanic()): ?>
            <a href="task_create.php" class="btn btn-primary">+ Новая задача</a>
        <?php endif; ?>
    </div>
</div>

<form method="get" class="filter-bar">
    <input type="hidden" name="view" value="<?= e($view) ?>">
    <?php if ($isAdmin): ?>
        <select name="assignee_id">
            <option value="">Все механики</option>
            <?php foreach ($mechanicsForFilter as $m): ?>
                <option value="<?= (int) $m['id'] ?>" <?= (string) $assigneeFilter === (string) $m['id'] ? 'selected' : '' ?>><?= e($m['full_name']) ?></option>
            <?php endforeach; ?>
        </select>
    <?php endif; ?>
    <select name="object_id">
        <option value="">Все объекты</option>
        <?php foreach ($objectsForFilter as $o): ?>
            <option value="<?= (int) $o['id'] ?>" <?= $objectFilter === (int) $o['id'] ? 'selected' : '' ?>><?= e($o['name']) ?></option>
        <?php endforeach; ?>
    </select>
    <span class="search-box">
        <svg class="search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><line x1="21" y1="21" x2="16.5" y2="16.5"/></svg>
        <input type="text" name="equipment" placeholder="Поиск по технике" value="<?= e($equipmentFilter) ?>">
    </span>
    <label class="checkbox-label"><input type="checkbox" name="overdue" value="1" <?= $overdueOnly ? 'checked' : '' ?> onchange="this.form.submit()"> только просроченные</label>
    <?php if ($isAdmin): ?>
        <label class="checkbox-label"><input type="checkbox" name="unassigned" value="1" <?= $unassignedOnly ? 'checked' : '' ?> onchange="this.form.submit()"> без исполнителя</label>
    <?php endif; ?>
    <label class="checkbox-label"><input type="checkbox" name="show_closed" value="1" <?= $showClosed ? 'checked' : '' ?> onchange="this.form.submit()"> показать закрытые</label>
    <button type="submit" class="btn">Применить</button>
</form>

<?php if ($view === 'list'): ?>
<div class="table-wrap">
<table class="data-table">
    <thead>
        <tr><th>№</th><th>Задача</th><th>Техника</th><th>Объект</th><?php if ($isAdmin): ?><th>Исполнитель</th><?php endif; ?><th>Слесари</th><th>Приоритет</th><th>Статус</th><th>Срок</th></tr>
    </thead>
    <tbody>
    <?php if (!$allTasks): ?>
        <tr><td colspan="<?= $isAdmin ? 9 : 8 ?>" class="empty-cell">Задач не найдено.</td></tr>
    <?php endif; ?>
    <?php foreach ($allTasks as $t): ?>
        <tr class="<?= task_is_overdue($t) ? 'row-overdue' : '' ?>" data-href="task_view.php?id=<?= (int) $t['id'] ?>">
            <td>#<?= (int) $t['id'] ?></td>
            <td><a href="task_view.php?id=<?= (int) $t['id'] ?>"><?= e($t['title']) ?></a></td>
            <td><?= e($t['equipment_names'] ?? '—') ?></td>
            <td><?= e($t['object_name'] ?? '—') ?></td>
            <?php if ($isAdmin): ?><td><?= e($t['assignee_name'] ?? 'не назначен') ?></td><?php endif; ?>
            <td><?= e($t['fitters'] ?? '—') ?></td>
            <td><span class="badge <?= priority_class($t['priority']) ?>"><?= priority_label($t['priority']) ?></span></td>
            <td><span class="badge" style="<?= e(task_status_style($t['status'])) ?>"><?= task_status_label($t['status']) ?></span></td>
            <td class="<?= task_is_overdue($t) ? 'overdue-text' : '' ?>"><?= $t['due_date'] ? fmt_date($t['due_date']) : '—' ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php else: ?>

<p class="hint kanban-hint">Карточку можно перетащить в другую колонку — мышью или пальцем. Доступны только те колонки, в которые вам разрешено переводить задачи.</p>

<div class="kanban" id="kanbanBoard" data-csrf="<?= e(csrf_token()) ?>">
    <?php foreach ($columns as $statusKey => $tasksInCol):
        $statusRow = task_status_get($statusKey);
        $canDrop = isset($allowedStatuses[$statusKey]);
    ?>
    <div class="kanban-col <?= $canDrop ? 'kanban-col-droppable' : 'kanban-col-locked' ?>" data-status="<?= e($statusKey) ?>">
        <div class="kanban-col-head" style="<?= $statusRow ? 'border-bottom:3px solid ' . e($statusRow['color_text']) . ';' : '' ?>">
            <span><?= e($statusRow['name'] ?? $statusKey) ?></span>
            <span class="count"><?= count($tasksInCol) ?></span>
        </div>
        <div class="kanban-col-body">
            <?php if (!$tasksInCol): ?>
                <div class="kanban-empty">пусто</div>
            <?php endif; ?>
            <?php foreach ($tasksInCol as $t): ?>
                <div class="task-card <?= task_is_overdue($t) ? 'task-card-overdue' : '' ?>" data-task-id="<?= (int) $t['id'] ?>" draggable="false">
                    <a class="task-card-link" href="task_view.php?id=<?= (int) $t['id'] ?>">
                        <div class="task-card-title">#<?= (int) $t['id'] ?> <?= e($t['title']) ?></div>
                        <?php if ($t['equipment_names']): ?>
                        <div class="task-card-eq"><?= e($t['equipment_names']) ?></div>
                        <?php endif; ?>
                        <?php if ($t['object_name']): ?>
                            <div class="task-card-object"><?= e($t['object_name']) ?></div>
                        <?php endif; ?>
                        <div class="task-card-meta">
                            <span class="badge <?= priority_class($t['priority']) ?>"><?= priority_label($t['priority']) ?></span>
                            <?php if ($isAdmin): ?><span class="assignee"><?= e($t['assignee_name'] ?? 'не назначен') ?></span><?php endif; ?>
                        </div>
                        <?php if ($t['fitters']): ?>
                            <div class="task-card-fitters">Слесари: <?= e($t['fitters']) ?></div>
                        <?php endif; ?>
                        <?php if ($t['due_date']): ?>
                            <div class="task-card-due <?= task_is_overdue($t) ? 'overdue-text' : '' ?>">
                                срок: <?= fmt_date($t['due_date']) ?><?= task_is_overdue($t) ? ' ⚠ просрочено' : '' ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($t['photo_count'] > 0): ?><div class="task-card-photos">📷 <?= (int) $t['photo_count'] ?></div><?php endif; ?>
                    </a>
                    <?php if ($allowedStatuses): ?>
                    <div class="task-card-move">
                        <label class="visually-hidden" for="move-<?= (int) $t['id'] ?>">Перенести задачу</label>
                        <select class="task-move-select" id="move-<?= (int) $t['id'] ?>" data-task-id="<?= (int) $t['id'] ?>">
                            <option value="">перенести в…</option>
                            <?php foreach ($allowedStatuses as $code => $row): ?>
                                <?php if ($code === $t['status']) continue; ?>
                                <option value="<?= e($code) ?>"><?= e($row['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
