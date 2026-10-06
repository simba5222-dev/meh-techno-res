<?php
/**
 * Назначить слесарю механика (или снять назначение) на объекте —
 * перетаскиванием карточки или выбором в списке в разделе «Бригады».
 * Принимает POST: object_id, fitter_id, supervisor_id (пусто — снять),
 * csrf_token. Отвечает JSON.
 */
require __DIR__ . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

function json_fail(string $message, int $code = 400): void
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

$user = current_user();
if (!$user) {
    json_fail('Сессия истекла, войдите заново.', 401);
}
if (!in_array($user['role'], ['admin', 'operations'], true)) {
    json_fail('Раздел доступен только главному механику и отделу эксплуатации.', 403);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_fail('Некорректный запрос.', 405);
}

$token = $_POST['csrf_token'] ?? '';
if (!$token || !hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    json_fail('Ошибка проверки формы. Обновите страницу.', 400);
}

$objectId = (int) ($_POST['object_id'] ?? 0);
$fitterId = (int) ($_POST['fitter_id'] ?? 0);
$supervisorRaw = trim((string) ($_POST['supervisor_id'] ?? ''));
$supervisorId = $supervisorRaw === '' ? null : (int) $supervisorRaw;

if (!$objectId || !$fitterId) {
    json_fail('Не переданы данные.');
}

// Слесарь обязан быть закреплён именно за этим объектом — иначе
// присвоение «подчинён механику с объекта, на котором его нет» потеряло
// бы смысл и развело бы данные.
$fitterRow = db()->prepare(
    "SELECT u.id FROM users u
     JOIN user_objects uo ON uo.user_id = u.id AND uo.object_id = ?
     WHERE u.id = ? AND u.role = 'fitter' AND u.is_active = 1"
);
$fitterRow->execute([$objectId, $fitterId]);
if (!$fitterRow->fetch()) {
    json_fail('Этот слесарь не закреплён за объектом.', 404);
}

if ($supervisorId !== null) {
    // Механик-начальник обязан быть на том же объекте — по той же причине.
    $mechRow = db()->prepare(
        "SELECT u.id FROM users u
         JOIN user_objects uo ON uo.user_id = u.id AND uo.object_id = ?
         WHERE u.id = ? AND u.role = 'mechanic' AND u.is_active = 1"
    );
    $mechRow->execute([$objectId, $supervisorId]);
    if (!$mechRow->fetch()) {
        json_fail('Этот механик не закреплён за объектом.', 404);
    }
}

try {
    set_fitter_supervisor($objectId, $fitterId, $supervisorId);
} catch (PDOException $ex) {
    // supervisor_id появляется миграцией archive/db-2026-10-06/ —
    // пока она не применена на хостинге, сохранить распределение нельзя.
    json_fail('В базе ещё нет поля для подчинения слесарей (нужна миграция БД).', 500);
}

echo json_encode(['ok' => true, 'fitter_id' => $fitterId, 'supervisor_id' => $supervisorId], JSON_UNESCAPED_UNICODE);
