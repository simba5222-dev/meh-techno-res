-- Доля ставки: было full/half/third/quarter, становится full/half/zero
-- (решение владельца 06.10.2026: три фиксированных варианта — целая, 1/2, 0).
-- Существующие 1/3 и 1/4 округляем в сторону 1/2 (в пользу сотрудника —
-- на момент перехода нет данных, почему стояла именно такая доля).
-- Выполнять ДО смены ENUM, иначе MySQL превратит недопустимые значения в ''.

UPDATE daily_reports SET rate_fraction = 'half' WHERE rate_fraction IN ('third','quarter');
ALTER TABLE daily_reports
  MODIFY rate_fraction ENUM('full','half','zero') NOT NULL DEFAULT 'full';

-- История изменений (archive/db-2026-10-06/migration_daily_report_log.sql)
-- хранит те же коды в old/new_rate_fraction — переносим так же, чтобы не
-- исказить историю.
UPDATE daily_report_log SET old_rate_fraction = 'half' WHERE old_rate_fraction IN ('third','quarter');
UPDATE daily_report_log SET new_rate_fraction = 'half' WHERE new_rate_fraction IN ('third','quarter');
ALTER TABLE daily_report_log
  MODIFY old_rate_fraction ENUM('full','half','zero') NULL,
  MODIFY new_rate_fraction ENUM('full','half','zero') NULL;
