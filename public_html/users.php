<?php
require __DIR__ . '/includes/bootstrap.php';
$user = require_admin();

$errors = [];
$allObjects = objects_list(true);

// Роли, которые может назначать главный механик
const ROLE_CHOICES = ['admin', 'operations', 'mechanic', 'fitter', 'manager'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create') {
    csrf_verify();

    $fullName = trim($_POST['full_name'] ?? '');
    $username = trim($_POST['username'] ?? '');
    $password = (string) ($_POST['password'] ?? '');
    $role     = $_POST['role'] ?? 'mechanic';
    $phone    = trim($_POST['phone'] ?? '');
    $objectIds = array_map('intval', (array) ($_POST['object_ids'] ?? []));
    $maxUserId = trim($_POST['max_user_id'] ?? '');

    // Слесарь заводится карточкой без доступа на сайт
    $canLogin = $role !== 'fitter';

    if ($fullName === '') $errors[] = 'Укажите ФИО.';
    if (!in_array($role, ROLE_CHOICES, true)) $errors[] = 'Некорректная роль.';
    if ($maxUserId !== '' && !preg_match('/^\d+$/', $maxUserId)) $errors[] = 'MAX ID — только цифры (id из лога бота).';

    if ($canLogin) {
        if ($username === '') $errors[] = 'Укажите логин.';
        if ($username !== '' && !preg_match('/^[A-Za-z0-9_.\-]{3,100}$/', $username)) {
            $errors[] = 'Логин: латиница, цифры, точка, дефис, подчёркивание, от 3 символов.';
        }
        if (strlen($password) < 6) $errors[] = 'Пароль должен быть не короче 6 символов.';
    }

    if (!$errors) {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO users (full_name, username, password_hash, role, can_login, phone, max_user_id) VALUES (?,?,?,?,?,?,?)'
            );
            $stmt->execute([
                $fullName,
                $canLogin ? $username : null,
                $canLogin ? password_hash($password, PASSWORD_DEFAULT) : null,
                $role,
                $canLogin ? 1 : 0,
                $phone ?: null,
                $maxUserId !== '' ? $maxUserId : null,
            ]);
            $newId = (int) $pdo->lastInsertId();

            if (in_array($role, ['mechanic', 'fitter'], true)) {
                set_user_objects($newId, $objectIds);
            }

            if ($maxUserId !== '') {
                add_user_max_account($newId, $maxUserId, (int) $user['id']);
            }

            $pdo->commit();
            flash('success', 'Сотрудник добавлен.');
            redirect('users.php');
        } catch (PDOException $ex) {
            $pdo->rollBack();
            $errors[] = $ex->getCode() === '23000'
                ? 'Такой логин или MAX ID уже заняты.'
                : ('Ошибка: ' . $ex->getMessage());
        }
    }
}

// Отметить карточку, созданную через кнопку «Регистрация» в MAX, как проверенную
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'mark_reviewed') {
    csrf_verify();
    $targetId = (int) ($_POST['user_id'] ?? 0);
    if ($targetId) {
        db()->prepare('UPDATE users SET auto_created = 0 WHERE id = ?')->execute([$targetId]);
        flash('success', 'Отмечено как проверенное.');
    }
    redirect('users.php?tab=fitters');
}

// Быстрые действия: деактивировать/активировать
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_active') {
    csrf_verify();
    $targetId = (int) ($_POST['user_id'] ?? 0);
    if ($targetId && $targetId !== (int) $user['id']) {
        $stmt = db()->prepare('UPDATE users SET is_active = NOT is_active WHERE id = ?');
        $stmt->execute([$targetId]);
        flash('success', 'Статус учётной записи обновлён.');
    } else {
        flash('error', 'Нельзя отключить собственную учётную запись.');
    }
    redirect('users.php?tab=' . (string) ($_POST['tab'] ?? ''));
}

// Удаление — решение владельца 08.10.2026: для случайных/дублирующих карточек,
// чтобы не копились и не путали. Настоящую историю (отчёты, задачи) удалить
// не даст сама база — внешний ключ откажет раньше, чем мы успеем что-то
// стереть, и это правильно: для сотрудника с историей есть «Отключить».
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    csrf_verify();
    $targetId = (int) ($_POST['user_id'] ?? 0);
    if (!$targetId || $targetId === (int) $user['id']) {
        flash('error', 'Нельзя удалить собственную учётную запись.');
        redirect('users.php?tab=' . (string) ($_POST['tab'] ?? ''));
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM user_objects WHERE user_id = ?')->execute([$targetId]);
        try {
            $pdo->prepare('DELETE FROM user_max_accounts WHERE user_id = ?')->execute([$targetId]);
        } catch (PDOException $ex) {
            // таблицы может не быть на старых установках — это не причина сорвать удаление
        }
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$targetId]);
        $pdo->commit();
        flash('success', 'Сотрудник удалён.');
    } catch (PDOException $ex) {
        $pdo->rollBack();
        flash('error', $ex->getCode() === '23000'
            ? 'Нельзя удалить — есть связанная история (отчёты, задачи и т.п.). Отключите учётную запись вместо удаления.'
            : ('Ошибка удаления: ' . $ex->getMessage()));
    }
    redirect('users.php?tab=' . (string) ($_POST['tab'] ?? ''));
}

// Вкладки: с доступом на сайт / без доступа (слесари) / отключённые.
// Отключённых раньше показывали вперемешку с активными на тех же двух
// вкладках — отсюда и путаница, про которую говорил владелец 08.10.2026.
// Теперь они уходят в архив и с общих вкладок не видны вовсе.
$tab = in_array($_GET['tab'] ?? '', ['staff', 'fitters', 'archive'], true) ? $_GET['tab'] : 'staff';

if ($tab === 'archive') {
    $sql = "SELECT * FROM users WHERE is_active = 0
            ORDER BY FIELD(role,'admin','operations','manager','mechanic','fitter'), full_name ASC";
} else {
    $sql = "SELECT * FROM users WHERE role " . ($tab === 'fitters' ? '=' : '!=') . " 'fitter' AND is_active = 1
            ORDER BY FIELD(role,'admin','operations','manager','mechanic','fitter'), full_name ASC";
}
$users = db()->query($sql)->fetchAll();

require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
    <h1>Сотрудники</h1>
</div>

<?php foreach ($errors as $err): ?>
    <div class="flash flash-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="report-tabs">
    <a href="users.php?tab=staff" class="report-tab <?= $tab === 'staff' ? 'active' : '' ?>">С доступом на сайт</a>
    <a href="users.php?tab=fitters" class="report-tab <?= $tab === 'fitters' ? 'active' : '' ?>">Слесари</a>
    <a href="users.php?tab=archive" class="report-tab <?= $tab === 'archive' ? 'active' : '' ?>">Архив</a>
</div>

<div class="table-wrap">
<table class="data-table">
    <thead>
        <tr>
            <th>ФИО</th>
            <?php if ($tab !== 'fitters'): ?><th>Логин</th><?php endif; ?>
            <th>Роль</th>
            <th>Объекты</th>
            <th>Телефон</th>
            <th>Статус</th>
            <th></th>
        </tr>
    </thead>
    <tbody>
    <?php if (!$users): ?>
        <tr><td colspan="7">Записей пока нет.</td></tr>
    <?php endif; ?>
    <?php foreach ($users as $u): ?>
        <tr data-href="user_edit.php?id=<?= (int) $u['id'] ?>">
            <td>
                <?= e($u['full_name']) ?>
                <?php if (!empty($u['auto_created'])): ?>
                    <span class="badge badge-progress" title="Создана автоматически кнопкой «Регистрация» в MAX, главный механик ещё не проверил">через MAX, не проверено</span>
                    <?php $similar = similar_unlinked_names($u['full_name'], (int) $u['id']); ?>
                    <?php if ($similar): ?>
                        <div class="hint">похоже на: <?= e(implode(', ', $similar)) ?> — проверьте, не дубль ли это</div>
                    <?php endif; ?>
                <?php endif; ?>
            </td>
            <?php if ($tab !== 'fitters'): ?><td><?= e($u['username'] ?? '—') ?></td><?php endif; ?>
            <td><?= e(role_label($u['role'])) ?></td>
            <td><?= in_array($u['role'], ['mechanic','fitter'], true) ? e(user_objects_label((int) $u['id'])) : '—' ?></td>
            <td><?= e($u['phone'] ?? '—') ?></td>
            <td><span class="badge <?= $u['is_active'] ? 'badge-verified' : 'badge-rejected' ?>"><?= $u['is_active'] ? 'Активен' : 'Отключён' ?></span></td>
            <td class="actions-cell">
                <a href="user_edit.php?id=<?= (int) $u['id'] ?>">Изменить</a>
                <?php if (!empty($u['auto_created'])): ?>
                    · <form method="post" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="mark_reviewed">
                        <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
                        <button type="submit" class="btn-link">Проверено</button>
                    </form>
                <?php endif; ?>
                <?php if ((int) $u['id'] !== (int) $user['id']): ?>
                    · <form method="post" class="inline-form" onsubmit="return confirm('Изменить статус учётной записи?');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="toggle_active">
                        <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
                        <input type="hidden" name="tab" value="<?= e($tab) ?>">
                        <button type="submit" class="btn-link"><?= $u['is_active'] ? 'Отключить' : 'Включить' ?></button>
                    </form>
                    · <form method="post" class="inline-form" onsubmit="return confirm('Удалить сотрудника «<?= e(addslashes($u['full_name'])) ?>» безвозвратно? Если есть история (отчёты, задачи) — не удалится, появится отказ.');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
                        <input type="hidden" name="tab" value="<?= e($tab) ?>">
                        <button type="submit" class="btn-link" style="color:var(--danger);">Удалить</button>
                    </form>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>

<h2>Добавить сотрудника</h2>
<form method="post" class="form-card" id="userCreateForm">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="create">
    <div class="form-row">
        <label>ФИО *
            <input type="text" name="full_name" required value="<?= e($_POST['full_name'] ?? '') ?>">
        </label>
        <label>Роль
            <select name="role" id="roleSelect">
                <option value="mechanic">Механик участка</option>
                <option value="fitter">Слесарь (без доступа на сайт)</option>
                <option value="admin">Главный механик</option>
                <option value="operations">Отдел эксплуатации</option>
                <option value="manager">Менеджер (только просмотр техники)</option>
            </select>
        </label>
    </div>

    <div id="loginFields">
        <div class="form-row">
            <label>Логин *
                <input type="text" name="username" value="<?= e($_POST['username'] ?? '') ?>">
            </label>
            <label>Пароль *
                <input type="text" name="password" placeholder="не короче 6 символов">
            </label>
        </div>
    </div>

    <div class="form-row">
        <label>Телефон
            <input type="text" name="phone" value="<?= e($_POST['phone'] ?? '') ?>">
        </label>
        <label>MAX ID <span class="hint">(id из лога бота, если уже отчитывался)</span>
            <input type="text" name="max_user_id" pattern="\d*" value="<?= e($_POST['max_user_id'] ?? '') ?>">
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
                        <input type="checkbox" name="object_ids[]" value="<?= (int) $o['id'] ?>">
                        <?= e($o['name']) ?>
                    </label>
                <?php endforeach; ?>
            </div>
            <p class="hint">Механик может вести несколько объектов. Слесарь обычно закреплён за одним.</p>
        <?php endif; ?>
    </div>

    <button type="submit" class="btn btn-primary">Создать</button>
</form>

<script>
(function () {
    var roleSelect = document.getElementById('roleSelect');
    var loginFields = document.getElementById('loginFields');
    var objectFields = document.getElementById('objectFields');
    if (!roleSelect) { return; }

    function sync() {
        var role = roleSelect.value;
        var needsLogin = role !== 'fitter';
        var needsObjects = (role === 'mechanic' || role === 'fitter');

        loginFields.style.display = needsLogin ? '' : 'none';
        objectFields.style.display = needsObjects ? '' : 'none';

        loginFields.querySelectorAll('input').forEach(function (input) {
            input.required = needsLogin;
            if (!needsLogin) { input.value = ''; }
        });
    }

    roleSelect.addEventListener('change', sync);
    sync();
})();
</script>

<?php require __DIR__ . '/includes/footer.php'; ?>
