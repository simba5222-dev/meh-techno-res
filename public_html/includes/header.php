<?php
/** Ожидается, что $user = current_user() уже определена вызывающей страницей. */
$user = $user ?? current_user();
$currentPage = basename($_SERVER['SCRIPT_NAME']);
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= e(APP_NAME) ?></title>
<link rel="stylesheet" href="assets/style.css?v=<?= @filemtime(__DIR__ . '/../assets/style.css') ?: time() ?>">
<link rel="stylesheet" href="assets/board.css?v=<?= @filemtime(__DIR__ . '/../assets/board.css') ?: time() ?>">
</head>
<body>
<?php if ($user): ?>
<div class="app">
  <aside class="sidebar">
    <?php
        $homeHref = match ($user['role']) {
            'admin', 'operations' => 'dashboard.php',
            'manager' => 'equipment.php',
            default => 'tasks.php',
        };
    ?>
    <a href="<?= e($homeHref) ?>" class="brand" title="На главную">
        <span class="brand-plate"><img class="brand-logo" src="assets/logo-techno-res.png" alt="<?= e(BRAND_PREFIX . BRAND_SUFFIX) ?>"></span>
    </a>
    <nav id="mainNav">
        <?php if (has_full_access()): ?>
            <a href="tasks.php" class="<?= in_array($currentPage, ['tasks.php','task_view.php','task_create.php','task_edit.php']) ? 'active' : '' ?>"><?= nav_icon('check-sq') ?>Задачи</a>
            <a href="timesheet.php" class="<?= in_array($currentPage, ['timesheet.php','daily_report_history.php']) ? 'active' : '' ?>"><?= nav_icon('calendar') ?>Табель</a>
            <a href="vakhta.php" class="<?= $currentPage === 'vakhta.php' ? 'active' : '' ?>"><?= nav_icon('users') ?>Вахта</a>
            <a href="report_today.php" class="<?= $currentPage === 'report_today.php' ? 'active' : '' ?>"><?= nav_icon('check-o') ?>Проверка отчётов</a>
            <div class="nav-group-label">Управление</div>
            <a href="objects.php" class="<?= $currentPage === 'objects.php' ? 'active' : '' ?>"><?= nav_icon('pin') ?>Объекты</a>
            <a href="reports.php" class="<?= $currentPage === 'reports.php' ? 'active' : '' ?>"><?= nav_icon('chart') ?>Отчёты</a>
            <a href="settings.php" class="<?= in_array($currentPage, ['settings.php','equipment.php','equipment_view.php','equipment_edit.php','users.php','user_edit.php','statuses.php']) ? 'active' : '' ?>"><?= nav_icon('gear') ?>Настройки</a>
        <?php elseif ($user['role'] === 'manager'): ?>
            <a href="equipment.php" class="<?= in_array($currentPage, ['equipment.php','equipment_view.php']) ? 'active' : '' ?>"><?= nav_icon('truck') ?>Парк техники</a>
        <?php elseif ($user['role'] === 'mechanic'): ?>
            <a href="tasks.php" class="<?= in_array($currentPage, ['tasks.php','task_view.php','task_create.php','task_edit.php']) ? 'active' : '' ?>"><?= nav_icon('check-sq') ?>Мои задачи</a>
            <a href="timesheet.php" class="<?= $currentPage === 'timesheet.php' ? 'active' : '' ?>"><?= nav_icon('calendar') ?>Табель</a>
            <a href="vakhta.php" class="<?= $currentPage === 'vakhta.php' ? 'active' : '' ?>"><?= nav_icon('users') ?>Вахта</a>
            <a href="report_today.php" class="<?= $currentPage === 'report_today.php' ? 'active' : '' ?>"><?= nav_icon('check-o') ?>Мой отчёт</a>
            <a href="equipment.php" class="<?= in_array($currentPage, ['equipment.php','equipment_view.php']) ? 'active' : '' ?>"><?= nav_icon('truck') ?>Парк техники</a>
        <?php else: ?>
            <a href="tasks.php" class="<?= in_array($currentPage, ['tasks.php','task_view.php']) ? 'active' : '' ?>"><?= nav_icon('check-sq') ?>Мои задачи</a>
            <a href="report_today.php" class="<?= $currentPage === 'report_today.php' ? 'active' : '' ?>"><?= nav_icon('calendar') ?>Мой отчёт</a>
            <a href="equipment.php" class="<?= in_array($currentPage, ['equipment.php','equipment_view.php']) ? 'active' : '' ?>"><?= nav_icon('truck') ?>Парк техники</a>
        <?php endif; ?>
    </nav>
    <div class="userbox">
        <span class="userbox-info"><b><?= e($user['full_name']) ?></b><br>
        <?= e(role_label($user['role'])) ?></span>
        <a href="logout.php" class="userbox-logout">Выйти</a>
    </div>
  </aside>
  <main class="main">
<?php endif; ?>
<div class="container">
<?php foreach (get_flashes() as $f): ?>
    <div class="flash flash-<?= e($f['type']) ?>"><?= e($f['message']) ?></div>
<?php endforeach; ?>
