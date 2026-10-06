-- У одного человека на практике бывает несколько аккаунтов/номеров MAX
-- (решение владельца 06.10.2026). users.max_user_id (1:1, UNIQUE) заменяется
-- таблицей «многие-к-одному»: один сотрудник сайта — несколько MAX ID.
-- Старое поле users.max_user_id не удаляется (историческая привязка
-- переносится в новую таблицу первой записью и продолжает действовать).
CREATE TABLE IF NOT EXISTS user_max_accounts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    max_user_id BIGINT UNSIGNED NOT NULL,
    label VARCHAR(100) NULL COMMENT 'для памяти — чей это номер, если не очевидно',
    added_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_max_user_id (max_user_id),
    CONSTRAINT fk_uma_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_uma_added_by FOREIGN KEY (added_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO user_max_accounts (user_id, max_user_id)
SELECT id, max_user_id FROM users WHERE max_user_id IS NOT NULL;
