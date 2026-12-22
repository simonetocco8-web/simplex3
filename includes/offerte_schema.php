<?php
require_once __DIR__ . '/assegnazione.php';
require_once __DIR__ . '/momenti.php';

// Lo schema e i vincoli delle nuove installazioni non dipendono dalla prima pagina aperta.
function ensureOfferJobSchema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS offerte (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        protocollo_numero INT UNSIGNED NOT NULL,
        anno_riferimento YEAR NOT NULL,
        protocollo VARCHAR(20) NOT NULL UNIQUE,
        servizio VARCHAR(80) NOT NULL,
        tipo_dettaglio VARCHAR(30) NOT NULL,
        dettaglio_servizio VARCHAR(120) NOT NULL,
        stato VARCHAR(20) NOT NULL DEFAULT 'In Elaborazione',
        specifiche_oggetto TEXT NULL,
        sede_erogazione_servizio TEXT NULL,
        azienda_id INT UNSIGNED NULL,
        rco_utente_id INT UNSIGNED NULL,
        segnalato_da_utente_id INT UNSIGNED NULL,
        data_offerta DATE NULL,
        validita_giorni INT UNSIGNED NULL,
        data_scadenza DATE NULL,
        note TEXT NULL,
        promotore_azienda_id INT UNSIGNED NULL,
        commissione_tipo VARCHAR(20) NULL,
        commissione_valore DECIMAL(10,2) NULL,
        modalita_pagamento VARCHAR(80) NULL,
        sconto_percentuale DECIMAL(5,2) NULL,
        consulente_incaricato VARCHAR(100) NULL,
        responsabile_area_utente_id INT UNSIGNED NULL,
        creato_il TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        aggiornato_il TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_protocollo_anno (protocollo_numero, anno_riferimento)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS commesse (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        offerta_id INT UNSIGNED NOT NULL UNIQUE,
        protocollo_numero INT UNSIGNED NOT NULL,
        anno_riferimento YEAR NOT NULL,
        protocollo VARCHAR(20) NOT NULL UNIQUE,
        consulente_codice VARCHAR(2) NOT NULL,
        consulente_nome VARCHAR(100) NOT NULL,
        data_rali DATE NULL,
        dtg_utente_id INT UNSIGNED NULL,
        budget DECIMAL(12,2) NULL,
        ente_certificazione_id INT UNSIGNED NULL,
        importo_ente_certificazione DECIMAL(12,2) NULL,
        azienda_cliente_id INT UNSIGNED NULL,
        note_assegnazione TEXT NULL,
        stato VARCHAR(20) NOT NULL DEFAULT 'In corso',
        creata_il TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        CONSTRAINT fk_commessa_offerta FOREIGN KEY (offerta_id) REFERENCES offerte(id) ON DELETE CASCADE,
        UNIQUE KEY uq_commesse_num_anno (protocollo_numero, anno_riferimento)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS commessa_momenti_lavorazione (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        commessa_id INT UNSIGNED NOT NULL,
        data_momento DATE NOT NULL,
        tipologia VARCHAR(120) NOT NULL,
        valore_giornaliero_uomo DECIMAL(12,2) NOT NULL,
        costo_totale DECIMAL(12,2) NOT NULL DEFAULT 0,
        ore DECIMAL(8,2) NOT NULL DEFAULT 0,
        giorni DECIMAL(8,2) NOT NULL DEFAULT 0,
        numero_incontri INT UNSIGNED NOT NULL DEFAULT 0,
        ore_studio VARCHAR(5) NULL,
        data_prevista DATE NULL,
        offerta_momento_id INT UNSIGNED NULL,
        attivo TINYINT(1) NOT NULL DEFAULT 1,
        UNIQUE KEY uq_commessa_origine (commessa_id, offerta_momento_id),
        completato TINYINT(1) NOT NULL DEFAULT 0,
        completato_il DATETIME NULL,
        creato_il TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        CONSTRAINT fk_momento_commessa FOREIGN KEY (commessa_id) REFERENCES commesse(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS offerta_momenti_lavorazione (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        offerta_id INT UNSIGNED NOT NULL,
        data_momento DATE NOT NULL,
        tipologia VARCHAR(120) NOT NULL,
        valore_giornaliero_uomo DECIMAL(12,2) NOT NULL,
        costo_totale DECIMAL(12,2) NOT NULL DEFAULT 0,
        ore DECIMAL(8,2) NOT NULL DEFAULT 0,
        giorni DECIMAL(8,2) NOT NULL DEFAULT 0,
        numero_incontri INT UNSIGNED NOT NULL DEFAULT 0,
        ore_studio VARCHAR(5) NULL,
        data_prevista DATE NULL,
        creato_il TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        CONSTRAINT fk_offerta_momento_offerta FOREIGN KEY (offerta_id) REFERENCES offerte(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    ensureAssignmentSchema($pdo);
    ensureMomentiSchema($pdo);
    ensureConsuntivoSchema($pdo);
}
