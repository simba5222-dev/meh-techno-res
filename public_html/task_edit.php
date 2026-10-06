<?php
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
if (!has_full_access() && !is_mechanic()) {
    http_response_code(403);
    die('Доступ запрещён.');
}

$id = (int) ($_GET['id'] ?? 0);
$stmt = db()->prepare('SELECT * FROM tasks WHERE id = ?');
$stmt->execute([$id]);
$task = $stmt->fetch();

if (!$task) {
    flash('error', 'Задача не найдена.');
    redirect('tasks.php');
}

if (!has_full_access() && (int) $task['assignee_id'] !== (int) $user['id']) {
    http_response_code(403);
    die('Доступ запрещён: эта задача назначена не вам.');
}

$errors = [];
$equipmentIds = array_column(task_equipment($id), 'id');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $title = trim($_POST['title'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $priority = $_POST['priority'] ?? 'normal';
    $dueDate = $_POST['due_date'] ?? '';
    $equipmentIds = array_map('intval', (array) ($_POST['equipment_ids'] ?? []));

    if ($title === '') $errors[] = 'Укажите заголовок задачи.';
    if (!in_array($priority, ['low', 'normal', 'high', 'urgent'], true)) $errors[] = 'Некорректный приоритет.';
    if ($dueDate !== '' && !strtotime($dueDate)) $errors[] = 'Некорректная дата.';

    if (!$errors) {
        $stmt = db()->prepare('UPDATE tasks SET title=?, description=?, priority=?, due_date=? WHERE id=?');
        $stmt->execute([$title, $description ?: null, $priority, $dueDate ?: null, $id]);
        set_task_equipment($id, $equipmentIds);
        flash('success', 'Задача обновлена.');
        redirect('task_view.php?id=' . $id);
    }

    $task['title'] = $title;
    $task['description'] = $description;
    $task['priority'] = $priority;
    $task['due_date'] = $dueDate;
}

$equipmentList = db()->query('SELECT id, name, type, reg_number FROM equipment WHERE is_active = 1 ORDER BY name')->fetchAll();

require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
    <h1>Редактирование задачи #<?= (int) $task['id'] ?></h1>
    <a href="task_view.php?id=<?= (int) $task['id'] ?>" class="btn-link">← К задаче</a>
</div>

<?php foreach ($errors as $err): ?>
    <div class="flash flash-error"><?= e($err) ?></div>
<?php endforeach; ?>

<form method="post" class="form-card">
    <?= csrf_field() ?>
    <label>Техника <span class="hint">(необязательно)</span></label>
    <input type="text" id="equipmentFilter" placeholder="Фильтр по названию или инв. номеру">
    <div class="people-checklist" id="equipmentChecklist">
        <?php foreach ($equipmentList as $eq): ?>
            <?php $eqLabel = $eq['name'] . ($eq['type'] ? ', ' . $eq['type'] : '') . ($eq['reg_number'] ? ', ' . $eq['reg_number'] : ''); ?>
            <label class="checkbox-label" data-filter-text="<?= e(mb_strtolower($eqLabel)) ?>">
                <input type="checkbox" name="equipment_ids[]" value="<?= (int) $eq['id'] ?>" <?= in_array((int) $eq['id'], $equipmentIds, true) ? 'checked' : '' ?>>
                <?= e($eqLabel) ?>
            </label>
        <?php endforeach; ?>
    </div>
    <label>Заголовок *
        <input type="text" name="title" required maxlength="255" value="<?= e($task['title']) ?>">
    </label>
    <label>Описание
        <textarea name="description" rows="4"><?= e($task['description']) ?></textarea>
    </label>
    <div class="form-row">
        <label>Приоритет
            <select name="priority">
                <option value="low" <?= $task['priority'] === 'low' ? 'selected' : '' ?>>Низкий</option>
                <option value="normal" <?= $task['priority'] === 'normal' ? 'selected' : '' ?>>Обычный</option>
                <option value="high" <?= $task['priority'] === 'high' ? 'selected' : '' ?>>Высокий</option>
                <option value="urgent" <?= $task['priority'] === 'urgent' ? 'selected' : '' ?>>Срочно</option>
            </select>
        </label>
        <label>Срок выполнения
            <input type="date" name="due_date" value="<?= e($task['due_date'] ?? '') ?>">
        </label>
    </div>
    <button type="submit" class="btn btn-primary">Сохранить</button>
</form>

<script>
(function () {
    var filterInput = document.getElementById('equipmentFilter');
    var list = document.getElementById('equipmentChecklist');
    if (!filterInput || !list) { return; }

    filterInput.addEventListener('input', function () {
        var q = this.value.trim().toLowerCase();
        list.querySelectorAll('.checkbox-label').forEach(function (label) {
            var text = label.getAttribute('data-filter-text') || '';
            label.hidden = q !== '' && text.indexOf(q) === -1;
        });
    });
})();
</script>

<?php require __DIR__ . '/includes/footer.php'; ?>
