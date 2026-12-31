<?php

const AZIENDA_ORGANICO_OPTIONS = ['0-10', '11-25', '26-50', '51-250', '>250', 'Sconosciuto'];
const AZIENDA_FATTURATO_OPTIONS = ['<500K', '500-1000K', '1000-5000', '>5000'];
const AZIENDA_SETTORI = [
    'Agroalimentare', 'Commercio', 'Servizi', 'Edilizia', 'Formazione',
    'Manifatturiero', 'Sanità', 'Trasporti', 'Turismo', 'P.A',
];

function protectCompanyForms(): void
{
    $_SESSION['csrf_company'] ??= bin2hex(random_bytes(32));
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isLoggedIn()) {
        $token = $_POST['csrf_company'] ?? null;
        if (!is_string($token) || !hash_equals($_SESSION['csrf_company'], $token)) {
            http_response_code(403);
            exit('Richiesta non valida.');
        }
    }
}

function ensureCompanyIdentifiers(PDO $pdo): void
{
    $name = $pdo->query("SHOW FULL COLUMNS FROM aziende LIKE 'ragione_sociale'")->fetch();
    if ($name && preg_match('/^varchar\((\d+)\)$/i', $name['Type'], $match) && $match[1] < 60 && !$name['Extra']) {
        $collation = $name['Collation'];
        $charset = explode('_', $collation)[0];
        $pdo->exec("ALTER TABLE aziende MODIFY ragione_sociale VARCHAR(60) CHARACTER SET $charset COLLATE $collation"
            . ($name['Null'] === 'YES' ? ' NULL' : ' NOT NULL')
            . ($name['Default'] === null ? '' : ' DEFAULT ' . $pdo->quote($name['Default']))
            . ' COMMENT ' . $pdo->quote($name['Comment']));
    }
    $column = $pdo->query("SHOW COLUMNS FROM aziende LIKE 'partita_iva'")->fetch();
    if ($column && $column['Null'] === 'NO') {
        // NULL permits multiple companies identified exclusively by their fiscal code.
        $pdo->exec('ALTER TABLE aziende MODIFY COLUMN partita_iva VARCHAR(11) NULL');
    }
}

function companyIdentifierErrors(PDO $pdo, string $partitaIva, string $codiceFiscale, int $excludeId = 0): array
{
    if ($partitaIva === '' && $codiceFiscale === '') {
        return ['Inserisci la Partita IVA oppure, in mancanza, il Codice Fiscale.'];
    }
    if ($partitaIva !== '' && !preg_match('/^\d{11}$/', $partitaIva)) {
        return ['Partita IVA non valida: inserire esattamente 11 numeri.'];
    }
    if ($codiceFiscale !== '' && !preg_match('/^(?:[A-Z0-9]{16}|\d{11})$/', $codiceFiscale)) {
        return ['Codice Fiscale non valido: inserire 16 caratteri alfanumerici oppure 11 numeri.'];
    }
    $field = $partitaIva !== '' ? 'partita_iva' : 'codice_fiscale';
    $stmt = $pdo->prepare("SELECT id FROM aziende WHERE UPPER(TRIM($field)) = :identifier AND id <> :id LIMIT 1");
    $stmt->execute([':identifier' => $partitaIva !== '' ? $partitaIva : $codiceFiscale, ':id' => $excludeId]);
    if ($stmt->fetchColumn()) {
        return [$field === 'partita_iva'
            ? 'Azienda già censita a sistema con questa Partita IVA.'
            : 'Azienda già censita a sistema con questo Codice Fiscale.'];
    }
    return [];
}

function companyRcoUsers(PDO $pdo): array
{
    return $pdo->query("SELECT u.id, u.nome, u.cognome FROM utenti u
        WHERE u.ruolo IN ('Amministratore', 'Responsabile di Area', 'Consulente')
           OR EXISTS (SELECT 1 FROM utenti_ruoli ur WHERE ur.utente_id = u.id
               AND ur.ruolo IN ('Amministratore', 'Responsabile di Area', 'Consulente'))
        ORDER BY u.nome, u.cognome")->fetchAll();
}

function ensureCompanyFileLabel(PDO $pdo): void
{
    if (!$pdo->query("SHOW COLUMNS FROM aziende_file LIKE 'etichetta'")->fetch()) {
        $pdo->exec('ALTER TABLE aziende_file ADD COLUMN etichetta VARCHAR(32) NULL AFTER mime_type');
    }
}
