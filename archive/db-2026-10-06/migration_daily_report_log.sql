-- История изменений отчёта: кто и когда поменял долю ставки или вердикт
-- проверки (решение владельца 06.10.2026 — сейчас видно только последнее
-- значение, а не то, что было до него и кто поменял).
-- NULL в old/new_* значит «эту часть в этом изменении не трогали».
CREATE TABLE IF NOT EXISTS daily_report_log (
    id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id            INT UNSIGNED NOT NULL,
    report_date        DATE NOT NULL,
    changed_by         INT UNSIGNED NOT NULL,
    old_rate_fraction  ENUM('full','half','third','quarter') NULL,
    new_rate_fraction  ENUM('full','half','third','quarter') NULL,
    old_review_status  ENUM('pending','approved','rejected','partial') NULL,
    new_review_status  ENUM('pending','approved','rejected','partial') NULL,
    comment            TEXT NULL,
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_user_date (user_id, report_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
