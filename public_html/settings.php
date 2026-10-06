<?php
/**
 * Хаб «Настройки» — редко нужные админские разделы собраны в одном месте,
 * чтобы не загромождать ими повседневное меню. Решение владельца 05.10.2026:
 * сюда же в будущем добавлять новые страницы настройки сайта.
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_admin();

$tiles = [
    ['href' => 'equipment.php', 'icon' => 'truck', 'title' => 'Парк техники', 'desc' => 'Список техники, добавление и редактирование единиц'],
    ['href' => 'users.php', 'icon' => 'users', 'title' => 'Сотрудники', 'desc' => 'Механики, слесари, доступы на сайт'],
    ['href' => 'statuses.php', 'icon' => 'tags', 'title' => 'Статусы задач', 'desc' => 'Справочник статусов и прав на их смену'],
];

require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
    <h1>Настройки</h1>
</div>
<div class="settings-grid">
    <?php foreach ($tiles as $t): ?>
        <a class="settings-tile" href="<?= e($t['href']) ?>">
            <?= nav_icon($t['icon']) ?>
            <div>
                <div class="settings-tile-title"><?= e($t['title']) ?></div>
                <div class="settings-tile-desc"><?= e($t['desc']) ?></div>
            </div>
        </a>
    <?php endforeach; ?>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
