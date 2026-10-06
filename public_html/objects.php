<?php
require __DIR__ . '/includes/bootstrap.php';
$user = require_admin();

$errors = [];

// --- Создание объекта ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create') {
    csrf_verify();

    $name = trim($_POST['name'] ?? '');
    $code = trim($_POST['code'] ?? '');
    $notes = trim($_POST['notes'] ?? '');
    $mechanicIds = array_map('intval', $_POST['mechanic_ids'] ?? []);
    $fitterIds = array_map('intval', $_POST['fitter_ids'] ?? []);
    $equipmentIds = array_map('intval', $_POST['equipment_ids'] ?? []);

    if ($name === '') {
        $errors[] = 'Укажите название объекта.';
    }

    if (!$errors) {
        try {
            $pdo = db();
            $stmt = $pdo->prepare('INSERT INTO objects (name, code, notes) VALUES (?,?,?)');
            $stmt->execute([$name, $code ?: null, $notes ?: null]);
            $newObjectId = (int) $pdo->lastInsertId();

            set_object_members($newObjectId, array_merge($mechanicIds, $fitterIds));
            set_object_equipment($newObjectId, $equipmentIds);

            flash('success', 'Объект добавлен.');
            redirect('objects.php');
        } catch (PDOException $ex) {
            $errors[] = $ex->getCode() === '23000'
                ? 'Объект с таким названием уже есть.'
                : ('Ошибка: ' . $ex->getMessage());
        }
    }
}

// --- Переименование / правка ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update') {
    csrf_verify();

    $id = (int) ($_POST['object_id'] ?? 0);
    $name = trim($_POST['name'] ?? '');
    $code = trim($_POST['code'] ?? '');
    $notes = trim($_POST['notes'] ?? '');
    $mechanicIds = array_map('intval', $_POST['mechanic_ids'] ?? []);
    $fitterIds = array_map('intval', $_POST['fitter_ids'] ?? []);
    $equipmentIds = array_map('intval', $_POST['equipment_ids'] ?? []);

    if (!$id) {
        $errors[] = 'Объект не найден.';
    }
    if ($name === '') {
        $errors[] = 'Название не может быть пустым.';
    }

    if (!$errors) {
        try {
            $stmt = db()->prepare('UPDATE objects SET name=?, code=?, notes=? WHERE id=?');
            $stmt->execute([$name, $code ?: null, $notes ?: null, $id]);
            set_object_members($id, array_merge($mechanicIds, $fitterIds));
            set_object_equipment($id, $equipmentIds);
            flash('success', 'Объект обновлён.');
            redirect('objects.php');
        } catch (PDOException $ex) {
            $errors[] = $ex->getCode() === '23000'
                ? 'Объект с таким названием уже есть.'
                : ('Ошибка: ' . $ex->getMessage());
        }
    }
}

// --- Включить / отключить объект ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_active') {
    csrf_verify();

    $id = (int) ($_POST['object_id'] ?? 0);
    if ($id) {
        $stmt = db()->prepare('UPDATE objects SET is_active = NOT is_active WHERE id = ?');
        $stmt->execute([$id]);
        flash('success', 'Статус объекта изменён.');
    }
    redirect('objects.php');
}

$editId = (int) ($_GET['edit'] ?? 0);
$editRow = $editId ? object_get($editId) : null;
$archiveView = isset($_GET['archive']);

// Список объектов со счётчиками людей и техники
$objectsStmt = db()->prepare(
    "SELECT o.*,
            (SELECT COUNT(*) FROM user_objects uo JOIN users u ON u.id = uo.user_id
              WHERE uo.object_id = o.id AND u.is_active = 1 AND u.role = 'mechanic') AS mechanics_count,
            (SELECT COUNT(*) FROM user_objects uo JOIN users u ON u.id = uo.user_id
              WHERE uo.object_id = o.id AND u.is_active = 1 AND u.role = 'fitter') AS fitters_count,
            (SELECT COUNT(*) FROM equipment eq
              WHERE eq.object_id = o.id AND eq.is_active = 1) AS equipment_count
       FROM objects o
      WHERE o.is_active = ?
      ORDER BY o.name"
);
$objectsStmt->execute([$archiveView ? 0 : 1]);
$objects = $objectsStmt->fetchAll();

// Составы по людям — для разворачиваемого списка под счётчиками
$objectMechanics = [];
$objectFitters = [];
foreach ($objects as $o) {
    $objectMechanics[$o['id']] = users_of_role('mechanic', (int) $o['id']);
    $objectFitters[$o['id']] = users_of_role('fitter', (int) $o['id']);
}

// Для формы создания и формы правки: механики, слесари, техника — на выбор
$allMechanics = users_of_role('mechanic');
$allFitters = users_of_role('fitter');
$allEquipment = db()->query(
    "SELECT e.id, e.inventory_number, e.name, o.name AS object_name
       FROM equipment e LEFT JOIN objects o ON o.id = e.object_id
      WHERE e.is_active = 1 ORDER BY e.name"
)->fetchAll();

// Для формы правки — кто и что уже закреплено за этим объектом сейчас
// (отдельно от $objectMechanics/$objectFitters: те считаны только для
// объектов текущего вида «активные/архив», а править можно и объект,
// которого в этом списке нет).
$editMechanicIds = [];
$editFitterIds = [];
$editEquipmentIds = [];
if ($editRow) {
    $editMechanicIds = array_map('intval', array_column(users_of_role('mechanic', (int) $editRow['id']), 'id'));
    $editFitterIds = array_map('intval', array_column(users_of_role('fitter', (int) $editRow['id']), 'id'));
    $eqStmt = db()->prepare('SELECT id FROM equipment WHERE object_id = ? AND is_active = 1');
    $eqStmt->execute([$editRow['id']]);
    $editEquipmentIds = array_map('intval', $eqStmt->fetchAll(PDO::FETCH_COLUMN));
}

require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
    <h1>Объекты</h1>
    <div class="page-head-actions">
        <div class="view-toggle">
            <a href="objects.php" class="view-toggle-btn <?= !$archiveView ? 'active' : '' ?>">Активные</a>
            <a href="objects.php?archive=1" class="view-toggle-btn <?= $archiveView ? 'active' : '' ?>">Архив</a>
        </div>
        <?php if (!$editRow): ?>
            <button type="button" class="btn btn-primary" data-open-modal="createObjectModal">+ Добавить объект</button>
        <?php endif; ?>
    </div>
</div>

<?php foreach ($errors as $err): ?>
    <div class="flash flash-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="table-wrap">
<table class="data-table">
    <thead>
        <tr><th>Название</th><th>Код</th><th>Механики</th><th>Слесари</th><th>Техника</th><th>Статус</th><th></th></tr>
    </thead>
    <tbody>
    <?php if (!$objects): ?>
        <tr><td colspan="7" class="empty-cell"><?= $archiveView ? 'В архиве пусто.' : 'Объектов пока нет. Добавьте первый кнопкой выше.' ?></td></tr>
    <?php endif; ?>
    <?php foreach ($objects as $o): ?>
        <tr data-href="objects.php?edit=<?= (int) $o['id'] ?>">
            <td><?= e($o['name']) ?><?php if ($o['notes']): ?><br><span class="hint"><?= e($o['notes']) ?></span><?php endif; ?></td>
            <td><?= e($o['code'] ?? '—') ?></td>
            <td>
                <?php if ($o['mechanics_count'] > 0): ?>
                    <button type="button" class="btn-link" data-open-modal="objPeople<?= (int) $o['id'] ?>"><?= (int) $o['mechanics_count'] ?></button>
                <?php else: ?>0<?php endif; ?>
            </td>
            <td>
                <?php if ($o['fitters_count'] > 0): ?>
                    <button type="button" class="btn-link" data-open-modal="objPeople<?= (int) $o['id'] ?>"><?= (int) $o['fitters_count'] ?></button>
                <?php else: ?>0<?php endif; ?>
            </td>
            <td><?= (int) $o['equipment_count'] ?></td>
            <td><span class="badge <?= $o['is_active'] ? 'badge-verified' : 'badge-rejected' ?>"><?= $o['is_active'] ? 'Активен' : 'В архиве' ?></span></td>
            <td class="actions-cell">
                <a href="objects.php?edit=<?= (int) $o['id'] ?>">Изменить</a>
                · <form method="post" class="inline-form" onsubmit="return confirm('<?= $o['is_active'] ? 'Отправить объект в архив?' : 'Вернуть объект из архива?' ?>');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="toggle_active">
                    <input type="hidden" name="object_id" value="<?= (int) $o['id'] ?>">
                    <button type="submit" class="btn-link"><?= $o['is_active'] ? 'В архив' : 'Из архива' ?></button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>

<?php foreach ($objects as $o): ?>
    <dialog id="objPeople<?= (int) $o['id'] ?>" class="modal">
        <h2><?= e($o['name']) ?> — люди на объекте</h2>
        <h3>Механики</h3>
        <?php if (!$objectMechanics[$o['id']]): ?>
            <p class="hint">Механики не закреплены.</p>
        <?php else: ?>
            <ul class="people-list">
                <?php foreach ($objectMechanics[$o['id']] as $m): ?>
                    <li><a href="user_edit.php?id=<?= (int) $m['id'] ?>"><?= e($m['full_name']) ?></a><?= $m['phone'] ? ' — ' . e($m['phone']) : '' ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <h3>Слесари</h3>
        <?php if (!$objectFitters[$o['id']]): ?>
            <p class="hint">Слесари не закреплены.</p>
        <?php else: ?>
            <ul class="people-list">
                <?php foreach ($objectFitters[$o['id']] as $f): ?>
                    <li><a href="user_edit.php?id=<?= (int) $f['id'] ?>"><?= e($f['full_name']) ?></a><?= $f['phone'] ? ' — ' . e($f['phone']) : '' ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <button type="button" class="btn" data-close-modal>Закрыть</button>
    </dialog>
<?php endforeach; ?>

<?php if ($editRow): ?>
    <h2>Редактирование объекта</h2>
    <form method="post" class="form-card">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="update">
        <input type="hidden" name="object_id" value="<?= (int) $editRow['id'] ?>">
        <div class="form-row">
            <label>Название *
                <input type="text" name="name" required maxlength="255" value="<?= e($editRow['name']) ?>">
            </label>
            <label>Код <span class="hint">(необязательно)</span>
                <input type="text" name="code" maxlength="50" value="<?= e($editRow['code'] ?? '') ?>">
            </label>
        </div>
        <label>Примечание
            <textarea name="notes" rows="2"><?= e($editRow['notes'] ?? '') ?></textarea>
        </label>
        <div class="form-row">
            <label>Механики
                <select name="mechanic_ids[]" multiple size="6">
                    <?php foreach ($allMechanics as $m): ?>
                        <option value="<?= (int) $m['id'] ?>" <?= in_array((int) $m['id'], $editMechanicIds, true) ? 'selected' : '' ?>><?= e($m['full_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Слесари
                <select name="fitter_ids[]" multiple size="6">
                    <?php foreach ($allFitters as $f): ?>
                        <option value="<?= (int) $f['id'] ?>" <?= in_array((int) $f['id'], $editFitterIds, true) ? 'selected' : '' ?>><?= e($f['full_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        </div>
        <label>Техника
            <select name="equipment_ids[]" multiple size="6">
                <?php foreach ($allEquipment as $eq): ?>
                    <option value="<?= (int) $eq['id'] ?>" <?= in_array((int) $eq['id'], $editEquipmentIds, true) ? 'selected' : '' ?>><?= e($eq['inventory_number'] . ' — ' . $eq['name']) ?><?= (!in_array((int) $eq['id'], $editEquipmentIds, true) && $eq['object_name']) ? ' (сейчас: ' . e($eq['object_name']) . ')' : '' ?></option>
                <?php endforeach; ?>
            </select>
            <span class="hint">Снятая отсюда техника становится свободной. Выбранная с другого объекта — переедет сюда.</span>
        </label>
        <button type="submit" class="btn btn-primary">Сохранить</button>
        <a href="objects.php" class="btn-link">Отмена</a>
    </form>
<?php endif; ?>

<dialog id="createObjectModal" class="modal">
    <h2>Добавить объект</h2>
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create">
        <div class="form-row">
            <label>Название *
                <input type="text" name="name" required maxlength="255" placeholder="напр. Участок №1">
            </label>
            <label>Код <span class="hint">(необязательно)</span>
                <input type="text" name="code" maxlength="50">
            </label>
        </div>
        <label>Примечание
            <textarea name="notes" rows="2"></textarea>
        </label>
        <div class="form-row">
            <label>Выбрать механика
                <select name="mechanic_ids[]" multiple size="6">
                    <?php foreach ($allMechanics as $m): ?>
                        <option value="<?= (int) $m['id'] ?>"><?= e($m['full_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Выбрать слесаря
                <select name="fitter_ids[]" multiple size="6">
                    <?php foreach ($allFitters as $f): ?>
                        <option value="<?= (int) $f['id'] ?>"><?= e($f['full_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        </div>
        <label>Добавить технику
            <select name="equipment_ids[]" multiple size="6">
                <?php foreach ($allEquipment as $eq): ?>
                    <option value="<?= (int) $eq['id'] ?>"><?= e($eq['inventory_number'] . ' — ' . $eq['name']) ?><?= $eq['object_name'] ? ' (сейчас: ' . e($eq['object_name']) . ')' : '' ?></option>
                <?php endforeach; ?>
            </select>
            <span class="hint">Выбранная техника переедет на этот объект.</span>
        </label>
        <button type="submit" class="btn btn-primary">Добавить объект</button>
        <button type="button" class="btn" data-close-modal>Отмена</button>
    </form>
</dialog>

<p class="hint">Объекты не удаляются, а отправляются в архив — так сохраняется история задач по закрытым участкам.
Объект в архиве перестаёт предлагаться при постановке задач и закреплении людей.</p>

<?php require __DIR__ . '/includes/footer.php'; ?>
