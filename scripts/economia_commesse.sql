-- Eseguire nel database di Simplex dopo un backup. Non riduce colonne più ampie.
SET @ddl = (SELECT CONCAT('ALTER TABLE aziende MODIFY COLUMN ragione_sociale VARCHAR(60) CHARACTER SET ',
    CHARACTER_SET_NAME, ' COLLATE ', COLLATION_NAME,
    IF(IS_NULLABLE='YES',' NULL',' NOT NULL'),
    IF(COLUMN_DEFAULT IS NULL,'',CONCAT(' DEFAULT ',
        IF(LOCATE('MariaDB',VERSION()),COLUMN_DEFAULT,QUOTE(COLUMN_DEFAULT)))),
    ' COMMENT ',QUOTE(COLUMN_COMMENT))
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='aziende'
    AND COLUMN_NAME='ragione_sociale' AND DATA_TYPE='varchar' AND CHARACTER_MAXIMUM_LENGTH<60 AND EXTRA='');
SET @ddl = COALESCE(@ddl,'SELECT 1');
PREPARE amplia FROM @ddl;
EXECUTE amplia;
DEALLOCATE PREPARE amplia;

-- Tabelle spese
CREATE TABLE IF NOT EXISTS commessa_spese_trasferta (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    commessa_id INT UNSIGNED NOT NULL,
    luogo_partenza VARCHAR(150) NOT NULL,
    luogo_arrivo VARCHAR(150) NOT NULL,
    km_totali DECIMAL(10,2) NOT NULL,
    costo_km DECIMAL(10,4) NOT NULL,
    data_trasferta DATE NOT NULL,
    costo_totale DECIMAL(12,2) GENERATED ALWAYS AS (ROUND(km_totali * costo_km,2)) STORED,
    note TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX (commessa_id,data_trasferta),
    FOREIGN KEY (commessa_id) REFERENCES commesse(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS commessa_ulteriori_spese (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    commessa_id INT UNSIGNED NOT NULL,
    data_spesa DATE NOT NULL,
    descrizione VARCHAR(255) NOT NULL,
    importo DECIMAL(12,2) NOT NULL,
    note TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX (commessa_id,data_spesa),
    FOREIGN KEY (commessa_id) REFERENCES commesse(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
