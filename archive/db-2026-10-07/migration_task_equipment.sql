-- Задача может быть привязана к нескольким единицам техники, либо вообще
-- без техники (например, «составить отчёт за прошлый месяц» — решение
-- владельца 06.10.2026). tasks.equipment_id больше не используется новым
-- кодом — исторические данные переносим в task_equipment и оставляем
-- старую колонку как есть (не трогаем и не удаляем).

CREATE TABLE IF NOT EXISTS task_equipment (
    task_id INT UNSIGNED NOT NULL,
    equipment_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (task_id, equipment_id),
    CONSTRAINT fk_task_equipment_task FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE,
    CONSTRAINT fk_task_equipment_equipment FOREIGN KEY (equipment_id) REFERENCES equipment(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO task_equipment (task_id, equipment_id)
SELECT id, equipment_id FROM tasks WHERE equipment_id IS NOT NULL;

ALTER TABLE tasks MODIFY equipment_id INT UNSIGNED NULL;
