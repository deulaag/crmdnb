-- Apuração mensal: ocorrências operacionais lançadas pela diretoria (cada uma reduz a bonificação em 5%, limitado a 100%).
CREATE TABLE IF NOT EXISTS commission_occurrences (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  reference_month CHAR(7) NOT NULL,
  occurrences SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  notes VARCHAR(500) NULL,
  updated_by INT UNSIGNED NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_occurrence (user_id, reference_month)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
