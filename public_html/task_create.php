<?php
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
if (!has_full_access() && !is_mechanic()) {
    http_response_code(403);
    die('Доступ запрещён.');
}

$isFullAccess = has_full_access();
$myObjectIds = $isFullAccess ? null : user_object_ids((int) $user['id']);

if ($isFullAccess) {
    $equipmentList = db()->query("SELECT id, name, type, reg_number FROM equipment WHERE is_active = 1 ORDER BY name")->fetchAll();
    $objectsList = objects_list(true);
} else {
    // Линейный механик видит только технику своих объектов и без объекта.
    if ($myObjectIds) {
        $in = implode(',', array_fill(0, count($myObjectIds), '?'));
        $stmt = db()->prepare("SELECT id, name, type, reg_number FROM equipment WHERE is_active = 1 AND (object_id IS NULL OR object_id IN ($in)) ORDER BY name");
        $stmt->execute($myObjectIds);
        $equipmentList = $stmt->fetchAll();
    } else {
        $equipmentList = db()->query("SELECT id, name, type, reg_number FROM equipment WHERE is_active = 1 AND object_id IS NULL ORDER BY name")->fetchAll();
    }
    $objectsList = array_filter(objects_list(true), fn ($o) => in_array((int) $o['id'], $myObjectIds, true));
}

$mechanics = $isFullAccess ? db()->query(
    "SELECT u.id, u.full_name,
            (SELECT GROUP_CONCAT(uo.object_id) FROM user_objects uo WHERE uo.user_id = u.id) AS object_ids
       FROM users u
      WHERE u.role = 'mechanic' AND u.is_active = 1
      ORDER BY u.full_name"
)->fetchAll() : [];

$form = [
    'equipment_ids' => isset($_GET['equipment_id']) ? [(int) $_GET['equipment_id']] : [],
    'object_id' => '',
    'title' => '',
    'description' => '',
    'priority' => 'normal',
    'assignee_id' => '',
    'due_date' => '',
];

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $form['equipment_ids'] = array_map('intval', (array) ($_POST['equipment_ids'] ?? []));
    $form['object_id'] = $_POST['object_id'] ?? '';
    $form['title'] = trim($_POST['title'] ?? '');
    $form['description'] = trim($_POST['description'] ?? '');
    $form['priority'] = $_POST['priority'] ?? 'normal';
    $form['assignee_id'] = $isFullAccess ? ($_POST['assignee_id'] ?? '') : (string) $user['id'];
    $form['due_date'] = $_POST['due_date'] ?? '';

    if ($form['title'] === '') $errors[] = 'Укажите краткое описание задачи (заголовок).';
    if (!in_array($form['priority'], ['low', 'normal', 'high', 'urgent'], true)) $errors[] = 'Некорректный приоритет.';
    if ($form['due_date'] !== '' && !strtotime($form['due_date'])) $errors[] = 'Некорректная дата срока.';

    $objectId = $form['object_id'] !== '' ? (int) $form['object_id'] : null;
    if (!$isFullAccess && $objectId !== null && !in_array($objectId, $myObjectIds, true)) {
        $errors[] = 'Этот объект не закреплён за вами.';
    }
    if (!$isFullAccess) {
        $allowedEquipmentIds = array_column($equipmentList, 'id');
        foreach ($form['equipment_ids'] as $eqId) {
            if (!in_array($eqId, $allowedEquipmentIds, true)) {
                $errors[] = 'Выбрана техника, недоступная вам.';
                break;
            }
        }
    }

    $assigneeId = $form['assignee_id'] !== '' ? (int) $form['assignee_id'] : null;
    $initialStatus = task_status_initial();

    if (!$errors) {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO tasks (object_id, title, description, priority, status, assignee_id, created_by, due_date)
                 VALUES (?,?,?,?,?,?,?,?)'
            );
            $stmt->execute([
                $objectId, $form['title'], $form['description'] ?: null, $form['priority'],
                $initialStatus, $assigneeId, $user['id'], $form['due_date'] ?: null,
            ]);
            $taskId = (int) $pdo->lastInsertId();

            set_task_equipment($taskId, $form['equipment_ids']);

            $hist = $pdo->prepare('INSERT INTO task_history (task_id, user_id, old_status, new_status, comment) VALUES (?,?,?,?,?)');
            $hist->execute([$taskId, $user['id'], null, $initialStatus, 'Задача создана']);

            $pdo->commit();
            flash('success', 'Задача #' . $taskId . ' создана.');
            redirect('task_view.php?id=' . $taskId);
        } catch (Exception $ex) {
            $pdo->rollBack();
            $errors[] = 'Ошибка сохранения: ' . $ex->getMessage();
        }
    }
}

require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
    <h1>Новая задача</h1>
    <a href="tasks.php" class="btn-link">← К задачам</a>
</div>

<?php foreach ($errors as $err): ?>
    <div class="flash flash-error"><?= e($err) ?></div>
<?php endforeach; ?>

<form method="post" class="form-card">
    <?= csrf_field() ?>
    <label>Техника <span class="hint">(необязательно — можно создать задачу без привязки к технике)</span></label>
    <input type="text" id="equipmentFilter" placeholder="Фильтр по названию или инв. номеру">
    <div class="people-checklist" id="equipmentChecklist">
        <?php foreach ($equipmentList as $eq): ?>
            <?php $eqLabel = $eq['name'] . ($eq['type'] ? ', ' . $eq['type'] : '') . ($eq['reg_number'] ? ', ' . $eq['reg_number'] : ''); ?>
            <label class="checkbox-label" data-filter-text="<?= e(mb_strtolower($eqLabel)) ?>">
                <input type="checkbox" name="equipment_ids[]" value="<?= (int) $eq['id'] ?>" <?= in_array((int) $eq['id'], $form['equipment_ids'], true) ? 'checked' : '' ?>>
                <?= e($eqLabel) ?>
            </label>
        <?php endforeach; ?>
        <?php if (!$equipmentList): ?>
            <p class="hint" style="padding:10px 16px;">Нет доступной техники.</p>
        <?php endif; ?>
    </div>
    <label>Краткое описание (заголовок) *
        <input type="text" name="title" required maxlength="255" value="<?= e($form['title']) ?>" placeholder="напр. Замена масляного фильтра">
    </label>
    <label>Подробное описание
        <textarea name="description" rows="4" placeholder="Что нужно сделать, симптомы неисправности и т.п."><?= e($form['description']) ?></textarea>
    </label>
    <div class="form-row">
        <label>Объект
            <select name="object_id" id="objectSelect">
                <option value="">— не указан —</option>
                <?php foreach ($objectsList as $o): ?>
                    <option value="<?= (int) $o['id'] ?>" <?= (string) $form['object_id'] === (string) $o['id'] ? 'selected' : '' ?>><?= e($o['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php if ($isFullAccess): ?>
        <label>Механик участка
            <select name="assignee_id" id="assigneeSelect">
                <option value="">Пока не назначен</option>
                <?php foreach ($mechanics as $m): ?>
                    <option value="<?= (int) $m['id'] ?>" data-objects="<?= e($m['object_ids'] ?? '') ?>" <?= (string) $form['assignee_id'] === (string) $m['id'] ? 'selected' : '' ?>><?= e($m['full_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php endif; ?>
        <label>Приоритет
            <select name="priority">
                <option value="low" <?= $form['priority'] === 'low' ? 'selected' : '' ?>>Низкий</option>
                <option value="normal" <?= $form['priority'] === 'normal' ? 'selected' : '' ?>>Обычный</option>
                <option value="high" <?= $form['priority'] === 'high' ? 'selected' : '' ?>>Высокий</option>
                <option value="urgent" <?= $form['priority'] === 'urgent' ? 'selected' : '' ?>>Срочно</option>
            </select>
        </label>
        <label>Срок выполнения
            <input type="date" name="due_date" value="<?= e($form['due_date']) ?>">
        </label>
    </div>
    <button type="submit" class="btn btn-primary">Создать задачу</button>
</form>

<script>
(function () {
    var objectSelect = document.getElementById('objectSelect');
    var assigneeSelect = document.getElementById('assigneeSelect');
    if (!objectSelect || !assigneeSelect) { return; }

    var options = Array.prototype.slice.call(assigneeSelect.options);

    function sync() {
        var objectId = objectSelect.value;

        options.forEach(function (opt) {
            if (!opt.value) { return; }
            var list = (opt.getAttribute('data-objects') || '').split(',').filter(Boolean);
            var fits = !objectId || list.indexOf(objectId) !== -1;
            opt.hidden = !fits;
            opt.disabled = !fits;
            if (!fits && assigneeSelect.value === opt.value) { assigneeSelect.value = ''; }
        });
    }

    objectSelect.addEventListener('change', sync);
    sync();
})();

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
