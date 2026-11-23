CREATE TABLE IF NOT EXISTS neighborhood_suggestions (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(150) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_neighborhood_suggestions_name (name)
) ENGINE=InnoDB;

INSERT IGNORE INTO neighborhood_suggestions (name)
SELECT DISTINCT neighborhood
FROM sales
WHERE neighborhood IS NOT NULL AND TRIM(neighborhood) <> '';
