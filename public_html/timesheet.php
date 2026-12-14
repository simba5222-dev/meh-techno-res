<?php
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
if (!has_full_access() && !is_mechanic()) {
    http_response_code(403);
    die('Доступ запрещён.');
}
$isFullAccess = has_full_access();

/** Отрисовать одну строку табеля (общая для механиков и слесарей) */
function render_timesheet_row(array $person, int $year, int $month, int $daysInMonth, array $grid, array $pendingGrid, array $daysWorked, array $rateSum): void
{
    $uid = (int) $person['id'];
    echo '<tr>';
    echo '<td class="timesheet-name-col"><a href="daily_report_history.php?user_id=' . $uid . '">' . e($person['full_name']) . '</a>' . vakhta_badge_html($person) . '</td>';
    for ($d = 1; $d <= $daysInMonth; $d++) {
        $cell = $grid[$uid][$d] ?? null;
        $pendingCount = $pendingGrid[$uid][$d] ?? 0;
        $cellClass = $cell ? ($pendingCount > 0 ? 'ts-pending' : ($cell['is_present'] ? 'ts-present' : 'ts-absent')) : 'ts-empty';
        // Отчёт сдан на следующий день (перенесён механиком с сегодня на
        // вчера) — пока предупредительная мера, ставка не трогается, только
        // цвет в табеле. Решение владельца 08.10.2026.
        $isLate = !empty($cell['late_reported']);
        if ($isLate) {
            $cellClass .= ' ts-late';
        }
        $dateStr = sprintf('%04d-%02d-%02d', $year, $month, $d);
        $rateCode = $cell['rate_fraction'] ?? 'full';
        $rateGlyph = ($cell && $cell['is_present']) ? ($rateCode === 'full' ? '1' : rate_fraction_glyph($rateCode)) : '';
        $mark = $cell ? ($cell['is_present'] ? '✓' : '×') : '';
        $cellTitle = $cell && $cell['is_present'] ? rate_fraction_label($rateCode) : '';
        if ($isLate) {
            $cellTitle = ($cellTitle ? $cellTitle . ' — ' : '') . 'отчёт сдан на следующий день';
        }
        if ($cell && $cell['summary']) {
            $cellTitle = $cellTitle ? ($cellTitle . ' — ' . $cell['summary']) : $cell['summary'];
        }
        echo '<td class="timesheet-cell ' . $cellClass . '" title="' . e($cellTitle) . '">';
        if ($cell) {
            echo '<a href="daily_report_view.php?user_id=' . $uid . '&date=' . $dateStr . '">';
            echo $mark . ($pendingCount > 1 ? ' (' . $pendingCount . ')' : '');
            if ($rateGlyph) {
                echo '<span class="ts-rate">' . e($rateGlyph) . '</span>';
            }
            echo '</a>';
        }
        echo '</td>';
    }
    echo '<td class="timesheet-total-col">' . (int) ($daysWorked[$uid] ?? 0) . '</td>';
    echo '<td class="timesheet-total-col">' . fmt_days($rateSum[$uid] ?? 0) . '</td>';
    echo '</tr>';
}

$pdo = db();

$year = (int) ($_GET['year'] ?? date('Y'));
$month = (int) ($_GET['month'] ?? date('n'));
if ($month < 1 || $month > 12) {
    $month = (int) date('n');
}
if ($year < 2000 || $year > 2100) {
    $year = (int) date('Y');
}

$firstDay = sprintf('%04d-%02d-01', $year, $month);
$daysInMonth = (int) date('t', strtotime($firstDay));
$lastDay = sprintf('%04d-%02d-%02d', $year, $month, $daysInMonth);

$mechanics = $pdo->query("SELECT id, full_name FROM users WHERE role = 'mechanic' AND is_active = 1 ORDER BY full_name")->fetchAll();

// Бригады: объекты, где есть хоть один механик — под каждым его слесари.
// Объект без единого механика сюда не попадает: распределять некого.
$crewObjects = $pdo->query(
    "SELECT DISTINCT o.id, o.name FROM objects o
       JOIN user_objects uo ON uo.object_id = o.id
       JOIN users u ON u.id = uo.user_id AND u.role = 'mechanic' AND u.is_active = 1
      WHERE o.is_active = 1
      ORDER BY o.name"
)->fetchAll();
foreach ($crewObjects as &$crewObj) {
    $crewObj['crew'] = object_crew((int) $crewObj['id']);
}
unset($crewObj);

// Слесари без бригады: не входят ни в crew, ни в unassigned ни одного
// объекта с механиком (сами либо не закреплены за объектом, либо их
// объект без единого механика).
$coveredFitterIds = [];
foreach ($crewObjects as $co) {
    foreach ($co['crew']['crew'] as $list) {
        foreach ($list as $f) {
            $coveredFitterIds[] = (int) $f['id'];
        }
    }
    foreach ($co['crew']['unassigned'] as $f) {
        $coveredFitterIds[] = (int) $f['id'];
    }
}
$allFitters = users_of_role('fitter');
$fittersWithoutBrigade = array_filter($allFitters, fn ($f) => !in_array((int) $f['id'], $coveredFitterIds, true));

$myObjectIds = $isFullAccess ? [] : user_object_ids((int) $user['id']);
$myCrewObjects = $isFullAccess ? [] : array_filter($crewObjects, fn ($co) => in_array((int) $co['id'], $myObjectIds, true));

$reportsStmt = $pdo->prepare(
    'SELECT dr.*, u.full_name FROM daily_reports dr JOIN users u ON u.id = dr.user_id
     WHERE dr.report_date BETWEEN ? AND ? ORDER BY dr.report_date DESC'
);
$reportsStmt->execute([$firstDay, $lastDay]);
$periodReports = $reportsStmt->fetchAll();

$grid = [];
foreach ($periodReports as $r) {
    $day = (int) substr($r['report_date'], 8, 2);
    $grid[(int) $r['user_id']][$day] = $r;
}

// Итог по месяцу на человека: сколько дней отработано (целым счётом) и
// сумма по доле ставки (та же формула, что в ЗП — нецелые дни считаются
// частями, а не целыми днями).
$daysWorked = [];
$rateSum = [];
foreach ($periodReports as $r) {
    if (!$r['is_present']) {
        continue;
    }
    $uid = (int) $r['user_id'];
    $daysWorked[$uid] = ($daysWorked[$uid] ?? 0) + 1;
    $rateSum[$uid] = ($rateSum[$uid] ?? 0) + rate_fraction_value($r['rate_fraction'] ?? 'full');
}

$pendingCountStmt = $pdo->prepare(
    "SELECT user_id, report_date, COUNT(*) AS pending_count
       FROM max_reports
      WHERE report_date BETWEEN ? AND ? AND review_status = 'pending'
      GROUP BY user_id, report_date"
);
$pendingCountStmt->execute([$firstDay, $lastDay]);
$pendingGrid = [];
foreach ($pendingCountStmt->fetchAll() as $p) {
    $day = (int) substr($p['report_date'], 8, 2);
    $pendingGrid[(int) $p['user_id']][$day] = (int) $p['pending_count'];
}

$monthNames = [1=>'Январь',2=>'Февраль',3=>'Март',4=>'Апрель',5=>'Май',6=>'Июнь',7=>'Июль',8=>'Август',9=>'Сентябрь',10=>'Октябрь',11=>'Ноябрь',12=>'Декабрь'];

$prevMonth = $month - 1; $prevYear = $year;
if ($prevMonth < 1) { $prevMonth = 12; $prevYear--; }
$nextMonth = $month + 1; $nextYear = $year;
if ($nextMonth > 12) { $nextMonth = 1; $nextYear++; }

require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
    <h1>Табель — <?= e($monthNames[$month]) ?> <?= $year ?></h1>
    <div class="filter-bar" style="margin:0;box-shadow:none;padding:0;border:none;background:none;">
        <a href="timesheet.php?year=<?= $prevYear ?>&month=<?= $prevMonth ?>" class="btn">← Пред. месяц</a>
        <a href="timesheet.php?year=<?= $nextYear ?>&month=<?= $nextMonth ?>" class="btn">След. месяц →</a>
    </div>
</div>

<?php if ($isFullAccess): ?>
<div class="table-wrap">
<table class="data-table timesheet-grid">
    <thead>
        <tr>
            <th class="timesheet-name-col">Механик</th>
            <?php for ($d = 1; $d <= $daysInMonth; $d++): ?>
                <th><?= $d ?></th>
            <?php endfor; ?>
            <th class="timesheet-total-col">Отработано</th>
            <th class="timesheet-total-col">Сумма по ставке</th>
        </tr>
    </thead>
    <tbody>
    <?php if (!$mechanics): ?>
        <tr><td colspan="<?= $daysInMonth + 3 ?>" class="empty-cell">Механики ещё не заведены.</td></tr>
    <?php endif; ?>
    <?php foreach ($mechanics as $m): ?>
        <?php render_timesheet_row($m, $year, $month, $daysInMonth, $grid, $pendingGrid, $daysWorked, $rateSum); ?>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<p class="hint">✓ — был на работе (мелкой цифрой — доля ставки, если не целая), × — не был, пусто — отчёт не подан.
Жёлтая ячейка — отчёт ещё не проверен. Клик по имени открывает все отчёты сотрудника, клик по ячейке — отчёт за день и его проверку.</p>
<?php endif; ?>

<h2>Слесари</h2>
<?php
// Для линейного механика — только свои объекты и только своя бригада
// внутри них, без чужих механиков и без «не распределённых».
$fitterObjects = $isFullAccess ? $crewObjects : $myCrewObjects;
?>
<?php if (!$fitterObjects): ?>
    <p class="hint"><?= $isFullAccess ? 'Пока нет ни одного объекта с закреплённым механиком.' : 'Вы не закреплены ни за одним объектом.' ?></p>
<?php endif; ?>
<?php foreach ($fitterObjects as $co): $crew = $co['crew']; ?>
    <h3><?= e($co['name']) ?></h3>
    <?php
        $mechanicsToShow = $isFullAccess ? $crew['mechanics'] : array_filter($crew['mechanics'], fn ($m) => (int) $m['id'] === (int) $user['id']);
    ?>
    <?php foreach ($mechanicsToShow as $m): $fitters = $crew['crew'][(int) $m['id']] ?? []; ?>
        <p class="hint">Бригада механика <?= e($m['full_name']) ?><?= vakhta_badge_html($m) ?></p>
        <div class="table-wrap">
        <table class="data-table timesheet-grid">
            <thead>
                <tr>
                    <th class="timesheet-name-col">Слесарь</th>
                    <?php for ($d = 1; $d <= $daysInMonth; $d++): ?>
                        <th><?= $d ?></th>
                    <?php endfor; ?>
                    <th class="timesheet-total-col">Отработано</th>
                    <th class="timesheet-total-col">Сумма по ставке</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$fitters): ?>
                <tr><td colspan="<?= $daysInMonth + 3 ?>" class="empty-cell">В этой бригаде пока нет слесарей.</td></tr>
            <?php endif; ?>
            <?php foreach ($fitters as $f): ?>
                <?php render_timesheet_row($f, $year, $month, $daysInMonth, $grid, $pendingGrid, $daysWorked, $rateSum); ?>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endforeach; ?>
    <?php if ($isFullAccess && $crew['unassigned']): ?>
        <p class="hint">Не распределены (<?= e($co['name']) ?>)</p>
        <div class="table-wrap">
        <table class="data-table timesheet-grid">
            <thead>
                <tr>
                    <th class="timesheet-name-col">Слесарь</th>
                    <?php for ($d = 1; $d <= $daysInMonth; $d++): ?><th><?= $d ?></th><?php endfor; ?>
                    <th class="timesheet-total-col">Отработано</th>
                    <th class="timesheet-total-col">Сумма по ставке</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($crew['unassigned'] as $f): ?>
                <?php render_timesheet_row($f, $year, $month, $daysInMonth, $grid, $pendingGrid, $daysWorked, $rateSum); ?>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
<?php endforeach; ?>

<?php if ($isFullAccess && $fittersWithoutBrigade): ?>
    <h3>Слесари без бригады</h3>
    <div class="table-wrap">
    <table class="data-table timesheet-grid">
        <thead>
            <tr>
                <th class="timesheet-name-col">Слесарь</th>
                <?php for ($d = 1; $d <= $daysInMonth; $d++): ?><th><?= $d ?></th><?php endfor; ?>
                <th class="timesheet-total-col">Отработано</th>
                <th class="timesheet-total-col">Сумма по ставке</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($fittersWithoutBrigade as $f): ?>
            <?php render_timesheet_row($f, $year, $month, $daysInMonth, $grid, $pendingGrid, $daysWorked, $rateSum); ?>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
<?php endif; ?>

<?php if ($isFullAccess): ?>
<h2>Бригады</h2>
<p class="hint">Кто из слесарей кому подчинён на объекте. Перетащите карточку слесаря к другому механику —
мышью или пальцем, либо выберите механика в списке под карточкой. «Не распределены» — слесари
на объекте, которым пока не назначили старшего.</p>
<?php if (!$crewObjects): ?>
    <p class="hint">Пока нет ни одного объекта с закреплённым механиком — бригадам тут не из чего сложиться.</p>
<?php endif; ?>
<?php foreach ($crewObjects as $co): $crew = $co['crew']; ?>
    <h3><?= e($co['name']) ?></h3>
    <div class="kanban crew-board" data-object-id="<?= (int) $co['id'] ?>" data-csrf="<?= e(csrf_token()) ?>">
        <?php foreach ($crew['mechanics'] as $m):
            $fitters = $crew['crew'][(int) $m['id']] ?? []; ?>
            <div class="kanban-col kanban-col-droppable" data-supervisor-id="<?= (int) $m['id'] ?>">
                <div class="kanban-col-head"><?= e($m['full_name']) ?><?= vakhta_badge_html($m) ?> <span class="count"><?= count($fitters) ?></span></div>
                <div class="kanban-col-body">
                    <?php if (!$fitters): ?>
                        <div class="kanban-empty">пусто</div>
                    <?php endif; ?>
                    <?php foreach ($fitters as $f): ?>
                        <div class="task-card fitter-card" data-fitter-id="<?= (int) $f['id'] ?>">
                            <div class="task-card-title"><?= e($f['full_name']) ?><?= vakhta_badge_html($f) ?></div>
                            <div class="task-card-move">
                                <select class="task-move-select fitter-move-select" data-fitter-id="<?= (int) $f['id'] ?>">
                                    <option value="">— выбрать механика —</option>
                                    <?php foreach ($crew['mechanics'] as $opt): ?>
                                        <option value="<?= (int) $opt['id'] ?>" <?= (int) $opt['id'] === (int) $m['id'] ? 'selected' : '' ?>><?= e($opt['full_name']) ?></option>
                                    <?php endforeach; ?>
                                    <option value="none">не распределён</option>
                                </select>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
        <div class="kanban-col kanban-col-droppable" data-supervisor-id="none">
            <div class="kanban-col-head">Не распределены <span class="count"><?= count($crew['unassigned']) ?></span></div>
            <div class="kanban-col-body">
                <?php if (!$crew['unassigned']): ?>
                    <div class="kanban-empty">пусто</div>
                <?php endif; ?>
                <?php foreach ($crew['unassigned'] as $f): ?>
                    <div class="task-card fitter-card" data-fitter-id="<?= (int) $f['id'] ?>">
                        <div class="task-card-title"><?= e($f['full_name']) ?><?= vakhta_badge_html($f) ?></div>
                        <div class="task-card-move">
                            <select class="task-move-select fitter-move-select" data-fitter-id="<?= (int) $f['id'] ?>">
                                <option value="" selected>— выбрать механика —</option>
                                <?php foreach ($crew['mechanics'] as $opt): ?>
                                    <option value="<?= (int) $opt['id'] ?>"><?= e($opt['full_name']) ?></option>
                                <?php endforeach; ?>
                                <option value="none">не распределён</option>
                            </select>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
<?php endforeach; ?>

<h2>Сформировать отчёт</h2>
<form method="get" action="reports.php" class="form-card">
    <input type="hidden" name="type" value="mechanic">
    <div class="people-checklist">
        <?php foreach ($mechanics as $m): ?>
            <label class="checkbox-label"><input type="checkbox" name="user_ids[]" value="<?= (int) $m['id'] ?>"> <?= e($m['full_name']) ?></label>
        <?php endforeach; ?>
    </div>
    <p class="hint">Никого не отметили — отчёт соберётся по всем механикам.</p>
    <div class="form-row">
        <label>С <input type="date" name="from" value="<?= e($firstDay) ?>"></label>
        <label>По <input type="date" name="to" value="<?= e($lastDay) ?>"></label>
    </div>
    <button type="submit" class="btn btn-primary">Сформировать</button>
</form>

<h2>Отчёты за период (<?= fmt_date($firstDay) ?> — <?= fmt_date($lastDay) ?>)</h2>
<div class="table-wrap">
<table class="data-table">
    <thead><tr><th>Дата</th><th>Механик</th><th>Присутствие</th><th>Доля ставки</th><th>Отчёт</th></tr></thead>
    <tbody>
    <?php if (!$periodReports): ?>
        <tr><td colspan="5" class="empty-cell">Отчётов за этот период нет.</td></tr>
    <?php endif; ?>
    <?php foreach ($periodReports as $r): ?>
        <tr data-href="daily_report_view.php?user_id=<?= (int) $r['user_id'] ?>&date=<?= e($r['report_date']) ?>">
            <td><?= fmt_date($r['report_date']) ?></td>
            <td><?= e($r['full_name']) ?></td>
            <td><span class="badge <?= $r['is_present'] ? 'badge-verified' : 'badge-rejected' ?>"><?= $r['is_present'] ? 'Был' : 'Не был' ?></span></td>
            <td><?= $r['is_present'] ? e(rate_fraction_label($r['rate_fraction'] ?? 'full')) : '—' ?></td>
            <td class="report-summary-cell"><?= $r['summary'] ? nl2br(e($r['summary'])) : '—' ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
