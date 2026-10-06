-- Доля ставки за день — для расчёта ЗП по табелю (решение владельца 05.10.2026).
-- Админ выбирает на дне: целая ставка, 1/2, 1/3 или 1/4. Хранится кодом,
-- а не десятичной дробью, чтобы 1/3 не плавала в DECIMAL/FLOAT.

ALTER TABLE daily_reports
  ADD COLUMN rate_fraction ENUM('full','half','third','quarter') NOT NULL DEFAULT 'full'
  AFTER is_present;
