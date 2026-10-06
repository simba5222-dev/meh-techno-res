<?php
require __DIR__ . '/includes/bootstrap.php';
$admin = require_admin();

$id = (int) ($_GET['id'] ?? 0);
$stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
$stmt->execute([$id]);
$target = $stmt->fetch();

if (!$target) {
    flash('error', 'Сотрудник не найден.');
    redirect('users.php');
}

$errors = [];
$allObjects = objects_list(true);
$selectedObjects = user_object_ids($id);
$roleChoices = ['admin', 'operations', 'mechanic', 'fitter', 'manager'];
$newLinkCode = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'link_max') {
    csrf_verify();
    $newMaxId = trim($_POST['new_max_user_id'] ?? '');
    $label = trim($_POST['label'] ?? '');
    if ($newMaxId === '' || !preg_match('/^\d+$/', $newMaxId)) {
        flash('error', 'MAX ID — только цифры (id из лога бота).');
    } elseif (!add_user_max_account($id, $newMaxId, (int) $admin['id'], $label ?: null)) {
        flash('error', 'Этот MAX ID уже привязан к другому сотруднику.');
    } else {
        flash('success', 'MAX ID привязан.');
    }
    redirect('user_edit.php?id=' . $id);
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'unlink_max') {
    csrf_verify();
    remove_user_max_account((int) ($_POST['account_id'] ?? 0));
    flash('success', 'MAX ID отвязан.');
    redirect('user_edit.php?id=' . $id);
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'generate_max_code') {
    csrf_verify();
    $newLinkCode = create_max_link_code($id, (int) $admin['id']);
    if (!$newLinkCode) {
        flash('error', 'В базе ещё нет таблицы для кодов привязки (нужна миграция БД).');
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $fullName = trim($_POST['full_name'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $role = $_POST['role'] ?? $target['role'];
    $newPassword = (string) ($_POST['new_password'] ?? '');
    $selectedObjects = array_map('intval', (array) ($_POST['object_ids'] ?? []));

    if ($fullName === '') $errors[] = 'Укажите ФИО.';
    if (!in_array($role, $roleChoices, true)) $errors[] = 'Некорректная роль.';
    if ($newPassword !== '' && strlen($newPassword) < 6) $errors[] = 'Новый пароль должен быть не короче 6 символов.';

    if ((int) $target['id'] === (int) $admin['id'] && $role !== 'admin') {
        $errors[] = 'Нельзя понизить роль собственной учётной записи.';
    }

    // Перевод в слесари снимает доступ на сайт; обратный перевод его возвращает,
    // но войти получится только после установки пароля.
    $canLogin = $role !== 'fitter' ? 1 : 0;

    if ($role === 'fitter' && $newPassword !== '') {
        $errors[] = 'Слесарю пароль не нужен — у него нет доступа на сайт.';
    }

    if (!$errors) {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            if ($role === 'fitter') {
                // Логин освобождаем, чтобы он не занимал уникальное имя
                $stmt = $pdo->prepare('UPDATE users SET full_name=?, phone=?, role=?, can_login=0, username=NULL, password_hash=NULL WHERE id=?');
                $stmt->execute([$fullName, $phone ?: null, $role, $id]);
            } elseif ($newPassword !== '') {
                $stmt = $pdo->prepare('UPDATE users SET full_name=?, phone=?, role=?, can_login=?, password_hash=? WHERE id=?');
                $stmt->execute([$fullName, $phone ?: null, $role, $canLogin, password_hash($newPassword, PASSWORD_DEFAULT), $id]);
            } else {
                $stmt = $pdo->prepare('UPDATE users SET full_name=?, phone=?, role=?, can_login=? WHERE id=?');
                $stmt->execute([$fullName, $phone ?: null, $role, $canLogin, $id]);
            }

            if (in_array($role, ['mechanic', 'fitter'], true)) {
                set_user_objects($id, $selectedObjects);
            } else {
                set_user_objects($id, []);
            }

            $pdo->commit();
            flash('success', 'Данные сотрудника обновлены.');
            redirect('users.php' . ($role === 'fitter' ? '?tab=fitters' : ''));
        } catch (PDOException $ex) {
            $pdo->rollBack();
            $errors[] = 'Ошибка сохранения: ' . $ex->getMessage();
        }
    }

    $target['full_name'] = $fullName;
    $target['phone'] = $phone;
    $target['role'] = $role;
}

$isSelf = (int) $target['id'] === (int) $admin['id'];
$maxAccounts = user_max_accounts($id);

require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
    <h1>Редактирование сотрудника</h1>
    <a href="users.php" class="btn-link">← К списку</a>
</div>

<?php foreach ($errors as $err): ?>
    <div class="flash flash-error"><?= e($err) ?></div>
<?php endforeach; ?>

<form method="post" class="form-card">
    <?= csrf_field() ?>
    <div class="form-row">
        <label>ФИО *
            <input type="text" name="full_name" required value="<?= e($target['full_name']) ?>">
        </label>
        <label>Логин
            <input type="text" value="<?= e($target['username'] ?? '— нет доступа на сайт —') ?>" disabled>
        </label>
    </div>
    <div class="form-row">
        <label>Телефон <?php if ($target['phone']): ?><span class="hint">(нормализованный: <?= e(normalize_phone($target['phone']) ?? '—') ?> — для ручного поиска дублей)</span><?php endif; ?>
            <input type="text" name="phone" value="<?= e($target['phone'] ?? '') ?>">
        </label>
        <label>Роль
            <select name="role" id="roleSelect" <?= $isSelf ? 'disabled' : '' ?>>
                <option value="mechanic" <?= $target['role'] === 'mechanic' ? 'selected' : '' ?>>Механик участка</option>
                <option value="fitter" <?= $target['role'] === 'fitter' ? 'selected' : '' ?>>Слесарь (без доступа на сайт)</option>
                <option value="admin" <?= $target['role'] === 'admin' ? 'selected' : '' ?>>Главный механик</option>
                <option value="operations" <?= $target['role'] === 'operations' ? 'selected' : '' ?>>Отдел эксплуатации</option>
                <option value="manager" <?= $target['role'] === 'manager' ? 'selected' : '' ?>>Менеджер (только просмотр техники)</option>
            </select>
            <?php if ($isSelf): ?>
                <input type="hidden" name="role" value="admin">
            <?php endif; ?>
        </label>
    </div>

    <div id="passwordField">
        <label>Новый пароль <span class="hint">(оставьте пустым, если менять не нужно)</span>
            <input type="text" name="new_password" minlength="6" placeholder="не короче 6 символов">
        </label>
    </div>

    <div id="objectFields">
        <label>Закрепить за объектами</label>
        <?php if (!$allObjects): ?>
            <p class="hint">Объектов пока нет — сначала заведите их в разделе «Объекты».</p>
        <?php else: ?>
            <div class="checkbox-grid">
                <?php foreach ($allObjects as $o): ?>
                    <label class="checkbox-label">
                        <input type="checkbox" name="object_ids[]" value="<?= (int) $o['id'] ?>"
                            <?= in_array((int) $o['id'], $selectedObjects, true) ? 'checked' : '' ?>>
                        <?= e($o['name']) ?>
                    </label>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <button type="submit" class="btn btn-primary">Сохранить</button>
</form>

<div class="card">
    <h3>Аккаунты MAX</h3>
    <p class="hint">У одного человека бывает несколько номеров/аккаунтов MAX — можно привязать несколько.
        Отчёты и сообщения от любого из них будут засчитаны этому сотруднику.</p>
    <?php if (!$maxAccounts): ?>
        <p class="hint">Пока не привязано ни одного MAX ID.</p>
    <?php else: ?>
        <table class="data-table">
            <thead><tr><th>MAX ID</th><th>Метка</th><th>Привязан</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($maxAccounts as $a): ?>
                <tr>
                    <td><?= e($a['max_user_id']) ?></td>
                    <td><?= e($a['label'] ?? '—') ?></td>
                    <td><?= fmt_datetime($a['created_at']) ?></td>
                    <td>
                        <form method="post" class="inline-form-row" onsubmit="return confirm('Отвязать этот MAX ID?');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="unlink_max">
                            <input type="hidden" name="account_id" value="<?= (int) $a['id'] ?>">
                            <button type="submit" class="btn-link">отвязать</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <form method="post" class="inline-form-row">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="link_max">
        <input type="text" name="new_max_user_id" pattern="\d*" placeholder="MAX ID (цифры из лога бота)" required>
        <input type="text" name="label" placeholder="метка (необязательно)">
        <button type="submit" class="btn">Привязать</button>
    </form>

    <p class="hint" style="margin-top:14px;">Либо сгенерируйте код — сотрудник сам пишет его в общий чат MAX, и бот привяжет его аккаунт
        (нужна доработка бота на стороне <code>/home/claude/max</code> — на сайте API уже готово).</p>
    <form method="post" class="inline-form-row">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="generate_max_code">
        <button type="submit" class="btn">Сгенерировать код привязки</button>
    </form>
    <?php if ($newLinkCode): ?>
        <p class="flash flash-success">Код: <b><?= e($newLinkCode) ?></b>. Действует 30 минут.
            Попросите сотрудника написать этот код в общий чат MAX.</p>
    <?php endif; ?>
</div>

<script>
(function () {
    var roleSelect = document.getElementById('roleSelect');
    var passwordField = document.getElementById('passwordField');
    var objectFields = document.getElementById('objectFields');
    if (!roleSelect) { return; }

    function sync() {
        var role = roleSelect.value;
        passwordField.style.display = (role === 'fitter') ? 'none' : '';
        objectFields.style.display = (role === 'mechanic' || role === 'fitter') ? '' : 'none';
        if (role === 'fitter') {
            passwordField.querySelectorAll('input').forEach(function (i) { i.value = ''; });
        }
    }

    roleSelect.addEventListener('change', sync);
    sync();
})();
</script>

<?php require __DIR__ . '/includes/footer.php'; ?>
