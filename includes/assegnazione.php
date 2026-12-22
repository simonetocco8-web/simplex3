<?php

// Gli alias c (commessa) e o (offerta) sono comuni alla scheda, alla Bacheca e al blocco in scrittura.
const ASSIGNMENT_NAME_SQL = "COALESCE(
    NULLIF(NULLIF(TRIM(o.consulente_incaricato), ''), 'N/D'),
    NULLIF(NULLIF(TRIM(c.consulente_nome), ''), 'N/D')
)";
const ASSIGNABLE_SQL = "(o.stato = 'Aggiudicata' AND c.consulente_utente_id IS NULL AND "
    . ASSIGNMENT_NAME_SQL . " IS NULL)";

// Per le assegnazioni storiche senza ID non mostrare le note a eventuali omonimi.
const ASSIGNED_USER_SQL = "COALESCE(c.consulente_utente_id, (
    SELECT MIN(u.id) FROM utenti u
    WHERE TRIM(CONCAT(u.nome, ' ', u.cognome)) = " . ASSIGNMENT_NAME_SQL . "
    HAVING COUNT(*) = 1
))";

function ensureAssignmentSchema(PDO $pdo): void
{
    if (!$pdo->query("SHOW TABLES LIKE 'commesse'")->fetchColumn()) {
        return;
    }
    $columns = $pdo->query('SHOW COLUMNS FROM commesse')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('consulente_utente_id', $columns, true)) {
        $pdo->exec("ALTER TABLE commesse ADD COLUMN consulente_utente_id INT UNSIGNED NULL,
            ADD CONSTRAINT fk_commessa_consulente_utente FOREIGN KEY (consulente_utente_id) REFERENCES utenti(id) ON DELETE SET NULL");
    }
    if (!in_array('note_assegnazione', $columns, true)) {
        $pdo->exec("ALTER TABLE commesse ADD COLUMN note_assegnazione TEXT NULL");
    }
    // La tabella creata da offerte.php può non avere ancora questa colonna.
    if (!in_array('azienda_cliente_id', $columns, true)) {
        $pdo->exec("ALTER TABLE commesse ADD COLUMN azienda_cliente_id INT UNSIGNED NULL");
    }
}

function assignmentRoles(PDO $pdo, int $userId): array
{
    $sql = 'SELECT ruolo FROM utenti WHERE id = ? AND attivo = 1';
    $params = [$userId];
    if ($pdo->query("SHOW TABLES LIKE 'utenti_ruoli'")->fetchColumn()) {
        $sql .= ' UNION SELECT r.ruolo FROM utenti_ruoli r JOIN utenti u ON u.id = r.utente_id
                  WHERE u.id = ? AND u.attivo = 1';
        $params[] = $userId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

function canAssignConsultant(array $roles): bool
{
    return in_array('Amministratore', $roles, true) || in_array('Responsabile di Area', $roles, true);
}

function availableConsultants(PDO $pdo, ?int $lockId = null): array
{
    $roles = "u.ruolo = 'Consulente'";
    if ($pdo->query("SHOW TABLES LIKE 'utenti_ruoli'")->fetchColumn()) {
        $roles .= " OR EXISTS (SELECT 1 FROM utenti_ruoli r WHERE r.utente_id = u.id AND r.ruolo = 'Consulente')";
    }
    $sql = "SELECT u.id, TRIM(CONCAT(u.nome, ' ', u.cognome)) AS nome
            FROM utenti u WHERE u.attivo = 1 AND ($roles)";
    $stmt = $pdo->prepare($sql . ($lockId === null ? ' ORDER BY u.nome, u.cognome' : ' AND u.id = ? FOR UPDATE'));
    $stmt->execute($lockId === null ? [] : [$lockId]);
    return array_filter($stmt->fetchAll(PDO::FETCH_KEY_PAIR), static fn($name) => (string)$name !== '');
}

function assignConsultant(PDO $pdo, int $jobId, int $userId, string $notes): void
{
    $pdo->beginTransaction();
    try {
        // Stesso ordine di blocco del salvataggio dei preventivi: prima offerta, poi commessa.
        $offer = $pdo->prepare('SELECT id FROM offerte WHERE id = (SELECT offerta_id FROM commesse WHERE id = ?) FOR UPDATE');
        $offer->execute([$jobId]);
        $offerId = (int)$offer->fetchColumn();
        $check = $pdo->prepare('SELECT c.id FROM commesse c JOIN offerte o ON o.id = c.offerta_id
            WHERE c.id = ? AND o.id = ? AND ' . ASSIGNABLE_SQL . ' FOR UPDATE');
        $check->execute([$jobId, $offerId]);
        if (!$check->fetchColumn()) {
            throw new DomainException('Commessa aggiudicata non trovata.');
        }

        $name = availableConsultants($pdo, $userId)[$userId] ?? null;
        if ($name === null) {
            throw new DomainException('Seleziona un consulente valido.');
        }
        $pdo->prepare('UPDATE offerte SET consulente_incaricato = ? WHERE id = ?')->execute([$name, $offerId]);
        $pdo->prepare('UPDATE commesse SET consulente_nome = ?, consulente_codice = ?,
            consulente_utente_id = ?, note_assegnazione = ? WHERE id = ?')
            ->execute([$name, mb_substr($name, 0, 2), $userId, $notes !== '' ? $notes : null, $jobId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function handleAssignment(PDO $pdo, bool $allowed, ?int $editId = null): array
{
    $_SESSION['csrf_token_bacheca'] ??= bin2hex(random_bytes(32));
    $origin = $editId === null ? 'bacheca.php' : 'commesse.php?edit=' . $editId;
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['azione'] ?? '') === 'assegna_consulente') {
        if (!$allowed) {
            http_response_code(403);
            exit('Operazione non autorizzata.');
        }
        $token = $_POST['csrf_token'] ?? null;
        if (!is_string($token) || !hash_equals($_SESSION['csrf_token_bacheca'], $token)) {
            http_response_code(403);
            exit('Richiesta non valida.');
        }

        $jobId = filter_var($_POST['commessa_id'] ?? null, FILTER_VALIDATE_INT);
        $userId = filter_var($_POST['consulente_utente_id'] ?? null, FILTER_VALIDATE_INT);
        $notes = $_POST['note_assegnazione'] ?? '';
        try {
            if ($jobId <= 0 || ($editId !== null && $jobId !== $editId)) {
                throw new DomainException('Commessa non valida.');
            }
            if ($userId <= 0) {
                throw new DomainException('Seleziona un consulente valido.');
            }
            if (!is_string($notes) || strlen($notes) > 65535) {
                throw new DomainException('Note di assegnazione non valide o troppo lunghe.');
            }
            assignConsultant($pdo, $jobId, $userId, trim($notes));
            $_SESSION['assegnazione'][$origin] = ['Consulente incaricato aggiornato correttamente.', null];
        } catch (DomainException $e) {
            $_SESSION['assegnazione'][$origin] = [null, $e->getMessage()];
        } catch (Throwable $e) {
            $_SESSION['assegnazione'][$origin] = [null, 'Impossibile salvare l’assegnazione.'];
        }
        header('Location: ' . $origin);
        exit;
    }

    $messages = $_SESSION['assegnazione'][$origin] ?? [null, null];
    unset($_SESSION['assegnazione'][$origin]);
    return $messages;
}
