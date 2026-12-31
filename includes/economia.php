<?php
// Riutilizza il DDL della migrazione anche nelle nuove installazioni.
function ensureExpenseSchema(PDO $pdo): void
{
    $sql = file_get_contents(__DIR__ . '/../scripts/economia_commesse.sql');
    [, $tables] = explode('-- Tabelle spese', $sql, 2);
    foreach (explode(';', trim($tables, "; \n\r")) as $ddl) {
        $pdo->exec($ddl);
    }
}

function expenseDecimal(string $value, int $digits, int $scale): string
{
    $value = str_replace(',', '.', trim($value));
    if (!preg_match("/^[0-9]{1,$digits}(?:[.][0-9]{1,$scale})?$/D", $value) || !preg_match('/[1-9]/', $value)) {
        throw new InvalidArgumentException("Inserire un valore positivo con al massimo $scale decimali.");
    }
    return $value;
}

function saveExpense(PDO $pdo, int $job, array $input): void
{
    $type = $input['tipo'] ?? '';
    $table = match ($type) {
        'trasferta' => 'commessa_spese_trasferta',
        'spesa' => 'commessa_ulteriori_spese',
        default => throw new InvalidArgumentException('Tipo non valido.'),
    };
    $id = filter_var($input['voce'] ?? null, FILTER_VALIDATE_INT);
    if ($id === false || $id < 0 || array_filter($input, 'is_array')) {
        throw new InvalidArgumentException('Dati non validi.');
    }
    $delete = isset($input['elimina']);
    $values = [];
    if (!$delete) {
        $date = $input['data_' . $type] ?? '';
        if (!consuntivoDate($date) || $date < '1000-01-01') {
            throw new InvalidArgumentException('Data non valida.');
        }
        $values['data_' . $type] = $date;
        $values['note'] = trim($input['note'] ?? '');
        if (strlen($values['note']) > 65535) throw new InvalidArgumentException('Note troppo lunghe.');
        $fields = $type === 'trasferta' ? ['luogo_partenza'=>150, 'luogo_arrivo'=>150] : ['descrizione'=>255];
        foreach ($fields as $key => $limit) {
            $values[$key] = trim($input[$key] ?? '');
            if ($values[$key] === '' || mb_strlen($values[$key]) > $limit) {
                throw new InvalidArgumentException("Testo obbligatorio, massimo $limit caratteri.");
            }
        }
        if ($type === 'trasferta') {
            $km = $values['km_totali'] = expenseDecimal($input['km_totali'] ?? '', 8, 2);
            $rate = $values['costo_km'] = expenseDecimal($input['costo_km'] ?? '', 6, 4);
            // Il prodotto è in milionesimi di euro. Evita overflow anche in modalità SQL non strict.
            $parts = explode('.', $rate);
            $units = (int)$parts[0] * 10000 + (int)str_pad($parts[1] ?? '', 4, '0');
            if (consuntivoCents($km) > intdiv(9999999999994999, $units)) {
                throw new InvalidArgumentException('Costo totale troppo elevato.');
            }
        } else {
            $values['importo'] = expenseDecimal($input['importo'] ?? '', 10, 2);
        }
    }
    $set = implode(', ', array_map(fn($key) => "$key = :$key", array_keys($values)));
    if (!$id && !$delete) {
        $pdo->prepare("INSERT INTO $table SET commessa_id = :commessa_id, $set")->execute($values + ['commessa_id'=>$job]);
        return;
    }
    $pdo->beginTransaction();
    try {
        $where = 'WHERE id = :id AND commessa_id = :commessa_id';
        $keys = ['id'=>$id, 'commessa_id'=>$job];
        $lock = $pdo->prepare("SELECT id FROM $table $where FOR UPDATE");
        $lock->execute($keys);
        if (!$lock->fetchColumn()) throw new InvalidArgumentException('Spesa non trovata nella commessa.');
        if ($delete) {
            $pdo->prepare("DELETE FROM $table $where")->execute($keys);
        } else {
            $pdo->prepare("UPDATE $table SET $set $where")->execute($values + $keys);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function jobExpenses(PDO $pdo, int $job): array
{
    $fetch = function (string $sql) use ($pdo, $job) {
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$job]);
        return $stmt->fetchAll();
    };
    $travel = $fetch('SELECT * FROM commessa_spese_trasferta WHERE commessa_id=? ORDER BY data_trasferta DESC,id DESC');
    $other = $fetch('SELECT * FROM commessa_ulteriori_spese WHERE commessa_id=? ORDER BY data_spesa DESC,id DESC');
    $auto = $fetch("SELECT o.id AS offerta, o.protocollo, o.data_offerta AS data_spesa,
            p.ragione_sociale, o.commissione_tipo, o.commissione_valore,
            CASE WHEN o.commissione_tipo='euro' THEN o.commissione_valore
            ELSE ROUND(ROUND(COALESCE((SELECT SUM(m.costo_totale) FROM offerta_momenti_lavorazione m
                WHERE m.offerta_id=o.id),0) * (100-COALESCE(o.sconto_percentuale,0)) * 0.01,2)
                * o.commissione_valore * 0.01,2) END AS importo
        FROM commesse c JOIN offerte o ON c.offerta_id=o.id JOIN aziende p ON p.id=o.promotore_azienda_id
        WHERE c.id=? AND o.commissione_tipo IN ('euro','percentuale') AND o.commissione_valore>0");
    return ['trasferta'=>$travel, 'spesa'=>array_merge($auto, $other)];
}
