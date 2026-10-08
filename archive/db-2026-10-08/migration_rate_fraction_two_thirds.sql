-- Доля ставки 2/3 — будущий штраф за отчёт, сданный на следующий день
-- (решение владельца 08.10.2026). ENUM был сужен 06.10.2026 до
-- full/half/zero (archive/db-2026-10-07/) — two_thirds не входил, поэтому
-- попытка сохранить 2/3 либо отклонялась, либо превращалась в пустую
-- строку (MySQL молчит про недопустимое значение ENUM без строгого режима).

ALTER TABLE daily_reports
  MODIFY rate_fraction ENUM('full','half','two_thirds','zero') NOT NULL DEFAULT 'full';

ALTER TABLE daily_report_log
  MODIFY old_rate_fraction ENUM('full','half','two_thirds','zero') NULL,
  MODIFY new_rate_fraction ENUM('full','half','two_thirds','zero') NULL;
