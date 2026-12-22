<?php
require_once __DIR__ . '/consuntivo.php';

// DDL esclusivamente prima di beginTransaction. L'origine è un riferimento storico:
// nessun DELETE CASCADE dall'offerta verso consuntivi, fatture e pagamenti.
function ensureMomentiSchema(PDO $pdo): void
{
    foreach (['offerta_momenti_lavorazione', 'commessa_momenti_lavorazione'] as $table) {
        $columns = array_column($pdo->query("SHOW COLUMNS FROM $table")->fetchAll(), 'Type', 'Field');
        if (!isset($columns['costo_totale'])) {
            $pdo->exec("ALTER TABLE $table ADD costo_totale DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER valore_giornaliero_uomo");
        }
        if (strtolower($columns['tipologia']) !== 'varchar(120)') {
            $pdo->exec("ALTER TABLE $table MODIFY tipologia VARCHAR(120) NOT NULL");
        }
        if ($table === 'commessa_momenti_lavorazione') $jobColumns = $columns;
    }
    if (!isset($jobColumns['offerta_momento_id'])) {
        $pdo->exec('ALTER TABLE commessa_momenti_lavorazione ADD offerta_momento_id INT UNSIGNED NULL');
    }
    if (!isset($jobColumns['attivo'])) {
        $pdo->exec('ALTER TABLE commessa_momenti_lavorazione ADD attivo TINYINT(1) NOT NULL DEFAULT 1');
    }
    if (!$pdo->query("SHOW INDEX FROM commessa_momenti_lavorazione WHERE Key_name='uq_commessa_origine'")->fetch()) {
        $pdo->exec('ALTER TABLE commessa_momenti_lavorazione ADD UNIQUE KEY uq_commessa_origine (commessa_id, offerta_momento_id)');
    }
}

// Il marcatore è dopo l'ultima riga del form, così anche il troncamento per
// max_input_vars si distingue dalla rimozione volontaria di tutti i momenti.
function readOfferMoments(array $post): array
{
    $incomplete = 'Elenco dei momenti incompleto. Ricaricare l’offerta prima di salvare.';
    if (($post['momenti_presenti'] ?? '') !== '1') {
        throw new DomainException($incomplete);
    }
    $dates = $post['momento_data_momento'] ?? [];
    if (!is_array($dates) || array_values($dates) !== $dates) {
        throw new DomainException($incomplete);
    }
    $fields = ['id', 'data_momento', 'tipologia', 'valore_giornaliero_uomo', 'costo_totale'];
    $rows = [];
    foreach ($fields as $field) {
        $values = $post['momento_' . $field] ?? [];
        if (!is_array($values) || array_keys($values) !== array_keys($dates)) {
            throw new DomainException($incomplete);
        }
        foreach ($values as $i => $value) {
            if (!is_string($value)) {
                throw new DomainException($incomplete);
            }
            $rows[$i][$field] = trim($value);
        }
    }
    return $rows;
}

function validateOfferMoments(array $rows, array &$errors): array
{
    $validated = [];
    $seen = [];
    foreach ($rows as $row) {
        $id = $row['id'];
        if ($id !== '') {
            if (!preg_match('/^[1-9][0-9]{0,9}$/D', $id) || isset($seen[$id])) {
                $errors[] = 'Identificativo momento non valido o duplicato.';
                continue;
            }
            $seen[$id] = true;
        }
        $date = normalizeDateForDb($row['data_momento']) ?? '';
        $type = $row['tipologia'];
        if ($id === '' && $date === '' && $row['valore_giornaliero_uomo'] === '' && $row['costo_totale'] === ''
            && ($type === '' || $type === 'Apertura')) {
            continue;
        }
        if (!consuntivoDate($date)) $errors[] = 'Data del momento di lavorazione non valida.';
        if ($type === '' || mb_strlen($type) > 120) $errors[] = 'Tipologia obbligatoria e massimo 120 caratteri.';
        $rate = consuntivoDecimal($row['valore_giornaliero_uomo'], 10);
        $cost = consuntivoDecimal($row['costo_totale'] === '' ? '0' : $row['costo_totale'], 10);
        if ($rate === null || $cost === null) {
            $errors[] = 'Valore giornaliero o costo totale del momento non valido.';
            continue;
        }

        // Giornata di 8 ore, frazioni arrotondate all'ora superiore.
        $daily = consuntivoCents($rate);
        $hours = $daily > 0 ? intdiv(consuntivoCents($cost) * 8 + $daily - 1, $daily) : 0;
        if ($hours >= 8000000) $errors[] = 'Numero di giorni del momento troppo elevato.';
        $validated[] = [
            'id' => $id, 'data_momento' => $date, 'tipologia' => $type,
            'valore_giornaliero_uomo' => $rate, 'costo_totale' => $cost,
            'giorni' => intdiv($hours, 8), 'ore' => $hours % 8,
        ];
    }
    return $validated;
}

function offerMomentsVersion(array $rows): string
{
    return hash('sha256', serialize($rows));
}

// Solo nella transazione di salvataggio, PRIMA di cambiare i valori originali.
// Per lo storico senza ID accettiamo esclusivamente corrispondenze biunivoche
// esatte. Mai usare l'ordine o il primo risultato per disambiguare due attività.
function legacyMomentLinks(int $offerId, int $jobId, array $originals, array $jobRows): array
{
    $available = array_column($originals, null, 'id');
    $unlinked = [];
    $conflicts = [];
    foreach ($jobRows as $row) {
        $origin = $row['offerta_momento_id'];
        if ($origin === null) {
            $unlinked[] = $row;
        } elseif (!isset($available[$origin])) {
            $conflicts[] = "#{$row['id']} → origine #$origin assente";
        } else {
            unset($available[$origin]);
        }
    }
    $key = static function (array $row): string {
        $values = [];
        foreach (consuntivoFields() as $field) $values[] = $row[$field];
        return serialize($values);
    };
    $sources = $targets = [];
    foreach ($available as $row) $sources[$key($row)][] = $row['id'];
    foreach ($unlinked as $row) $targets[$key($row)][] = $row['id'];
    $links = [];
    foreach ($targets as $signature => $ids) {
        $candidates = $sources[$signature] ?? [];
        if (count($ids) === 1 && count($candidates) === 1) {
            $links[$ids[0]] = $candidates[0];
        } else {
            $conflicts[] = 'momenti commessa ' . implode(', ', $ids) . ' → momenti offerta '
                . ($candidates ? implode(', ', $candidates) : 'senza riscontro');
        }
    }
    if ($conflicts) {
        throw new DomainException("Collegamento momenti ambiguo per offerta #$offerId, commessa #$jobId. Verificare: "
            . implode(' · ', $conflicts) . '. Nessuna modifica salvata.');
    }
    return $links;
}

function checkMomentCascades(PDO $pdo): void
{
    $constraint = $pdo->query("SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME='offerta_momenti_lavorazione'
        AND DELETE_RULE='CASCADE'")->fetchColumn();
    if ($constraint) {
        throw new DomainException("Verificare il vincolo $constraint prima di rimuovere i momenti dell’offerta.");
    }
}

function saveOfferMoments(PDO $pdo, int $offerId, int $jobId, array $rows, ?string $version): void
{
    $select = $pdo->prepare('SELECT * FROM offerta_momenti_lavorazione WHERE offerta_id=? ORDER BY id FOR UPDATE');
    $select->execute([$offerId]);
    $originals = $select->fetchAll();
    if ($version !== null && $version !== offerMomentsVersion($originals)) {
        throw new DomainException('Preventivo modificato da un altro utente. Ricaricare l’offerta.');
    }
    $removed = array_column($originals, null, 'id');
    foreach ($rows as $row) {
        if ($row['id'] === '') continue;
        if (!isset($removed[$row['id']])) {
            throw new DomainException('Identificativo momento non valido per questa offerta.');
        }
        unset($removed[$row['id']]);
    }

    $select = $pdo->prepare('SELECT * FROM commessa_momenti_lavorazione WHERE commessa_id=? AND attivo=1 ORDER BY id FOR UPDATE');
    $select->execute([$jobId]);
    $links = legacyMomentLinks($offerId, $jobId, $originals, $select->fetchAll());
    $link = $pdo->prepare('UPDATE commessa_momenti_lavorazione SET offerta_momento_id=? WHERE id=? AND commessa_id=?');
    foreach ($links as $jobMomentId => $sourceId) $link->execute([$sourceId, $jobMomentId, $jobId]);

    $insert = $pdo->prepare('INSERT INTO offerta_momenti_lavorazione
        (offerta_id, data_momento, tipologia, valore_giornaliero_uomo, costo_totale, ore, giorni)
        VALUES (:offerta_id, :data_momento, :tipologia, :valore_giornaliero_uomo, :costo_totale, :ore, :giorni)');
    $update = $pdo->prepare('UPDATE offerta_momenti_lavorazione SET data_momento=:data_momento, tipologia=:tipologia,
        valore_giornaliero_uomo=:valore_giornaliero_uomo, costo_totale=:costo_totale, ore=:ore, giorni=:giorni
        WHERE id=:id AND offerta_id=:offerta_id');
    foreach ($rows as $row) {
        $row['offerta_id'] = $offerId;
        if ($row['id'] === '') {
            unset($row['id']);
            $insert->execute($row);
        } else {
            $update->execute($row);
        }
    }
    if ($removed) {
        // Un vincolo aggiunto localmente non deve poter eliminare lo storico.
        checkMomentCascades($pdo);
    }
    $archive = $pdo->prepare('UPDATE commessa_momenti_lavorazione SET attivo=0 WHERE commessa_id=? AND offerta_momento_id=?');
    $delete = $pdo->prepare('DELETE FROM offerta_momenti_lavorazione WHERE offerta_id=? AND id=?');
    foreach (array_keys($removed) as $sourceId) {
        $archive->execute([$jobId, $sourceId]);
        $delete->execute([$offerId, $sourceId]);
    }

    // Aggiorniamo solo il preventivo, senza toccare stato, completamenti e consuntivo.
    $fields = consuntivoFields();
    $assignments = implode(', ', array_map(static fn($field) => "m.$field=o.$field", $fields));
    $pdo->prepare("UPDATE commessa_momenti_lavorazione m
        JOIN offerta_momenti_lavorazione o ON o.id=m.offerta_momento_id
        SET $assignments WHERE m.commessa_id=? AND m.attivo=1 AND o.offerta_id=?")
        ->execute([$jobId, $offerId]);
    $columns = implode(', ', $fields);
    $sourceColumns = 'o.' . implode(', o.', $fields);
    $pdo->prepare("INSERT INTO commessa_momenti_lavorazione (commessa_id, offerta_momento_id, $columns)
        SELECT ?, o.id, $sourceColumns FROM offerta_momenti_lavorazione o
        LEFT JOIN commessa_momenti_lavorazione m ON m.commessa_id=? AND m.offerta_momento_id=o.id AND m.attivo=1
        WHERE o.offerta_id=? AND m.id IS NULL ORDER BY o.id")->execute([$jobId, $jobId, $offerId]);
    seedConsuntivi($pdo, $jobId);
}
