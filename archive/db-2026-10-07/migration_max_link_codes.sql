-- Одноразовые коды привязки MAX-аккаунта (решение владельца 06.10.2026).
-- Подтверждение текстом в общем чате, а не кнопкой — inline-кнопки/callback
-- в MAX Bot API не проверены вживую. Текстовый код работает тем же, уже
-- рабочим, механизмом, что и триггер отчёта (settings.report_trigger в боте).
CREATE TABLE IF NOT EXISTS max_link_codes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    code VARCHAR(10) NOT NULL,
    created_by INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    used_by_max_user_id BIGINT UNSIGNED NULL,
    UNIQUE KEY uniq_code (code),
    CONSTRAINT fk_mlc_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_mlc_created_by FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
