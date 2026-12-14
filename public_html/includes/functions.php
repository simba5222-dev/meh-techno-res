<?php
/**
 * Общие вспомогательные функции.
 */

/**
 * Иконка пункта меню — простой линейный SVG, без внешних библиотек и шрифтов.
 * Код иконки — не пользовательский ввод, экранирование не нужно.
 */
function nav_icon(string $name): string
{
    $paths = [
        'dashboard' => '<path d="M3 11l9-7 9 7"/><path d="M5 10v10h14V10"/><path d="M9.5 20v-6h5v6"/>',
        'truck'     => '<rect x="2" y="8" width="12" height="9"/><path d="M14 11h4l4 4v2h-8z"/><circle cx="6" cy="19" r="2"/><circle cx="17" cy="19" r="2"/>',
        'pin'       => '<path d="M12 21s7-6.5 7-12a7 7 0 0 0-14 0c0 5.5 7 12 7 12z"/><circle cx="12" cy="9" r="2.5"/>',
        'tags'      => '<rect x="4" y="4" width="16" height="16" rx="3"/><line x1="8" y1="9" x2="16" y2="9"/><line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="12" y2="17"/>',
        'check-sq'  => '<rect x="4" y="4" width="16" height="16" rx="2"/><polyline points="8 12 11 15 16 9"/>',
        'calendar'  => '<rect x="3" y="5" width="18" height="16" rx="2"/><line x1="3" y1="10" x2="21" y2="10"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="16" y1="2" x2="16" y2="6"/>',
        'check-o'   => '<circle cx="12" cy="12" r="9"/><polyline points="8 12 11 15 16 9"/>',
        'chart'     => '<line x1="5" y1="20" x2="5" y2="12"/><line x1="12" y1="20" x2="12" y2="6"/><line x1="19" y1="20" x2="19" y2="15"/><line x1="3" y1="20" x2="21" y2="20"/>',
        'users'     => '<circle cx="9" cy="8" r="3"/><path d="M3 20c0-4 3-6 6-6s6 2 6 6"/><circle cx="17" cy="9" r="2.3"/><path d="M15.5 14c2.5 0 5 1.5 5.5 6h-3.5"/>',
        'gear'      => '<circle cx="12" cy="12" r="3.2"/><circle cx="12" cy="12" r="8"/><line x1="12" y1="2" x2="12" y2="5"/><line x1="12" y1="19" x2="12" y2="22"/><line x1="2" y1="12" x2="5" y2="12"/><line x1="19" y1="12" x2="22" y2="12"/>',
    ];
    $path = $paths[$name] ?? '';
    return '<svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" '
        . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $path . '</svg>';
}

/** Безопасный вывод строки в HTML */
function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}

/** CSRF-токен: получить (создать при необходимости) */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/** CSRF-токен: скрытое поле для формы */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

/** CSRF-токен: проверка при обработке POST-запроса */
function csrf_verify(): void
{
    $token = $_POST['csrf_token'] ?? '';
    if (!$token || !hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        http_response_code(400);
        die('Ошибка проверки формы (CSRF). Обновите страницу и попробуйте снова.');
    }
}

/** Редирект с последующим завершением скрипта */
function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

/** Положить flash-сообщение в сессию */
function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

/** Забрать и очистить flash-сообщения */
function get_flashes(): array
{
    $flashes = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $flashes;
}

/**
 * Все статусы задач из справочника, ключ — code.
 * Результат кэшируется в рамках запроса.
 */
function task_statuses_all(bool $onlyActive = true): array
{
    static $cache = [];
    $key = $onlyActive ? 'active' : 'all';

    if (isset($cache[$key])) {
        return $cache[$key];
    }

    $sql = 'SELECT * FROM task_statuses';
    if ($onlyActive) {
        $sql .= ' WHERE is_active = 1';
    }
    $sql .= ' ORDER BY sort_order, id';

    $rows = db()->query($sql)->fetchAll();
    $byCode = [];
    foreach ($rows as $row) {
        $byCode[$row['code']] = $row;
    }

    $cache[$key] = $byCode;
    return $byCode;
}

/** Один статус по коду (в том числе отключённый — чтобы старые задачи не ломались) */
function task_status_get(string $code): ?array
{
    $all = task_statuses_all(false);
    return $all[$code] ?? null;
}

/** Человекочитаемое название статуса */
function task_status_label(string $status): string
{
    $row = task_status_get($status);
    return $row ? $row['name'] : $status;
}

/** Inline-стиль бейджа под статус (цвета берутся из справочника) */
function task_status_style(string $status): string
{
    $row = task_status_get($status);
    if (!$row) {
        return '';
    }
    return 'background:' . $row['color_bg'] . ';color:' . $row['color_text'] . ';';
}

/**
 * Оставлено для совместимости со старой разметкой: класса больше нет,
 * оформление задаётся через task_status_style().
 */
function task_status_class(string $status): string
{
    return '';
}

/** Статус, в котором создаётся новая задача */
function task_status_initial(): string
{
    foreach (task_statuses_all() as $code => $row) {
        if ($row['is_initial']) {
            return $code;
        }
    }
    $all = task_statuses_all();
    return $all ? array_key_first($all) : 'new';
}

/** Коды завершающих статусов (задача считается закрытой) */
function final_status_codes(): array
{
    $codes = [];
    foreach (task_statuses_all(false) as $code => $row) {
        if ($row['is_final']) {
            $codes[] = $code;
        }
    }
    return $codes;
}

/**
 * SQL-условие «задача ещё в работе» для подстановки в запросы.
 * $alias — префикс таблицы, например 't' или ''.
 */
function sql_not_final(string $alias = ''): string
{
    $col = ($alias !== '' ? $alias . '.' : '') . 'status';
    $codes = final_status_codes();
    if (!$codes) {
        return '1=1';
    }
    $quoted = array_map(static fn ($c) => db()->quote($c), $codes);
    return $col . ' NOT IN (' . implode(',', $quoted) . ')';
}

/** Обратное условие — задача закрыта */
function sql_is_final(string $alias = ''): string
{
    $col = ($alias !== '' ? $alias . '.' : '') . 'status';
    $codes = final_status_codes();
    if (!$codes) {
        return '0=1';
    }
    $quoted = array_map(static fn ($c) => db()->quote($c), $codes);
    return $col . ' IN (' . implode(',', $quoted) . ')';
}

/** Статусы, в которые пользователь с данной ролью вправе перевести задачу */
function statuses_allowed_for_role(string $role): array
{
    $column = match ($role) {
        'admin', 'operations' => 'allow_admin',
        'mechanic' => 'allow_mechanic',
        'fitter' => 'allow_fitter',
        default => null,
    };

    if ($column === null) {
        return [];
    }

    $result = [];
    foreach (task_statuses_all() as $code => $row) {
        if ($row[$column]) {
            $result[$code] = $row;
        }
    }
    return $result;
}

/** Может ли роль перевести задачу в конкретный статус */
function can_set_status(string $role, string $code): bool
{
    return array_key_exists($code, statuses_allowed_for_role($role));
}

/** Человекочитаемые приоритеты */
function priority_label(string $priority): string
{
    return match ($priority) {
        'low' => 'Низкий',
        'normal' => 'Обычный',
        'high' => 'Высокий',
        'urgent' => 'Срочно',
        default => $priority,
    };
}

function priority_class(string $priority): string
{
    return match ($priority) {
        'low' => 'prio-low',
        'normal' => 'prio-normal',
        'high' => 'prio-high',
        'urgent' => 'prio-urgent',
        default => '',
    };
}

/** Человекочитаемый статус техники */
function equipment_status_label(string $status): string
{
    return match ($status) {
        'working' => 'В работе',
        'repair' => 'На ремонте',
        'idle' => 'Простой',
        default => $status,
    };
}

function equipment_status_class(string $status): string
{
    return match ($status) {
        'working' => 'badge-verified',
        'repair' => 'badge-rejected',
        'idle' => 'badge-new',
        default => '',
    };
}

/** Формат даты для отображения */
function fmt_date(?string $datetime): string
{
    if (!$datetime) {
        return '—';
    }
    $ts = strtotime($datetime);
    return $ts ? date('d.m.Y', $ts) : '—';
}

/** Формат даты и времени для отображения */
function fmt_datetime(?string $datetime): string
{
    if (!$datetime) {
        return '—';
    }
    $ts = strtotime($datetime);
    return $ts ? date('d.m.Y H:i', $ts) : '—';
}

/** Просрочена ли задача (есть срок, он прошёл, задача не закрыта) */
function task_is_overdue(array $task): bool
{
    if (empty($task['due_date'])) {
        return false;
    }
    $statusRow = task_status_get($task['status']);
    if ($statusRow && $statusRow['is_final']) {
        return false;
    }
    return strtotime($task['due_date']) < strtotime(date('Y-m-d'));
}

/**
 * Сохранить загруженные фотографии к задаче.
 * Возвращает массив: ['saved' => int, 'errors' => string[]]
 */
function save_task_photos(int $taskId, int $userId, array $filesInput): array
{
    $saved = 0;
    $errors = [];

    if (empty($filesInput['name'][0])) {
        return ['saved' => 0, 'errors' => []];
    }

    $allowedExt = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
    $targetDir = rtrim(UPLOAD_DIR, '/') . '/' . $taskId;

    if (!is_dir($targetDir)) {
        if (!mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
            return ['saved' => 0, 'errors' => ['Не удалось создать папку для загрузки файлов.']];
        }
    }

    $count = count($filesInput['name']);
    for ($i = 0; $i < $count; $i++) {
        if ($filesInput['error'][$i] === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($filesInput['error'][$i] !== UPLOAD_ERR_OK) {
            $errors[] = 'Ошибка загрузки файла «' . $filesInput['name'][$i] . '».';
            continue;
        }
        if ($filesInput['size'][$i] > MAX_UPLOAD_SIZE) {
            $errors[] = 'Файл «' . $filesInput['name'][$i] . '» превышает допустимый размер (10 МБ).';
            continue;
        }

        $ext = strtolower(pathinfo($filesInput['name'][$i], PATHINFO_EXTENSION));
        if (!in_array($ext, $allowedExt, true)) {
            $errors[] = 'Файл «' . $filesInput['name'][$i] . '»: недопустимый формат (разрешены JPG, PNG, WEBP, GIF).';
            continue;
        }

        $newName = bin2hex(random_bytes(8)) . '.' . $ext;
        $destPath = $targetDir . '/' . $newName;

        if (move_uploaded_file($filesInput['tmp_name'][$i], $destPath)) {
            $relativePath = UPLOAD_URL . '/' . $taskId . '/' . $newName;
            $stmt = db()->prepare('INSERT INTO task_photos (task_id, file_path, uploaded_by) VALUES (?,?,?)');
            $stmt->execute([$taskId, $relativePath, $userId]);
            $saved++;
        } else {
            $errors[] = 'Не удалось сохранить файл «' . $filesInput['name'][$i] . '».';
        }
    }

    return ['saved' => $saved, 'errors' => $errors];
}

/**
 * Сохранить фото/видео, присланные вместе с отчётом из чата MAX.
 * Возвращает массив: ['saved' => int, 'errors' => string[]]
 */
function save_max_report_files(int $reportId, array $filesInput): array
{
    $saved = 0;
    $errors = [];

    if (empty($filesInput['name'][0])) {
        return ['saved' => 0, 'errors' => []];
    }

    $imageExt = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
    $videoExt = ['mp4', 'mov', 'webm'];
    $targetDir = rtrim(UPLOAD_DIR, '/') . '/../max_reports/' . $reportId;

    if (!is_dir($targetDir)) {
        if (!mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
            return ['saved' => 0, 'errors' => ['Не удалось создать папку для загрузки файлов.']];
        }
    }

    $count = count($filesInput['name']);
    for ($i = 0; $i < $count; $i++) {
        if ($filesInput['error'][$i] === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($filesInput['error'][$i] !== UPLOAD_ERR_OK) {
            $errors[] = 'Ошибка загрузки файла «' . $filesInput['name'][$i] . '».';
            continue;
        }
        if ($filesInput['size'][$i] > MAX_UPLOAD_SIZE) {
            $errors[] = 'Файл «' . $filesInput['name'][$i] . '» превышает допустимый размер.';
            continue;
        }

        $ext = strtolower(pathinfo($filesInput['name'][$i], PATHINFO_EXTENSION));
        if (in_array($ext, $imageExt, true)) {
            $type = 'image';
        } elseif (in_array($ext, $videoExt, true)) {
            $type = 'video';
        } else {
            $errors[] = 'Файл «' . $filesInput['name'][$i] . '»: недопустимый формат.';
            continue;
        }

        $newName = bin2hex(random_bytes(8)) . '.' . $ext;
        $destPath = $targetDir . '/' . $newName;

        if (move_uploaded_file($filesInput['tmp_name'][$i], $destPath)) {
            $relativePath = 'uploads/max_reports/' . $reportId . '/' . $newName;
            $stmt = db()->prepare('INSERT INTO max_report_files (max_report_id, file_path, file_type) VALUES (?,?,?)');
            $stmt->execute([$reportId, $relativePath, $type]);
            $saved++;
        } else {
            $errors[] = 'Не удалось сохранить файл «' . $filesInput['name'][$i] . '».';
        }
    }

    return ['saved' => $saved, 'errors' => $errors];
}

/** Файлы, приложенные к сообщению-отчёту из MAX */
function max_report_files(int $reportId): array
{
    $stmt = db()->prepare('SELECT * FROM max_report_files WHERE max_report_id = ? ORDER BY id');
    $stmt->execute([$reportId]);
    return $stmt->fetchAll();
}

/**
 * Добавить строку в ежедневный отчёт пользователя за сегодня
 * (например, автоматическую отметку о выполненной задаче).
 * Если отчёта за сегодня ещё нет — создаёт его (считая, что раз задача
 * выполняется, значит человек присутствует на работе).
 */
function append_daily_report_note(int $userId, string $note): void
{
    $today = date('Y-m-d');
    $pdo = db();

    $stmt = $pdo->prepare('SELECT id, summary FROM daily_reports WHERE user_id = ? AND report_date = ?');
    $stmt->execute([$userId, $today]);
    $existing = $stmt->fetch();

    if ($existing) {
        $newSummary = trim(($existing['summary'] ?? '') !== '' ? $existing['summary'] . "\n" . $note : $note);
        $upd = $pdo->prepare('UPDATE daily_reports SET summary = ?, is_present = 1, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
        $upd->execute([$newSummary, $existing['id']]);
    } else {
        $ins = $pdo->prepare('INSERT INTO daily_reports (user_id, report_date, is_present, summary) VALUES (?, ?, 1, ?)');
        $ins->execute([$userId, $today, $note]);
    }
}

/** Доля ставки за день (для расчёта ЗП) — подпись */
function rate_fraction_label(string $code): string
{
    return match ($code) {
        'half' => '1/2',
        'two_thirds' => '2/3',
        'zero' => '0',
        default => 'целая ставка',
    };
}

/** Доля ставки за день — числовое значение для сложения в отчёте */
function rate_fraction_value(string $code): float
{
    return match ($code) {
        'half' => 0.5,
        'two_thirds' => 2 / 3,
        'zero' => 0.0,
        default => 1.0,
    };
}

/** Доля ставки — короткий значок для тесной ячейки табеля */
function rate_fraction_glyph(string $code): string
{
    return match ($code) {
        'half' => '½',
        'two_thirds' => '⅔',
        'zero' => '0',
        default => '',
    };
}

/** Все варианты доли ставки, код => подпись — для select */
function rate_fraction_options(): array
{
    return ['full' => 'Целая ставка', 'two_thirds' => '2/3', 'half' => '1/2', 'zero' => '0'];
}

/** Варианты вахтового графика, код => подпись — для select */
function vakhta_patterns(): array
{
    return [
        '30/15' => '30 вахта / 15 дом',
        '40/20' => '40 вахта / 20 дом',
        '60/30' => '60 вахта / 30 дом',
    ];
}

/**
 * Фаза вахтового цикла на дату (по умолчанию — сегодня). null — график ещё
 * не задан этому человеку. «В отпуске» здесь — межвахтовый отдых по
 * графику (решение владельца 08.10.2026), а не ежегодный отпуск: тот,
 * если понадобится вносить, живёт отдельным полем и на этот расчёт
 * не влияет.
 *
 * Кто кого сменяет на объекте — сознательно не считаем: владелец попросил
 * сперва продумать эту часть отдельно (08.10.2026), здесь только личный
 * цикл конкретного человека.
 */
function vakhta_status(?string $pattern, ?string $startDate, ?string $onDate = null): ?array
{
    if (!$pattern || !$startDate || !str_contains($pattern, '/')) {
        return null;
    }
    [$workDays, $restDays] = array_map('intval', explode('/', $pattern));
    $cycleLen = $workDays + $restDays;
    if ($cycleLen <= 0) {
        return null;
    }

    try {
        $start = new DateTimeImmutable($startDate);
        $on = $onDate !== null ? new DateTimeImmutable($onDate) : new DateTimeImmutable('today');
    } catch (Exception $ex) {
        return null;
    }

    if ($on < $start) {
        // График начинается в будущем — человек ещё не заступил.
        return [
            'on_shift' => false,
            'day_in_cycle' => 0,
            'phase_ends' => $startDate,
            'days_left' => (int) $on->diff($start)->days,
        ];
    }

    $daysPassed = (int) $start->diff($on)->days;
    $dayInCycle = $daysPassed % $cycleLen;
    $onShift = $dayInCycle < $workDays;
    $daysLeftInPhase = ($onShift ? $workDays : $cycleLen) - $dayInCycle;
    $phaseEnds = $on->modify("+$daysLeftInPhase days");

    return [
        'on_shift' => $onShift,
        'day_in_cycle' => $dayInCycle + 1, // сотруднику понятнее «день 5», а не «день 4»
        'phase_ends' => $phaseEnds->format('Y-m-d'),
        'days_left' => $daysLeftInPhase,
    ];
}

/**
 * Короткая метка вахтового статуса рядом с именем — для «Бригад» в табеле
 * (решение владельца 12.10.2026, минимальная версия «кто кого сменяет на
 * объекте»: без явной пары в базе, просто видно, кто сейчас на месте).
 * Пусто, если график не задан — не шумим там, где человек не на вахте.
 */
function vakhta_badge_html(array $person): string
{
    $status = vakhta_status($person['vakhta_pattern'] ?? null, $person['vakhta_start'] ?? null);
    if (!$status) {
        return '';
    }
    $label = $status['on_shift'] ? 'на вахте' : 'в отпуске до ' . fmt_date($status['phase_ends']);
    $class = $status['on_shift'] ? 'badge-verified' : 'badge-progress';
    return ' <span class="badge ' . $class . ' badge-sm">' . e($label) . '</span>';
}

/** Сумма дней (с учётом доли ставки) без лишних нулей после точки: 0, 10, 0.5, 0.33 */
function fmt_days(float $n): string
{
    return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.') ?: '0';
}

/** Человекочитаемый статус проверки ежедневного отчёта */
function daily_report_review_label(string $status): string
{
    return match ($status) {
        'pending' => 'На проверке',
        'approved' => 'Принято',
        'rejected' => 'Не принято',
        'partial' => 'Частично',
        default => $status,
    };
}

/** CSS-класс бейджа под статус проверки отчёта */
function daily_report_review_class(string $status): string
{
    return match ($status) {
        'approved' => 'badge-verified',
        'rejected' => 'badge-rejected',
        'partial' => 'badge-progress',
        default => 'badge-new',
    };
}

/**
 * Записать изменение отчёта за день в историю — кто поменял долю ставки
 * и/или вердикт проверки, с чего на что. Любой из четырёх old/new-парам.
 * можно не передавать (null), если эта часть в этом изменении не трогалась.
 *
 * Нужна таблица daily_report_log — миграция
 * archive/db-2026-10-06/migration_daily_report_log.sql. Пока её нет на
 * хостинге, тихо ничего не пишет (тот же приём, что у rate_fraction) —
 * история просто не ведётся, но сама правка отчёта не падает из-за этого.
 */
function log_daily_report_change(
    int $userId,
    string $reportDate,
    int $changedBy,
    ?string $oldRate,
    ?string $newRate,
    ?string $oldReviewStatus,
    ?string $newReviewStatus,
    string $comment = ''
): void {
    try {
        $stmt = db()->prepare(
            'INSERT INTO daily_report_log
                (user_id, report_date, changed_by, old_rate_fraction, new_rate_fraction,
                 old_review_status, new_review_status, comment)
             VALUES (?,?,?,?,?,?,?,?)'
        );
        $stmt->execute([
            $userId, $reportDate, $changedBy, $oldRate, $newRate,
            $oldReviewStatus, $newReviewStatus, $comment ?: null,
        ]);
    } catch (PDOException $ex) {
        // daily_report_log появляется миграцией — до неё историю не ведём.
    }
}

/** История изменений отчёта за день, новые сверху. [] если таблицы ещё нет. */
function daily_report_log(int $userId, string $reportDate): array
{
    try {
        $stmt = db()->prepare(
            'SELECT l.*, u.full_name AS changed_by_name
               FROM daily_report_log l JOIN users u ON u.id = l.changed_by
              WHERE l.user_id = ? AND l.report_date = ?
              ORDER BY l.created_at DESC'
        );
        $stmt->execute([$userId, $reportDate]);
        return $stmt->fetchAll();
    } catch (PDOException $ex) {
        return [];
    }
}

/** Все MAX-аккаунты, привязанные к сотруднику (их может быть несколько) */
function user_max_accounts(int $userId): array
{
    try {
        $stmt = db()->prepare('SELECT * FROM user_max_accounts WHERE user_id = ? ORDER BY created_at');
        $stmt->execute([$userId]);
        return $stmt->fetchAll();
    } catch (PDOException $ex) {
        return [];
    }
}

/** Привязать ещё один MAX ID к сотруднику. false — если ID уже занят кем-то другим. */
function add_user_max_account(int $userId, string $maxUserId, ?int $addedBy = null, ?string $label = null): bool
{
    try {
        $stmt = db()->prepare('INSERT INTO user_max_accounts (user_id, max_user_id, label, added_by) VALUES (?,?,?,?)');
        $stmt->execute([$userId, $maxUserId, $label, $addedBy]);
        return true;
    } catch (PDOException $ex) {
        return false;
    }
}

/** Отвязать MAX-аккаунт по id записи в user_max_accounts */
function remove_user_max_account(int $id): void
{
    db()->prepare('DELETE FROM user_max_accounts WHERE id = ?')->execute([$id]);
}

/**
 * Нормализовать телефон к виду 7XXXXXXXXXX (только цифры) — не ключ для
 * автоматической склейки дублей, а подсказка админу при ручном поиске по
 * телефону (формат ввода не контролируется — могут быть любые +7/8/скобки).
 */
function normalize_phone(?string $phone): ?string
{
    if ($phone === null || trim($phone) === '') {
        return null;
    }
    $digits = preg_replace('/\D+/', '', $phone);
    if ($digits === '') {
        return null;
    }
    if (strlen($digits) === 11 && $digits[0] === '8') {
        $digits = '7' . substr($digits, 1);
    } elseif (strlen($digits) === 10) {
        $digits = '7' . $digits;
    }
    return $digits;
}

/** Сгенерировать одноразовый код привязки MAX-аккаунта (срок — 30 минут) */
function create_max_link_code(int $userId, int $createdBy): ?string
{
    $code = (string) random_int(100000, 999999);
    try {
        $stmt = db()->prepare(
            'INSERT INTO max_link_codes (user_id, code, created_by, expires_at) VALUES (?,?,?, DATE_ADD(NOW(), INTERVAL 30 MINUTE))'
        );
        $stmt->execute([$userId, $code, $createdBy]);
        return $code;
    } catch (PDOException $ex) {
        // max_link_codes появляется миграцией archive/db-2026-10-07/migration_max_link_codes.sql.
        return null;
    }
}

/**
 * Погасить код привязки — вызывается из bot_api.php, когда слесарь/механик
 * присылает код в чат MAX. Возвращает ['ok'=>bool, 'user'=>array|null, 'error'=>string|null].
 */
function consume_max_link_code(string $code, string $maxUserId): array
{
    $pdo = db();
    try {
        $stmt = $pdo->prepare('SELECT * FROM max_link_codes WHERE code = ? AND used_at IS NULL AND expires_at > NOW()');
        $stmt->execute([$code]);
    } catch (PDOException $ex) {
        // max_link_codes появляется миграцией archive/db-2026-10-07/migration_max_link_codes.sql.
        return ['ok' => false, 'user' => null, 'error' => 'not_ready'];
    }
    $row = $stmt->fetch();
    if (!$row) {
        return ['ok' => false, 'user' => null, 'error' => 'code_invalid_or_expired'];
    }

    if (!add_user_max_account((int) $row['user_id'], $maxUserId, (int) $row['created_by'])) {
        return ['ok' => false, 'user' => null, 'error' => 'max_id_already_linked'];
    }

    $pdo->prepare('UPDATE max_link_codes SET used_at = NOW(), used_by_max_user_id = ? WHERE id = ?')
        ->execute([$maxUserId, $row['id']]);

    $u = $pdo->prepare('SELECT * FROM users WHERE id = ?');
    $u->execute([$row['user_id']]);
    return ['ok' => true, 'user' => $u->fetch(), 'error' => null];
}

/** Человекочитаемое название роли */
function role_label(string $role): string
{
    return match ($role) {
        'admin' => 'Главный механик',
        'operations' => 'Отдел эксплуатации',
        'mechanic' => 'Механик участка',
        'fitter' => 'Слесарь',
        'manager' => 'Менеджер',
        default => $role,
    };
}

/** Список объектов (участков). По умолчанию только активные. */
function objects_list(bool $onlyActive = true): array
{
    $sql = 'SELECT * FROM objects';
    if ($onlyActive) {
        $sql .= ' WHERE is_active = 1';
    }
    $sql .= ' ORDER BY name';
    return db()->query($sql)->fetchAll();
}

/** Один объект по id */
function object_get(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM objects WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** id объектов, за которыми закреплён пользователь */
function user_object_ids(int $userId): array
{
    $stmt = db()->prepare('SELECT object_id FROM user_objects WHERE user_id = ?');
    $stmt->execute([$userId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/** Названия объектов пользователя одной строкой (для таблиц) */
/**
 * Подсказка о возможном дубле для карточки, созданной автоматически через
 * MAX (users.auto_created=1): ищет активных сотрудников без привязки MAX,
 * чьё ФИО пересекается хотя бы одним словом от 3 символов. Это подсказка
 * для ручной проверки, не автоматическое слияние.
 */
function similar_unlinked_names(string $fullName, int $excludeUserId): array
{
    $words = array_filter(
        preg_split('/\s+/', mb_strtolower(trim($fullName))),
        fn ($w) => mb_strlen($w) >= 3
    );
    if (!$words) {
        return [];
    }

    try {
        $stmt = db()->prepare(
            "SELECT u.id, u.full_name FROM users u
             LEFT JOIN user_max_accounts uma ON uma.user_id = u.id
             WHERE u.id != ? AND u.is_active = 1 AND u.role IN ('mechanic','fitter') AND uma.id IS NULL"
        );
        $stmt->execute([$excludeUserId]);
    } catch (PDOException $ex) {
        return [];
    }

    $matches = [];
    foreach ($stmt->fetchAll() as $row) {
        $otherWords = array_filter(
            preg_split('/\s+/', mb_strtolower(trim($row['full_name']))),
            fn ($w) => mb_strlen($w) >= 3
        );
        if (array_intersect($words, $otherWords)) {
            $matches[] = $row['full_name'];
        }
    }
    return $matches;
}

function user_objects_label(int $userId): string
{
    $stmt = db()->prepare(
        'SELECT o.name FROM user_objects uo JOIN objects o ON o.id = uo.object_id
         WHERE uo.user_id = ? ORDER BY o.name'
    );
    $stmt->execute([$userId]);
    $names = $stmt->fetchAll(PDO::FETCH_COLUMN);
    return $names ? implode(', ', $names) : '—';
}

/**
 * Переписать закрепление пользователя за объектами.
 * $objectIds — массив id; пустой массив снимает все привязки.
 *
 * Трогает только разницу, как и set_object_members() — та же причина:
 * слепое «удалить всё и вставить заново» стирало бы у слесаря, на
 * объектах, где его состав не менялся, то, какому механику он подчинён
 * (user_objects.supervisor_id) — хотя правили-то, например, просто
 * телефон в этой же форме.
 */
function set_user_objects(int $userId, array $objectIds): void
{
    $pdo = db();
    $objectIds = array_values(array_unique(array_filter(array_map('intval', $objectIds))));

    $existingStmt = $pdo->prepare('SELECT object_id FROM user_objects WHERE user_id = ?');
    $existingStmt->execute([$userId]);
    $existing = array_map('intval', $existingStmt->fetchAll(PDO::FETCH_COLUMN));

    $toRemove = array_diff($existing, $objectIds);
    $toAdd = array_diff($objectIds, $existing);

    if ($toRemove) {
        $placeholders = implode(',', array_fill(0, count($toRemove), '?'));
        $pdo->prepare("DELETE FROM user_objects WHERE user_id = ? AND object_id IN ($placeholders)")
            ->execute(array_merge([$userId], array_values($toRemove)));
    }

    if ($toAdd) {
        $ins = $pdo->prepare('INSERT IGNORE INTO user_objects (user_id, object_id) VALUES (?,?)');
        foreach ($toAdd as $objectId) {
            $ins->execute([$userId, $objectId]);
        }
    }
}

/**
 * Переписать состав людей на объекте — механиков и слесарей разом.
 * $userIds — массив id; пустой массив снимает всех. В отличие от
 * set_user_objects() (та переписывает объекты одного человека), эта
 * трогает только строки с данным object_id — закрепление этих же людей
 * за другими объектами не задевается.
 *
 * Трогает только разницу (добавляет новых, убирает снятых), а не
 * «удалить всё и вставить заново» — иначе у уже закреплённых слесарей
 * стёрлось бы, какому механику они подчинены (user_objects.supervisor_id,
 * см. set_fitter_supervisor()), просто от сохранения этой же формы без
 * единой реальной правки состава.
 */
function set_object_members(int $objectId, array $userIds): void
{
    $pdo = db();
    $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));

    $existingStmt = $pdo->prepare('SELECT user_id FROM user_objects WHERE object_id = ?');
    $existingStmt->execute([$objectId]);
    $existing = array_map('intval', $existingStmt->fetchAll(PDO::FETCH_COLUMN));

    $toRemove = array_diff($existing, $userIds);
    $toAdd = array_diff($userIds, $existing);

    if ($toRemove) {
        $placeholders = implode(',', array_fill(0, count($toRemove), '?'));
        $pdo->prepare("DELETE FROM user_objects WHERE object_id = ? AND user_id IN ($placeholders)")
            ->execute(array_merge([$objectId], array_values($toRemove)));
    }

    if ($toAdd) {
        $ins = $pdo->prepare('INSERT IGNORE INTO user_objects (user_id, object_id) VALUES (?,?)');
        foreach ($toAdd as $userId) {
            $ins->execute([$userId, $objectId]);
        }
    }
}

/**
 * Переписать технику на объекте. Снятая техника не удаляется и не
 * архивируется — просто теряет привязку (object_id = NULL), как и раньше
 * у «свободной» техники. Техника, добавленная здесь, переезжает на этот
 * объект с любого другого, где она значилась.
 */
function set_object_equipment(int $objectId, array $equipmentIds): void
{
    $pdo = db();
    $clear = $pdo->prepare('UPDATE equipment SET object_id = NULL WHERE object_id = ?');
    $clear->execute([$objectId]);

    $equipmentIds = array_values(array_filter(array_map('intval', $equipmentIds)));
    if (!$equipmentIds) {
        return;
    }

    $placeholders = implode(',', array_fill(0, count($equipmentIds), '?'));
    $upd = $pdo->prepare("UPDATE equipment SET object_id = ? WHERE id IN ($placeholders)");
    $upd->execute(array_merge([$objectId], $equipmentIds));
}

/**
 * Бригады объекта: механики, под каждым — его слесари, и отдельно
 * слесари без назначенного механика («не распределены»). Для раздела
 * «Бригады» в табеле (решение владельца 06.10.2026).
 *
 * Нужна колонка user_objects.supervisor_id — миграция
 * archive/db-2026-10-06/migration_fitter_supervisor.sql. Пока её не
 * применили на хостинге, просто показывает всех слесарей
 * нераспределёнными, не падая (тот же приём, что у rate_fraction).
 */
function object_crew(int $objectId): array
{
    $mechanics = users_of_role('mechanic', $objectId);
    $fitters = users_of_role('fitter', $objectId);

    $supervisorByFitter = [];
    try {
        $stmt = db()->prepare('SELECT user_id, supervisor_id FROM user_objects WHERE object_id = ?');
        $stmt->execute([$objectId]);
        foreach ($stmt->fetchAll() as $row) {
            $supervisorByFitter[(int) $row['user_id']] = $row['supervisor_id'] !== null ? (int) $row['supervisor_id'] : null;
        }
    } catch (PDOException $ex) {
        // supervisor_id появляется миграцией — до неё все слесари нераспределены.
    }

    $crew = [];
    foreach ($mechanics as $m) {
        $crew[(int) $m['id']] = [];
    }

    $unassigned = [];
    foreach ($fitters as $f) {
        $supervisorId = $supervisorByFitter[(int) $f['id']] ?? null;
        if ($supervisorId !== null && array_key_exists($supervisorId, $crew)) {
            $crew[$supervisorId][] = $f;
        } else {
            $unassigned[] = $f;
        }
    }

    return ['mechanics' => $mechanics, 'crew' => $crew, 'unassigned' => $unassigned];
}

/**
 * Отметить, какому механику подчинён слесарь на этом объекте.
 * $supervisorId = null снимает назначение — слесарь падает в
 * «не распределён». Принадлежность объекту и права проверяет вызывающий
 * код, см. fitter_supervisor_update.php — здесь только само присвоение.
 */
function set_fitter_supervisor(int $objectId, int $fitterId, ?int $supervisorId): void
{
    $stmt = db()->prepare('UPDATE user_objects SET supervisor_id = ? WHERE object_id = ? AND user_id = ?');
    $stmt->execute([$supervisorId, $objectId, $fitterId]);
}

/**
 * Активные пользователи заданной роли, закреплённые за объектом.
 * Если $objectId не указан — все активные пользователи этой роли.
 */
function users_of_role(string $role, ?int $objectId = null): array
{
    if ($objectId) {
        $stmt = db()->prepare(
            'SELECT u.* FROM users u
             JOIN user_objects uo ON uo.user_id = u.id AND uo.object_id = ?
             WHERE u.role = ? AND u.is_active = 1
             ORDER BY u.full_name'
        );
        $stmt->execute([$objectId, $role]);
        return $stmt->fetchAll();
    }

    $stmt = db()->prepare('SELECT * FROM users WHERE role = ? AND is_active = 1 ORDER BY full_name');
    $stmt->execute([$role]);
    return $stmt->fetchAll();
}

/**
 * Сменить статус задачи: пишет tasks.status, историю, при необходимости
 * закрывает задачу и добавляет строку в ежедневный отчёт исполнителя.
 * Права должны быть проверены вызывающим кодом.
 * Возвращает true при успехе, бросает исключение при ошибке БД.
 */
function change_task_status(array $task, string $newStatus, array $actor, string $comment = ''): bool
{
    $statusRow = task_status_get($newStatus);
    if (!$statusRow) {
        return false;
    }

    $taskId = (int) $task['id'];
    $pdo = db();
    $pdo->beginTransaction();

    try {
        if ($statusRow['is_final']) {
            $upd = $pdo->prepare('UPDATE tasks SET status=?, closed_at=? WHERE id=?');
            $upd->execute([$newStatus, date('Y-m-d H:i:s'), $taskId]);
        } else {
            $upd = $pdo->prepare('UPDATE tasks SET status=?, closed_at=NULL WHERE id=?');
            $upd->execute([$newStatus, $taskId]);
        }

        $hist = $pdo->prepare(
            'INSERT INTO task_history (task_id, user_id, old_status, new_status, comment) VALUES (?,?,?,?,?)'
        );
        $hist->execute([$taskId, $actor['id'], $task['status'], $newStatus, $comment !== '' ? $comment : null]);

        if ($statusRow['writes_report']) {
            $noteLine = 'Задача #' . $taskId . ' «' . $task['title'] . '»';
            $eqList = task_equipment($taskId);
            if ($eqList) {
                $noteLine .= ' (' . implode(', ', array_column($eqList, 'inventory_number')) . ')';
            }
            $noteLine .= ' — ' . mb_strtolower($statusRow['name']) . '.';
            if ($comment !== '') {
                $noteLine .= ' ' . $comment;
            }

            // Строка попадает в отчёт исполнителей-слесарей, если они назначены,
            // иначе — в отчёт того, кто сменил статус.
            $recipients = task_assignee_ids($taskId);
            if (!$recipients) {
                $recipients = [(int) $actor['id']];
            }
            foreach ($recipients as $recipientId) {
                append_daily_report_note($recipientId, $noteLine);
            }
        }

        $pdo->commit();
        return true;
    } catch (Exception $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

/** id слесарей, назначенных на задачу */
function task_assignee_ids(int $taskId): array
{
    $stmt = db()->prepare('SELECT user_id FROM task_assignees WHERE task_id = ?');
    $stmt->execute([$taskId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/** Слесари, назначенные на задачу, с именами */
function task_assignees(int $taskId): array
{
    $stmt = db()->prepare(
        'SELECT u.id, u.full_name FROM task_assignees ta
         JOIN users u ON u.id = ta.user_id
         WHERE ta.task_id = ? ORDER BY u.full_name'
    );
    $stmt->execute([$taskId]);
    return $stmt->fetchAll();
}

/** Переписать список слесарей на задаче */
function set_task_assignees(int $taskId, array $userIds, int $assignedBy): void
{
    $pdo = db();
    $del = $pdo->prepare('DELETE FROM task_assignees WHERE task_id = ?');
    $del->execute([$taskId]);

    if (!$userIds) {
        return;
    }

    $ins = $pdo->prepare('INSERT IGNORE INTO task_assignees (task_id, user_id, assigned_by) VALUES (?,?,?)');
    foreach ($userIds as $userId) {
        $userId = (int) $userId;
        if ($userId > 0) {
            $ins->execute([$taskId, $userId, $assignedBy]);
        }
    }
}

/**
 * Задачи, у которых срок (due_date) выпадает на этот день, и человек в них
 * задействован — как механик-исполнитель или как слесарь (task_assignees).
 * Для раздела «Задачи на этот день» в daily_report_view.php — план на день,
 * не трогает task_is_overdue() (та сравнивает due_date с текущей датой,
 * а не с датой страницы).
 */
function tasks_due_for_user_on(int $userId, string $date): array
{
    $stmt = db()->prepare(
        'SELECT DISTINCT t.*
           FROM tasks t
           LEFT JOIN task_assignees ta ON ta.task_id = t.id AND ta.user_id = ?
          WHERE t.due_date = ? AND (t.assignee_id = ? OR ta.user_id IS NOT NULL)
          ORDER BY FIELD(t.priority,\'urgent\',\'high\',\'normal\',\'low\')'
    );
    $stmt->execute([$userId, $date, $userId]);
    return $stmt->fetchAll();
}

/**
 * Фактические события по задачам этого человека в этот день (смены
 * статуса) — та же логика получателей, что в append_daily_report_note():
 * сам менял статус, либо назначен слесарем на задачу, по которой статус
 * менялся.
 */
function task_events_for_user_on(int $userId, string $date): array
{
    $stmt = db()->prepare(
        'SELECT DISTINCT h.id, h.task_id, h.old_status, h.new_status, h.comment, h.created_at, t.title
           FROM task_history h
           JOIN tasks t ON t.id = h.task_id
           LEFT JOIN task_assignees ta ON ta.task_id = h.task_id AND ta.user_id = ?
          WHERE DATE(h.created_at) = ? AND (h.user_id = ? OR ta.user_id IS NOT NULL)
          ORDER BY h.created_at'
    );
    $stmt->execute([$userId, $date, $userId]);
    return $stmt->fetchAll();
}

/** Техника, привязанная к задаче (задача может быть без техники вовсе) */
function task_equipment(int $taskId): array
{
    try {
        $stmt = db()->prepare(
            'SELECT e.id, e.inventory_number, e.name FROM task_equipment te
             JOIN equipment e ON e.id = te.equipment_id
             WHERE te.task_id = ? ORDER BY e.name'
        );
        $stmt->execute([$taskId]);
        return $stmt->fetchAll();
    } catch (PDOException $ex) {
        // task_equipment появляется миграцией archive/db-2026-10-07/migration_task_equipment.sql.
        return [];
    }
}

/** Переписать список техники на задаче (полная замена, как set_task_assignees) */
function set_task_equipment(int $taskId, array $equipmentIds): void
{
    try {
        $pdo = db();
        $del = $pdo->prepare('DELETE FROM task_equipment WHERE task_id = ?');
        $del->execute([$taskId]);

        $equipmentIds = array_values(array_unique(array_filter(array_map('intval', $equipmentIds))));
        if (!$equipmentIds) {
            return;
        }

        $ins = $pdo->prepare('INSERT IGNORE INTO task_equipment (task_id, equipment_id) VALUES (?,?)');
        foreach ($equipmentIds as $equipmentId) {
            $ins->execute([$taskId, $equipmentId]);
        }
    } catch (PDOException $ex) {
        // task_equipment появляется миграцией archive/db-2026-10-07/migration_task_equipment.sql —
        // без неё выбор техники в задаче просто не сохраняется, страница не должна падать.
    }
}
