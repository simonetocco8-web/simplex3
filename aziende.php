<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/company.php';
protectCompanyForms();

$TIPOLOGIE_AZIENDA = ['Promotore', 'Fornitore', 'Partner', 'Cliente'];
$ETICHETTE_FILE = ['Amministrazione', 'Commerciale', 'Produzione'];
$TIPI_SEDE = ['Legale', 'Amministrativa', 'Operativa'];
$ORGANICO_OPTIONS = AZIENDA_ORGANICO_OPTIONS;
$FATTURATO_OPTIONS = AZIENDA_FATTURATO_OPTIONS;
$REGIONI_ITALIA = ['Abruzzo', 'Basilicata', 'Calabria', 'Campania', 'Emilia-Romagna', 'Friuli Venezia Giulia', 'Lazio', 'Liguria', 'Lombardia', 'Marche', 'Molise', 'Piemonte', 'Puglia', 'Sardegna', 'Sicilia', 'Toscana', 'Trentino-Alto Adige/Südtirol', 'Umbria', "Valle d'Aosta/Vallée d'Aoste", 'Veneto'];
$CATEGORIE_MERCEOLOGICHE = AZIENDA_SETTORI;
$EA_OPTIONS = [
    'Agricoltura e pesca',
    'Estrazione minerali (cave, miniere e giacimenti petroliferi)',
    'Prodotti farmaceutici',
    'Calce, gesso, calcestruzzo, cemento e relativi prodotti',
    'Metalli e loro leghe, fabbricazione dei prodotti in metallo',
    'Macchine apparecchi e impianti meccanici',
    'Macchine elettriche e apparecchiature elettriche e ottiche',
    'Produzione non altrimenti classificata',
    'Produzione e distribuzione di energia elettrica',
    'Imprese di costruzione',
    'Industrie alimentari, delle bevande e del tabacco',
    'Alberghi, ristoranti e bar',
    'Trasporti, magazzinaggi e comunicazioni',
    'Intermediazione finanziaria, attività immobiliari, noleggio, software (ICT)',
    'Servizi diversi',
    'Pubblica amministrazione',
    'Istruzione',
    'Sanità e altri servizi sociali',
    'Servizi pubblici diversi',
    'Prodotti tessili (semilavorati, prodotti finiti e abbigliamento)',
    'Tipografia e attività connesse alla stampa',
];
$CONOSCIUTO_COME_OPTIONS = ['Fiera', 'Newsletter', 'Pagine Gialle', 'Promotore', 'Pubblicità', 'Segnalazione', 'Sito', 'Telemarketing'];

$errors = [];
$success = null;

$totaleUtenti = (int) $pdo->query('SELECT COUNT(*) FROM utenti')->fetchColumn();
if (!isLoggedIn()) {
    if ($totaleUtenti > 0) {
        header('Location: login.php');
    } else {
        header('Location: utenti.php');
    }
    exit;
}

$pdo->exec(
    "CREATE TABLE IF NOT EXISTS aziende (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        partita_iva VARCHAR(11) NULL UNIQUE,
        codice_fiscale VARCHAR(16) NULL,
        ragione_sociale VARCHAR(60) NOT NULL,
        iban VARCHAR(34) NULL,
        tipologia_azienda VARCHAR(255) NOT NULL,
        codice_fatturazione VARCHAR(50) NULL,
        telefono VARCHAR(30) NULL,
        pec VARCHAR(100) NULL,
        email VARCHAR(100) NULL,
        url_sito VARCHAR(255) NULL,
        via VARCHAR(120) NULL,
        numero_civico VARCHAR(10) NULL,
        cap VARCHAR(10) NULL,
        localita VARCHAR(80) NULL,
        provincia VARCHAR(2) NULL,
        rco_utente_id INT UNSIGNED NULL,
        segnalata_da_utente_id INT UNSIGNED NULL,
        categoria VARCHAR(50) NULL,
        ea VARCHAR(255) NULL,
        organico_medio VARCHAR(30) NOT NULL,
        fatturato VARCHAR(20) NOT NULL,
        conosciuto_come VARCHAR(50) NULL,
        principali_prodotti TEXT NULL,
        note TEXT NULL,
        promotore_azienda_id INT UNSIGNED NULL,
        creato_il TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        aggiornato_il TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT fk_azienda_rco FOREIGN KEY (rco_utente_id) REFERENCES utenti(id) ON DELETE SET NULL,
        CONSTRAINT fk_azienda_segnalata FOREIGN KEY (segnalata_da_utente_id) REFERENCES utenti(id) ON DELETE SET NULL,
        CONSTRAINT fk_azienda_promotore FOREIGN KEY (promotore_azienda_id) REFERENCES aziende(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

ensureCompanyIdentifiers($pdo);

$columnsAziende = $pdo->query('SHOW COLUMNS FROM aziende')->fetchAll(PDO::FETCH_COLUMN, 0);
if (!in_array('regione', $columnsAziende, true)) {
    $pdo->exec("ALTER TABLE aziende ADD COLUMN regione VARCHAR(60) NULL AFTER cap");
}
if (!in_array('comune', $columnsAziende, true)) {
    $pdo->exec("ALTER TABLE aziende ADD COLUMN comune VARCHAR(120) NULL AFTER provincia");
}
$pdo->exec("ALTER TABLE aziende MODIFY COLUMN fatturato VARCHAR(20) NOT NULL");

$pdo->exec(
    "CREATE TABLE IF NOT EXISTS aziende_sedi (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        azienda_id INT UNSIGNED NOT NULL,
        tipo_sede VARCHAR(30) NOT NULL,
        via VARCHAR(120) NOT NULL,
        numero_civico VARCHAR(10) NOT NULL,
        cap VARCHAR(10) NOT NULL,
        regione VARCHAR(60) NOT NULL,
        provincia VARCHAR(2) NOT NULL,
        comune VARCHAR(120) NOT NULL,
        creato_il TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        aggiornato_il TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT fk_aziende_sedi_azienda FOREIGN KEY (azienda_id) REFERENCES aziende(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

$pdo->exec(
    "CREATE TABLE IF NOT EXISTS aziende_referenti (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        azienda_id INT UNSIGNED NOT NULL,
        nome_cognome VARCHAR(120) NOT NULL,
        telefono VARCHAR(30) NULL,
        email VARCHAR(100) NULL,
        ruolo VARCHAR(80) NULL,
        creato_il TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        aggiornato_il TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT fk_aziende_referenti_azienda FOREIGN KEY (azienda_id) REFERENCES aziende(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

$pdo->exec(
    "CREATE TABLE IF NOT EXISTS aziende_file (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        azienda_id INT UNSIGNED NOT NULL,
        nome_originale VARCHAR(255) NOT NULL,
        nome_salvato VARCHAR(255) NOT NULL,
        mime_type VARCHAR(100) NULL,
        etichetta VARCHAR(32) NULL,
        dimensione_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
        caricato_il TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        CONSTRAINT fk_aziende_file_azienda FOREIGN KEY (azienda_id) REFERENCES aziende(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

ensureCompanyFileLabel($pdo);

if (!in_array('promotore_utente_id', $columnsAziende, true)) {
    $pdo->exec("ALTER TABLE aziende
        ADD COLUMN promotore_utente_id INT UNSIGNED NULL,
        ADD CONSTRAINT fk_azienda_promotore_utente FOREIGN KEY (promotore_utente_id) REFERENCES utenti(id) ON DELETE SET NULL");
}

$utenti = $pdo->query('SELECT id, nome, cognome FROM utenti ORDER BY nome, cognome')->fetchAll();
// Include secondary roles as well as the primary role for existing users.
$utentiRco = companyRcoUsers($pdo);
$utentiPromotori = $pdo->query("SELECT u.id, u.nome, u.cognome FROM utenti u
    WHERE u.ruolo = 'Promotore'
       OR EXISTS (SELECT 1 FROM utenti_ruoli ur WHERE ur.utente_id = u.id AND ur.ruolo = 'Promotore')
    ORDER BY u.nome, u.cognome")->fetchAll();

$action = $_GET['action'] ?? 'list';
$viewId = isset($_GET['view']) ? (int) $_GET['view'] : 0;
$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
$filtroEtichetta = $_GET['etichetta_file'] ?? '';
if (!in_array($filtroEtichetta, [...$ETICHETTE_FILE, 'senza'], true)) {
    $filtroEtichetta = '';
}

$aziendaInModifica = null;
$aziendaInVisualizzazione = null;
$filesAzienda = [];
$sediAzienda = [];
$referentiAzienda = [];
$sediForm = [];
$referentiForm = [];

if ($viewId > 0) {
    $stmt = $pdo->prepare('SELECT * FROM aziende WHERE id = :id');
    $stmt->execute([':id' => $viewId]);
    $aziendaInVisualizzazione = $stmt->fetch();
    if ($aziendaInVisualizzazione) {
        $stmtSedi = $pdo->prepare('SELECT * FROM aziende_sedi WHERE azienda_id = :azienda_id ORDER BY FIELD(tipo_sede, "Legale", "Amministrativa", "Operativa"), id');
        $stmtSedi->execute([':azienda_id' => $viewId]);
        $sediAzienda = $stmtSedi->fetchAll();
        $stmtReferenti = $pdo->prepare('SELECT * FROM aziende_referenti WHERE azienda_id = :azienda_id ORDER BY id');
        $stmtReferenti->execute([':azienda_id' => $viewId]);
        $referentiAzienda = $stmtReferenti->fetchAll();
    }
}

if ($editId > 0) {
    $stmt = $pdo->prepare('SELECT * FROM aziende WHERE id = :id');
    $stmt->execute([':id' => $editId]);
    $aziendaInModifica = $stmt->fetch();
    if (!$aziendaInModifica) {
        $errors[] = 'Azienda da modificare non trovata.';
    } else {
        $stmtSedi = $pdo->prepare('SELECT * FROM aziende_sedi WHERE azienda_id = :azienda_id ORDER BY FIELD(tipo_sede, "Legale", "Amministrativa", "Operativa"), id');
        $stmtSedi->execute([':azienda_id' => $editId]);
        $sediForm = $stmtSedi->fetchAll();
        $stmtReferenti = $pdo->prepare('SELECT * FROM aziende_referenti WHERE azienda_id = :azienda_id ORDER BY id');
        $stmtReferenti->execute([':azienda_id' => $editId]);
        $referentiForm = $stmtReferenti->fetchAll();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $azione = $_POST['azione'] ?? '';

    if ($azione === 'delete') {
        $idDelete = (int) ($_POST['id'] ?? 0);
        if ($idDelete > 0) {
            $stmt = $pdo->prepare('DELETE FROM aziende WHERE id = :id');
            $stmt->execute([':id' => $idDelete]);
            $success = 'Azienda eliminata correttamente.';
        }
    }

    if ($azione === 'upload_file') {
        $idAzienda = (int) ($_POST['id'] ?? 0);
        $etichetta = $_POST['etichetta'] ?? '';
        if (!$aziendaInVisualizzazione || $idAzienda !== $viewId) {
            $errors[] = 'Azienda non valida per upload file.';
        } elseif ($etichetta !== '' && !in_array($etichetta, $ETICHETTE_FILE, true)) {
            $errors[] = 'Etichetta non valida.';
        } elseif (!isset($_FILES['allegato']) || !is_array($_FILES['allegato'])) {
            $errors[] = 'Nessun file ricevuto.';
        } else {
            $file = $_FILES['allegato'];
            if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $errors[] = 'Errore durante il caricamento del file.';
            } else {
                $uploadBase = __DIR__ . '/uploads/aziende/' . $idAzienda;
                if (!is_dir($uploadBase) && !mkdir($uploadBase, 0775, true) && !is_dir($uploadBase)) {
                    $errors[] = 'Impossibile creare la cartella di upload.';
                } else {
                    $originalName = basename((string) $file['name']);
                    $ext = pathinfo($originalName, PATHINFO_EXTENSION);
                    $storedName = uniqid('file_', true) . ($ext ? '.' . $ext : '');
                    $target = $uploadBase . '/' . $storedName;
                    if (!move_uploaded_file((string) $file['tmp_name'], $target)) {
                        $errors[] = 'Impossibile salvare il file sul server.';
                    } else {
                        $mime = function_exists('mime_content_type') ? mime_content_type($target) : null;
                        $size = filesize($target);
                        $stmtIns = $pdo->prepare(
                            'INSERT INTO aziende_file (azienda_id, nome_originale, nome_salvato, mime_type, etichetta, dimensione_bytes)
                             VALUES (:azienda_id, :nome_originale, :nome_salvato, :mime_type, :etichetta, :dimensione_bytes)'
                        );
                        $stmtIns->execute([
                            ':azienda_id' => $idAzienda,
                            ':nome_originale' => $originalName,
                            ':nome_salvato' => $storedName,
                            ':mime_type' => $mime,
                            ':etichetta' => $etichetta === '' ? null : $etichetta,
                            ':dimensione_bytes' => (int) $size,
                        ]);
                        $success = 'File caricato correttamente.';
                    }
                }
            }
        }
    }

    if ($azione === 'save') {
        $id = (int) ($_POST['id'] ?? 0);
        $valoriAziendaEsistenti = [];
        if ($id > 0) {
            $stmtValori = $pdo->prepare('SELECT organico_medio, fatturato, categoria FROM aziende WHERE id = :id');
            $stmtValori->execute([':id' => $id]);
            $valoriAziendaEsistenti = $stmtValori->fetch() ?: [];
        }
        $partitaIva = trim($_POST['partita_iva'] ?? '');
        $codiceFiscale = strtoupper(trim($_POST['codice_fiscale'] ?? ''));
        $ragioneSociale = trim($_POST['ragione_sociale'] ?? '');
        $iban = strtoupper(str_replace(' ', '', trim($_POST['iban'] ?? '')));
        $tipologiaAzienda = $_POST['tipologia_azienda'] ?? [];
        $codiceFatturazione = trim($_POST['codice_fatturazione'] ?? '');
        $telefono = trim($_POST['telefono'] ?? '');
        $pec = trim($_POST['pec'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $urlSito = trim($_POST['url_sito'] ?? '');
        $sediInput = [];
        $sedeTipi = $_POST['sede_tipo'] ?? [];
        $sedeVie = $_POST['sede_via'] ?? [];
        $sedeNumeriCivici = $_POST['sede_numero_civico'] ?? [];
        $sedeCap = $_POST['sede_cap'] ?? [];
        $sedeRegioni = $_POST['sede_regione'] ?? [];
        $sedeProvince = $_POST['sede_provincia'] ?? [];
        $sedeComuni = $_POST['sede_comune'] ?? [];
        $maxSedi = max(
            is_array($sedeTipi) ? count($sedeTipi) : 0,
            is_array($sedeVie) ? count($sedeVie) : 0,
            is_array($sedeNumeriCivici) ? count($sedeNumeriCivici) : 0,
            is_array($sedeCap) ? count($sedeCap) : 0,
            is_array($sedeRegioni) ? count($sedeRegioni) : 0,
            is_array($sedeProvince) ? count($sedeProvince) : 0,
            is_array($sedeComuni) ? count($sedeComuni) : 0
        );
        for ($i = 0; $i < $maxSedi; $i++) {
            $sede = [
                'tipo_sede' => trim((string)($sedeTipi[$i] ?? '')),
                'via' => trim((string)($sedeVie[$i] ?? '')),
                'numero_civico' => trim((string)($sedeNumeriCivici[$i] ?? '')),
                'cap' => trim((string)($sedeCap[$i] ?? '')),
                'regione' => trim((string)($sedeRegioni[$i] ?? '')),
                'provincia' => strtoupper(trim((string)($sedeProvince[$i] ?? ''))),
                'comune' => trim((string)($sedeComuni[$i] ?? '')),
            ];
            if (implode('', $sede) === '') {
                continue;
            }
            $sediInput[] = $sede;
        }
        $sediForm = $sediInput;

        $referentiInput = [];
        $referenteNomi = $_POST['referente_nome_cognome'] ?? [];
        $referenteTelefoni = $_POST['referente_telefono'] ?? [];
        $referenteEmail = $_POST['referente_email'] ?? [];
        $referenteRuoli = $_POST['referente_ruolo'] ?? [];
        $maxReferenti = max(
            is_array($referenteNomi) ? count($referenteNomi) : 0,
            is_array($referenteTelefoni) ? count($referenteTelefoni) : 0,
            is_array($referenteEmail) ? count($referenteEmail) : 0,
            is_array($referenteRuoli) ? count($referenteRuoli) : 0
        );
        for ($i = 0; $i < $maxReferenti; $i++) {
            $referente = [
                'nome_cognome' => trim((string)($referenteNomi[$i] ?? '')),
                'telefono' => trim((string)($referenteTelefoni[$i] ?? '')),
                'email' => trim((string)($referenteEmail[$i] ?? '')),
                'ruolo' => trim((string)($referenteRuoli[$i] ?? '')),
            ];
            if (implode('', $referente) === '') {
                continue;
            }
            $referentiInput[] = $referente;
        }
        $referentiForm = $referentiInput;

        $rcoUtenteId = ($_POST['rco_utente_id'] ?? '') !== '' ? (int) $_POST['rco_utente_id'] : null;
        $segnalataDaUtenteId = ($_POST['segnalata_da_utente_id'] ?? '') !== '' ? (int) $_POST['segnalata_da_utente_id'] : null;
        $categoria = trim($_POST['categoria'] ?? '');
        $ea = trim($_POST['ea'] ?? '');
        $organicoMedio = trim($_POST['organico_medio'] ?? '');
        $fatturato = trim($_POST['fatturato'] ?? '');
        $conosciutoCome = trim($_POST['conosciuto_come'] ?? '');
        $principaliProdotti = trim($_POST['principali_prodotti'] ?? '');
        $note = trim($_POST['note'] ?? '');
        $promotoreUtenteId = ($_POST['promotore_utente_id'] ?? '') !== '' ? (int) $_POST['promotore_utente_id'] : null;

        $errors = array_merge($errors, companyIdentifierErrors($pdo, $partitaIva, $codiceFiscale, $id));



        if ($ragioneSociale === '' || mb_strlen($ragioneSociale) > 60) {
            $errors[] = 'Ragione Sociale obbligatoria e massimo 60 caratteri.';
        }

        if ($iban !== '' && !preg_match('/^[A-Z]{2}[0-9A-Z]{13,32}$/', $iban)) {
            $errors[] = 'IBAN non valido.';
        }

        if (!is_array($tipologiaAzienda) || !$tipologiaAzienda) {
            $errors[] = 'Seleziona almeno una Tipologia di Azienda.';
        } else {
            $scelte = array_filter($TIPOLOGIE_AZIENDA, fn($tipo) => in_array($tipo, $tipologiaAzienda, true));
            if (count($scelte) !== count($tipologiaAzienda)) {
                $errors[] = 'Le tipologie selezionate non sono valide.';
            }
            $tipologiaAzienda = $scelte;
        }

        if (!$sediInput) {
            $errors[] = 'Inserisci almeno una sede aziendale.';
        }
        foreach ($sediInput as $index => $sede) {
            $numeroSede = $index + 1;
            if (!in_array($sede['tipo_sede'], $TIPI_SEDE, true)) {
                $errors[] = "Tipo sede non valido per la sede {$numeroSede}.";
            }
            if ($sede['via'] === '' || $sede['numero_civico'] === '' || $sede['cap'] === '' || $sede['regione'] === '' || $sede['provincia'] === '' || $sede['comune'] === '') {
                $errors[] = "Completa tutti i campi della sede {$numeroSede}.";
            }
            if ($sede['cap'] !== '' && !preg_match('/^\d{5}$/', $sede['cap'])) {
                $errors[] = "CAP non valido per la sede {$numeroSede}: inserire 5 numeri.";
            }
            if ($sede['provincia'] !== '' && !preg_match('/^[A-Z]{2}$/', $sede['provincia'])) {
                $errors[] = "Provincia non valida per la sede {$numeroSede}: inserire la sigla di 2 lettere.";
            }
        }

        foreach ($referentiInput as $index => $referente) {
            $numeroReferente = $index + 1;
            if ($referente['nome_cognome'] === '') {
                $errors[] = "Nome e cognome obbligatori per il referente {$numeroReferente}.";
            }
            if ($referente['email'] !== '' && !filter_var($referente['email'], FILTER_VALIDATE_EMAIL)) {
                $errors[] = "Email non valida per il referente {$numeroReferente}.";
            }
        }

        if ($rcoUtenteId !== null && !in_array($rcoUtenteId, array_column($utentiRco, 'id'))) {
            $errors[] = 'RCO non valido: seleziona un Amministratore, Responsabile di Area o Consulente.';
        }
        if ($promotoreUtenteId !== null && !in_array($promotoreUtenteId, array_column($utentiPromotori, 'id'))) {
            $errors[] = 'Promotore non valido: seleziona un utente con ruolo Promotore.';
        }
        if ($categoria !== '' && !in_array($categoria, $CATEGORIE_MERCEOLOGICHE, true)
            && $categoria !== ($valoriAziendaEsistenti['categoria'] ?? null)) {
            $errors[] = 'Settore di Attività non valido.';
        }

        if (!in_array($organicoMedio, $ORGANICO_OPTIONS, true)
            && $organicoMedio !== ($valoriAziendaEsistenti['organico_medio'] ?? null)) {
            $errors[] = 'Numero di Dipendenti non valido.';
        }

        if (!in_array($fatturato, $FATTURATO_OPTIONS, true)
            && $fatturato !== ($valoriAziendaEsistenti['fatturato'] ?? null)) {
            $errors[] = 'Fatturato non valido.';
        }

        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Email non valida.';
        }

        if ($pec !== '' && !filter_var($pec, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'PEC non valida.';
        }

        if ($urlSito !== '' && !filter_var($urlSito, FILTER_VALIDATE_URL)) {
            $errors[] = 'URL sito non valido.';
        }

        if (!$errors) {
            $params = [
                ':partita_iva' => $partitaIva !== '' ? $partitaIva : null,
                ':codice_fiscale' => $codiceFiscale !== '' ? $codiceFiscale : null,
                ':ragione_sociale' => $ragioneSociale,
                ':iban' => $iban !== '' ? $iban : null,
                ':tipologia_azienda' => implode(',', $tipologiaAzienda),
                ':codice_fatturazione' => $codiceFatturazione !== '' ? $codiceFatturazione : null,
                ':telefono' => $telefono !== '' ? $telefono : null,
                ':pec' => $pec !== '' ? $pec : null,
                ':email' => $email !== '' ? $email : null,
                ':url_sito' => $urlSito !== '' ? $urlSito : null,
                ':rco_utente_id' => $rcoUtenteId,
                ':segnalata_da_utente_id' => $segnalataDaUtenteId,
                ':categoria' => $categoria !== '' ? $categoria : null,
                ':ea' => $ea !== '' ? $ea : null,
                ':organico_medio' => $organicoMedio,
                ':fatturato' => $fatturato,
                ':conosciuto_come' => $conosciutoCome !== '' ? $conosciutoCome : null,
                ':principali_prodotti' => $principaliProdotti !== '' ? $principaliProdotti : null,
                ':note' => $note !== '' ? $note : null,
                ':promotore_utente_id' => $promotoreUtenteId,
            ];

            if ($id > 0) {
                $sql = 'UPDATE aziende SET
                            partita_iva = :partita_iva,
                            codice_fiscale = :codice_fiscale,
                            ragione_sociale = :ragione_sociale,
                            iban = :iban,
                            tipologia_azienda = :tipologia_azienda,
                            codice_fatturazione = :codice_fatturazione,
                            telefono = :telefono,
                            pec = :pec,
                            email = :email,
                            url_sito = :url_sito,
                            rco_utente_id = :rco_utente_id,
                            segnalata_da_utente_id = :segnalata_da_utente_id,
                            categoria = :categoria,
                            ea = :ea,
                            organico_medio = :organico_medio,
                            fatturato = :fatturato,
                            conosciuto_come = :conosciuto_come,
                            principali_prodotti = :principali_prodotti,
                            note = :note,
                            promotore_utente_id = :promotore_utente_id
                        WHERE id = :id';
                $params[':id'] = $id;
            } else {
                $sql = 'INSERT INTO aziende (
                            partita_iva, codice_fiscale, ragione_sociale, iban, tipologia_azienda, codice_fatturazione,
                            telefono, pec, email, url_sito,
                            rco_utente_id, segnalata_da_utente_id, categoria, ea, organico_medio, fatturato,
                            conosciuto_come, principali_prodotti, note, promotore_utente_id
                        ) VALUES (
                            :partita_iva, :codice_fiscale, :ragione_sociale, :iban, :tipologia_azienda, :codice_fatturazione,
                            :telefono, :pec, :email, :url_sito,
                            :rco_utente_id, :segnalata_da_utente_id, :categoria, :ea, :organico_medio, :fatturato,
                            :conosciuto_come, :principali_prodotti, :note, :promotore_utente_id
                        )';
            }

            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                $aziendaId = $id > 0 ? $id : (int) $pdo->lastInsertId();

                $stmtDeleteSedi = $pdo->prepare('DELETE FROM aziende_sedi WHERE azienda_id = :azienda_id');
                $stmtDeleteSedi->execute([':azienda_id' => $aziendaId]);
                $stmtInsertSede = $pdo->prepare(
                    'INSERT INTO aziende_sedi (azienda_id, tipo_sede, via, numero_civico, cap, regione, provincia, comune)
                     VALUES (:azienda_id, :tipo_sede, :via, :numero_civico, :cap, :regione, :provincia, :comune)'
                );
                foreach ($sediInput as $sede) {
                    $stmtInsertSede->execute([
                        ':azienda_id' => $aziendaId,
                        ':tipo_sede' => $sede['tipo_sede'],
                        ':via' => $sede['via'],
                        ':numero_civico' => $sede['numero_civico'],
                        ':cap' => $sede['cap'],
                        ':regione' => $sede['regione'],
                        ':provincia' => $sede['provincia'],
                        ':comune' => $sede['comune'],
                    ]);
                }

                $stmtDeleteReferenti = $pdo->prepare('DELETE FROM aziende_referenti WHERE azienda_id = :azienda_id');
                $stmtDeleteReferenti->execute([':azienda_id' => $aziendaId]);
                $stmtInsertReferente = $pdo->prepare(
                    'INSERT INTO aziende_referenti (azienda_id, nome_cognome, telefono, email, ruolo)
                     VALUES (:azienda_id, :nome_cognome, :telefono, :email, :ruolo)'
                );
                foreach ($referentiInput as $referente) {
                    $stmtInsertReferente->execute([
                        ':azienda_id' => $aziendaId,
                        ':nome_cognome' => $referente['nome_cognome'],
                        ':telefono' => $referente['telefono'] !== '' ? $referente['telefono'] : null,
                        ':email' => $referente['email'] !== '' ? $referente['email'] : null,
                        ':ruolo' => $referente['ruolo'] !== '' ? $referente['ruolo'] : null,
                    ]);
                }
                $pdo->commit();

                $success = $id > 0 ? 'Azienda aggiornata correttamente.' : 'Azienda creata correttamente.';
                $action = 'list';
                $editId = 0;
                $aziendaInModifica = null;
                $sediForm = [];
                $referentiForm = [];
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                    $errors[] = 'Azienda già censita a sistema con questa Partita IVA.';
                } else {
                    $errors[] = 'Errore durante il salvataggio dell\'azienda.';
                }
            }
        }
    }
}

if ($aziendaInVisualizzazione) {
    $sqlFiles = 'SELECT * FROM aziende_file WHERE azienda_id = :azienda_id';
    $paramsFiles = [':azienda_id' => $viewId];
    if ($filtroEtichetta === 'senza') {
        $sqlFiles .= ' AND etichetta IS NULL';
    } elseif ($filtroEtichetta !== '') {
        $sqlFiles .= ' AND etichetta = :etichetta';
        $paramsFiles[':etichetta'] = $filtroEtichetta;
    }
    $stmtFiles = $pdo->prepare($sqlFiles . ' ORDER BY caricato_il DESC, id DESC');
    $stmtFiles->execute($paramsFiles);
    $filesAzienda = $stmtFiles->fetchAll();
}

$filters = [
    'partita_iva', 'codice_fiscale', 'ragione_sociale', 'iban', 'tipologia_azienda', 'codice_fatturazione', 'telefono',
    'pec', 'email', 'url_sito', 'via', 'numero_civico', 'cap', 'localita', 'regione', 'provincia', 'comune', 'categoria', 'ea',
    'organico_medio', 'fatturato', 'conosciuto_come', 'principali_prodotti', 'note', 'rco_utente_id',
    'segnalata_da_utente_id', 'promotore_utente_id',
];

$where = [];
$params = [];
foreach ($filters as $field) {
    $key = 'f_' . $field;
    $value = trim((string) ($_GET[$key] ?? ''));
    if ($value === '') {
        continue;
    }

    if ($field === 'tipologia_azienda') {
        $where[] = "FIND_IN_SET(:$key, a.tipologia_azienda) > 0";
        $params[":$key"] = $value;
    } elseif ($field === 'regione') {
        $where[] = "EXISTS (
            SELECT 1
            FROM aziende_sedi sede_filtro
            WHERE sede_filtro.azienda_id = a.id
              AND sede_filtro.regione = :$key
        )";
        $params[":$key"] = $value;
    } elseif (in_array($field, ['rco_utente_id', 'segnalata_da_utente_id', 'promotore_utente_id'], true)) {
        $where[] = "a.$field = :$key";
        $params[":$key"] = (int) $value;
    } else {
        $where[] = "a.$field LIKE :$key";
        $params[":$key"] = '%' . $value . '%';
    }
}

$sqlList = 'SELECT a.*, '
    . 'CONCAT(r.nome, " ", r.cognome) AS rco_nome, '
    . 'CONCAT(s.nome, " ", s.cognome) AS segnalata_nome, '
    . 'CONCAT(p.nome, " ", p.cognome) AS promotore_nome '
    . 'FROM aziende a '
    . 'LEFT JOIN utenti r ON r.id = a.rco_utente_id '
    . 'LEFT JOIN utenti s ON s.id = a.segnalata_da_utente_id '
    . 'LEFT JOIN utenti p ON p.id = a.promotore_utente_id ';

if ($where) {
    $sqlList .= 'WHERE ' . implode(' AND ', $where);
}

$sqlList .= ' ORDER BY a.id DESC';
$stmtList = $pdo->prepare($sqlList);
$stmtList->execute($params);
$aziende = $stmtList->fetchAll();

$utenteLoggato = currentUser();
renderHeader('Simplex - Aziende');

$formData = $aziendaInModifica ?: [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['azione'] ?? '') === 'save' && $errors) {
    $formData = $_POST;
}
// Retain an existing legacy value on edit rather than silently reclassifying the company.
$formSelectOptions = [
    'organico_medio' => $ORGANICO_OPTIONS,
    'fatturato' => $FATTURATO_OPTIONS,
    'categoria' => $CATEGORIE_MERCEOLOGICHE,
];
foreach ($formSelectOptions as $campo => &$opzioni) {
    $valorePrecedente = $aziendaInModifica[$campo] ?? $valoriAziendaEsistenti[$campo] ?? '';
    if ($valorePrecedente !== '' && !in_array($valorePrecedente, $opzioni, true)) {
        $opzioni[] = $valorePrecedente;
    }
}
unset($opzioni);
$formTipologie = isset($formData['tipologia_azienda'])
    ? (is_array($formData['tipologia_azienda']) ? $formData['tipologia_azienda'] : explode(',', (string) $formData['tipologia_azienda']))
    : [];
$sediFormJson = json_encode($sediForm, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
$referentiFormJson = json_encode($referentiForm, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
?>
<div class="container-fluid">
    <div class="row">
        <nav class="col-12 col-md-3 col-lg-2 sidebar p-3">
            <h1 class="h4 text-white mb-4">Simplex</h1>
            <ul class="nav nav-pills flex-column gap-2 mb-3">
                <li class="nav-item"><a <?= navAttributes('bacheca.php') ?> href="bacheca.php"><?= menuIcon('Bacheca') ?> Bacheca</a></li>
                <li class="nav-item"><a <?= navAttributes('offerte.php') ?> href="offerte.php"><?= menuIcon('Offerte') ?> Offerte</a></li>
                <li class="nav-item"><a <?= navAttributes('commesse.php') ?> href="commesse.php"><?= menuIcon('Commesse') ?> Commesse</a></li>

                <li class="nav-item">
                    <a class="nav-link d-flex justify-content-between align-items-center<?= navGroupActive('Anagrafiche') ? ' active' : '' ?>" data-bs-toggle="collapse" href="#menuAnagrafiche" role="button" aria-expanded="<?= navGroupActive('Anagrafiche') ? 'true' : 'false' ?>" aria-controls="menuAnagrafiche">
                        <span><?= menuIcon('Anagrafiche') ?> Anagrafiche</span><span>▾</span>
                    </a>
                    <ul class="nav flex-column ms-3 collapse<?= navGroupActive('Anagrafiche') ? ' show' : '' ?>" id="menuAnagrafiche">
                        <li class="nav-item"><a <?= navAttributes('utenti.php') ?> href="utenti.php"><?= menuIcon('Utenti') ?> Utenti</a></li>
                        <li class="nav-item"><a <?= navAttributes('aziende.php') ?> href="aziende.php"><?= menuIcon('Aziende') ?> Aziende</a></li>
                        <li class="nav-item"><a <?= navAttributes('enti_certificazione.php') ?> href="enti_certificazione.php"><?= menuIcon('Enti di Certificazione') ?> Enti di Certificazione</a></li>
                    </ul>
                </li>

                <li class="nav-item">
                    <a class="nav-link d-flex justify-content-between align-items-center<?= navGroupActive('Amministrazione') ? ' active' : '' ?>" data-bs-toggle="collapse" href="#menuAmministrazione" role="button" aria-expanded="<?= navGroupActive('Amministrazione') ? 'true' : 'false' ?>" aria-controls="menuAmministrazione">
                        <span><?= menuIcon('Amministrazione') ?> Amministrazione</span><span>▾</span>
                    </a>
                    <ul class="nav flex-column ms-3 collapse<?= navGroupActive('Amministrazione') ? ' show' : '' ?>" id="menuAmministrazione">
                        <li class="nav-item"><a <?= navAttributes('amministrazione_produzione.php') ?> href="amministrazione_produzione.php"><?= menuIcon('Produzione') ?> Produzione</a></li>
                        <li class="nav-item"><a <?= navAttributes('proforme.php') ?> href="proforme.php"><?= menuIcon('Pro-Forma') ?> Pro-Forma</a></li>
                        <li class="nav-item"><a <?= navAttributes('fatture.php') ?> href="fatture.php"><?= menuIcon('Fatture') ?> Fatture</a></li>
                        <li class="nav-item"><a <?= navAttributes('pagamenti.php') ?> href="pagamenti.php"><?= menuIcon('Pagamenti') ?> Pagamenti</a></li>
                    </ul>
                </li>

                <li class="nav-item"><a class="nav-link disabled" href="#"><?= menuIcon('Impostazioni') ?> Impostazioni</a></li>
            </ul>

            <?php if ($utenteLoggato): ?>
                <div class="text-white small border-top pt-3">
                    <div>Connesso come:</div>
                    <strong><?= htmlspecialchars($utenteLoggato['nome_completo']) ?></strong><br>
                    <span class="text-light-emphasis"><?= htmlspecialchars($utenteLoggato['nome_utente']) ?></span>
                    <div class="mt-2">
                        <a class="btn btn-outline-light btn-sm" href="logout.php"><?= menuIcon('Logout') ?> Logout</a>
                    </div>
                </div>

            <?php endif; ?>
        </nav>

        <main class="col-12 col-md-9 col-lg-10 p-4">
            <div class="d-flex justify-content-between align-items-center mb-4">
                <h2 class="mb-0">Gestione Aziende</h2>
                <a class="btn btn-primary" href="aziende.php?action=new">Nuova Azienda</a>
            </div>

            <?php if ($success): ?>
                <div class="alert alert-success"><?= htmlspecialchars($success) ?></div>
            <?php endif; ?>

            <?php foreach ($errors as $error): ?>
                <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
            <?php endforeach; ?>

            <?php if ($action === 'new' || $editId > 0): ?>
                <div class="card mb-4">
                    <div class="card-header"><?= $editId > 0 ? 'Modifica Azienda' : 'Nuova Azienda' ?></div>
                    <div class="card-body">
                        <form method="post" class="row g-3">
<input type="hidden" name="csrf_company" value="<?= $_SESSION['csrf_company'] ?>">
                            <input type="hidden" name="azione" value="save">
                            <input type="hidden" name="id" value="<?= (int)($formData['id'] ?? 0) ?>">

                            <div class="col-md-4">
                                <label class="form-label">Partita IVA</label>
                                <input class="form-control" name="partita_iva" maxlength="11" value="<?= htmlspecialchars($formData['partita_iva'] ?? '') ?>">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Codice Fiscale (obbligatorio senza Partita IVA)</label>
                                <input class="form-control" name="codice_fiscale" maxlength="16" value="<?= htmlspecialchars($formData['codice_fiscale'] ?? '') ?>">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Ragione Sociale *</label>
                                <input class="form-control" name="ragione_sociale" maxlength="60" required value="<?= htmlspecialchars($formData['ragione_sociale'] ?? '') ?>">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">IBAN</label>
                                <input class="form-control" name="iban" value="<?= htmlspecialchars($formData['iban'] ?? '') ?>">
                            </div>
                            <fieldset class="col-md-8" id="tipologia_azienda" aria-describedby="tipologia-aiuto">
                                <legend class="form-label fs-6 float-none">Tipologia *</legend>
                                <div class="d-flex flex-wrap gap-2">
                                    <?php foreach ($TIPOLOGIE_AZIENDA as $tip): ?>
                                        <label class="tipo-azienda d-flex align-items-center gap-2 px-3 py-2 rounded">
                                            <input class="form-check-input m-0" type="checkbox" name="tipologia_azienda[]" value="<?= htmlspecialchars($tip) ?>" <?= in_array($tip, $formTipologie, true) ? 'checked' : '' ?>>
                                            <?= htmlspecialchars($tip) ?>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                                <div class="form-text" id="tipologia-aiuto">Puoi scegliere più tipologie</div>
                            </fieldset>

                            <div class="col-md-4"><label class="form-label">Codice fatturazione</label><input class="form-control" name="codice_fatturazione" value="<?= htmlspecialchars($formData['codice_fatturazione'] ?? '') ?>"></div>
                            <div class="col-md-4"><label class="form-label">Recapiti Telefonici</label><input class="form-control" name="telefono" value="<?= htmlspecialchars($formData['telefono'] ?? '') ?>"></div>
                            <div class="col-md-4"><label class="form-label">PEC</label><input type="email" class="form-control" name="pec" value="<?= htmlspecialchars($formData['pec'] ?? '') ?>"></div>
                            <div class="col-md-4"><label class="form-label">Email</label><input type="email" class="form-control" name="email" value="<?= htmlspecialchars($formData['email'] ?? '') ?>"></div>
                            <div class="col-md-4"><label class="form-label">Url sito</label><input class="form-control" name="url_sito" value="<?= htmlspecialchars($formData['url_sito'] ?? '') ?>"></div>

                            <div class="col-12">
                                <div class="card border-secondary-subtle">
                                    <div class="card-header d-flex justify-content-between align-items-center">
                                        <span>Sedi aziendali *</span>
                                        <button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="modal" data-bs-target="#modalSede">Aggiungi Sede</button>
                                    </div>
                                    <div class="card-body">
                                        <div id="sedi-hidden-fields"></div>
                                        <div class="table-responsive">
                                            <table class="table table-sm align-middle mb-0">
                                                <thead>
                                                    <tr>
                                                        <th>Tipo sede</th>
                                                        <th>Indirizzo</th>
                                                        <th>CAP</th>
                                                        <th>Comune</th>
                                                        <th>Provincia</th>
                                                        <th>Regione</th>
                                                        <th>Azioni</th>
                                                    </tr>
                                                </thead>
                                                <tbody id="sedi-table-body">
                                                    <tr id="sedi-empty-row"><td colspan="7" class="text-center text-muted py-3">Nessuna sede inserita.</td></tr>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="col-12">
                                <div class="card border-secondary-subtle">
                                    <div class="card-header d-flex justify-content-between align-items-center">
                                        <span>Referenti aziendali</span>
                                        <button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="modal" data-bs-target="#modalReferente">Aggiungi Referente</button>
                                    </div>
                                    <div class="card-body">
                                        <div id="referenti-hidden-fields"></div>
                                        <div class="table-responsive">
                                            <table class="table table-sm align-middle mb-0">
                                                <thead>
                                                    <tr>
                                                        <th>Nome e Cognome</th>
                                                        <th>Telefono</th>
                                                        <th>Email</th>
                                                        <th>Ruolo</th>
                                                        <th>Azioni</th>
                                                    </tr>
                                                </thead>
                                                <tbody id="referenti-table-body">
                                                    <tr><td colspan="5" class="text-center text-muted py-3">Nessun referente inserito.</td></tr>
                                                </tbody>
                                            </table>
                                        </div>
                                        <div class="form-text mt-2">Puoi attribuire uno o più referenti all'azienda. Il nome e cognome sono obbligatori per ogni referente inserito.</div>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-4">
                                <label class="form-label">RCO</label>
                                <select class="form-select" name="rco_utente_id">
                                    <option value="">-- Seleziona --</option>
                                    <?php foreach ($utentiRco as $utente): ?>
                                        <option value="<?= (int)$utente['id'] ?>" <?= ((int)($formData['rco_utente_id'] ?? 0) === (int)$utente['id']) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($utente['nome'] . ' ' . $utente['cognome']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Segnalata da</label>
                                <select class="form-select" name="segnalata_da_utente_id">
                                    <option value="">-- Seleziona --</option>
                                    <?php foreach ($utenti as $utente): ?>
                                        <option value="<?= (int)$utente['id'] ?>" <?= ((int)($formData['segnalata_da_utente_id'] ?? 0) === (int)$utente['id']) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($utente['nome'] . ' ' . $utente['cognome']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Settore di Attività</label>
                                <select class="form-select" name="categoria">
                                    <option value="">-- Seleziona --</option>
                                    <?php foreach ($formSelectOptions['categoria'] as $categoria): ?>
                                        <option value="<?= htmlspecialchars($categoria) ?>" <?= (($formData['categoria'] ?? '') === $categoria) ? 'selected' : '' ?>><?= htmlspecialchars($categoria) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label">EA</label>
                                <select class="form-select" name="ea">
                                    <option value="">-- Seleziona --</option>
                                    <?php foreach ($EA_OPTIONS as $ea): ?>
                                        <option value="<?= htmlspecialchars($ea) ?>" <?= (($formData['ea'] ?? '') === $ea) ? 'selected' : '' ?>><?= htmlspecialchars($ea) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label">Numero di Dipendenti *</label>
                                <select class="form-select" name="organico_medio" required>
                                    <option value="">-- Seleziona --</option>
                                    <?php foreach ($formSelectOptions['organico_medio'] as $option): ?>
                                        <option value="<?= htmlspecialchars($option) ?>" <?= (($formData['organico_medio'] ?? '') === $option) ? 'selected' : '' ?>><?= htmlspecialchars($option) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label">Fatturato *</label>
                                <select class="form-select" name="fatturato" required>
                                    <option value="">-- Seleziona --</option>
                                    <?php foreach ($formSelectOptions['fatturato'] as $option): ?>
                                        <option value="<?= htmlspecialchars($option) ?>" <?= (($formData['fatturato'] ?? '') === $option) ? 'selected' : '' ?>><?= htmlspecialchars($option) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-md-4">
                                <label class="form-label">Conosciuto Come</label>
                                <select class="form-select" name="conosciuto_come">
                                    <option value="">-- Seleziona --</option>
                                    <?php foreach ($CONOSCIUTO_COME_OPTIONS as $opzione): ?>
                                        <option value="<?= htmlspecialchars($opzione) ?>" <?= (($formData['conosciuto_come'] ?? '') === $opzione) ? 'selected' : '' ?>><?= htmlspecialchars($opzione) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-8">
                                <label class="form-label">Promotore</label>
                                <select class="form-select" name="promotore_utente_id">
                                    <option value="">-- Seleziona --</option>
                                    <?php foreach ($utentiPromotori as $utentePromotore): ?>
                                        <option value="<?= (int)$utentePromotore['id'] ?>" <?= ((int)($formData['promotore_utente_id'] ?? 0) === (int)$utentePromotore['id']) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($utentePromotore['nome'] . ' ' . $utentePromotore['cognome']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-12"><label class="form-label">Principali Prodotti</label><textarea class="form-control" name="principali_prodotti" rows="2"><?= htmlspecialchars($formData['principali_prodotti'] ?? '') ?></textarea></div>
                            <div class="col-12"><label class="form-label">Note</label><textarea class="form-control" name="note" rows="3"><?= htmlspecialchars($formData['note'] ?? '') ?></textarea></div>

                            <div class="col-12 d-flex gap-2">
                                <button class="btn btn-primary" type="submit">Salva Azienda</button>
                                <a class="btn btn-outline-secondary" href="aziende.php">Annulla</a>
                            </div>
                        </form>
                    </div>
                </div>

                <div class="modal fade" id="modalSede" tabindex="-1" aria-labelledby="modalSedeLabel" aria-hidden="true">
                    <div class="modal-dialog modal-lg">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h5 class="modal-title" id="modalSedeLabel">Aggiungi Sede</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
                            </div>
                            <div class="modal-body">
                                <div class="row g-3" id="sede-modal-form">
                                    <div class="col-md-4">
                                        <label class="form-label" for="sede_tipo">Tipo sede *</label>
                                        <select class="form-select" id="sede_tipo">
                                            <option value="">-- Seleziona --</option>
                                            <?php foreach ($TIPI_SEDE as $tipoSede): ?>
                                                <option value="<?= htmlspecialchars($tipoSede) ?>"><?= htmlspecialchars($tipoSede) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-6"><label class="form-label" for="sede_via">Via *</label><input class="form-control" id="sede_via"></div>
                                    <div class="col-md-2"><label class="form-label" for="sede_numero_civico">Numero civico *</label><input class="form-control" id="sede_numero_civico"></div>
                                    <div class="col-md-3"><label class="form-label" for="sede_cap">CAP *</label><input class="form-control" id="sede_cap" maxlength="5"></div>
                                    <div class="col-md-3">
                                        <label class="form-label" for="sede_regione">Regione *</label>
                                        <select class="form-select js-regione" id="sede_regione">
                                            <option value="">-- Seleziona --</option>
                                            <?php foreach ($REGIONI_ITALIA as $regione): ?>
                                                <option value="<?= htmlspecialchars($regione) ?>"><?= htmlspecialchars($regione) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label" for="sede_provincia">Provincia *</label>
                                        <select class="form-select js-provincia" id="sede_provincia">
                                            <option value="">-- Seleziona prima la regione --</option>
                                        </select>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label" for="sede_comune">Comune *</label>
                                        <select class="form-select js-comune" id="sede_comune">
                                            <option value="">-- Seleziona prima la provincia --</option>
                                        </select>
                                    </div>
                                    <div class="col-12"><div class="alert alert-danger d-none mb-0" id="sede-modal-error" role="alert"></div></div>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Annulla</button>
                                <button type="button" class="btn btn-primary" id="salva-sede">Salva Sede</button>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="modal fade" id="modalReferente" tabindex="-1" aria-labelledby="modalReferenteLabel" aria-hidden="true">
                    <div class="modal-dialog">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h5 class="modal-title" id="modalReferenteLabel">Aggiungi Referente</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
                            </div>
                            <div class="modal-body">
                                <div class="row g-3" id="referente-modal-form">
                                    <div class="col-12"><label class="form-label">Nome e Cognome *</label><input class="form-control" id="referente_nome_cognome" maxlength="120"></div>
                                    <div class="col-md-6"><label class="form-label">Telefono</label><input class="form-control" id="referente_telefono" maxlength="30"></div>
                                    <div class="col-md-6"><label class="form-label">Email</label><input type="email" class="form-control" id="referente_email" maxlength="100"></div>
                                    <div class="col-12"><label class="form-label">Ruolo</label><input class="form-control" id="referente_ruolo" maxlength="80"></div>
                                    <div class="col-12"><div class="alert alert-danger d-none mb-0" id="referente-modal-error"></div></div>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Annulla</button>
                                <button type="button" class="btn btn-primary" id="salva-referente">Salva Referente</button>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($aziendaInVisualizzazione): ?>
                <div class="card mb-4">
                    <div class="card-header">Dettaglio Azienda</div>
                    <div class="card-body">
                        <div class="row g-3">
                            <?php foreach ($aziendaInVisualizzazione as $campo => $valore): ?>
                                <div class="col-md-4"><strong><?= htmlspecialchars((string)$campo) ?>:</strong> <?= htmlspecialchars(preg_match('/(^data_|_il$|created_at$|aggiornato_il$)/', (string)$campo) ? formatDateIt($valore) : (string)($valore ?? '-')) ?></div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <div class="card mb-4">
                    <div class="card-header">Sedi Azienda</div>
                    <div class="table-responsive">
                        <table class="table table-sm table-striped align-middle mb-0">
                            <thead><tr><th>Tipo sede</th><th>Via</th><th>Numero civico</th><th>CAP</th><th>Regione</th><th>Provincia</th><th>Comune</th></tr></thead>
                            <tbody>
                            <?php if (!$sediAzienda): ?><tr><td colspan="7" class="text-center text-muted py-3">Nessuna sede inserita.</td></tr><?php endif; ?>
                            <?php foreach ($sediAzienda as $sede): ?>
                                <tr>
                                    <td><?= htmlspecialchars($sede['tipo_sede']) ?></td>
                                    <td><?= htmlspecialchars($sede['via']) ?></td>
                                    <td><?= htmlspecialchars($sede['numero_civico']) ?></td>
                                    <td><?= htmlspecialchars($sede['cap']) ?></td>
                                    <td><?= htmlspecialchars($sede['regione']) ?></td>
                                    <td><?= htmlspecialchars($sede['provincia']) ?></td>
                                    <td><?= htmlspecialchars($sede['comune']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="card mb-4">
                    <div class="card-header">Referenti Azienda</div>
                    <div class="table-responsive">
                        <table class="table table-sm table-striped align-middle mb-0">
                            <thead><tr><th>Nome e Cognome</th><th>Telefono</th><th>Email</th><th>Ruolo</th></tr></thead>
                            <tbody>
                            <?php if (!$referentiAzienda): ?><tr><td colspan="4" class="text-center text-muted py-3">Nessun referente inserito.</td></tr><?php endif; ?>
                            <?php foreach ($referentiAzienda as $referente): ?>
                                <tr>
                                    <td><?= htmlspecialchars($referente['nome_cognome']) ?></td>
                                    <td><?= htmlspecialchars($referente['telefono'] ?? '-') ?></td>
                                    <td>
                                        <?php if (!empty($referente['email'])): ?>
                                            <a href="mailto:<?= htmlspecialchars($referente['email']) ?>"><?= htmlspecialchars($referente['email']) ?></a>
                                        <?php else: ?>
                                            -
                                        <?php endif; ?>
                                    </td>
                                    <td><?= htmlspecialchars($referente['ruolo'] ?? '-') ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="card mb-4">
                    <div class="card-header">Documenti Azienda</div>
                    <div class="card-body">
                        <form method="post" enctype="multipart/form-data" class="row g-2 mb-3 align-items-end">
<input type="hidden" name="csrf_company" value="<?= $_SESSION['csrf_company'] ?>">
                            <input type="hidden" name="azione" value="upload_file">
                            <input type="hidden" name="id" value="<?= (int)$aziendaInVisualizzazione['id'] ?>">
                            <div class="col-md-5">
                                <label class="form-label" for="allegato">File</label>
                                <input type="file" class="form-control" name="allegato" id="allegato" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="etichetta">Etichetta</label>
                                <select class="form-select" name="etichetta" id="etichetta">
                                    <option value="">Senza etichetta</option>
                                    <?php foreach ($ETICHETTE_FILE as $voce): ?>
                                        <option value="<?= htmlspecialchars($voce) ?>"><?= htmlspecialchars($voce) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3 d-grid"><button class="btn btn-outline-primary" type="submit">Carica file</button></div>
                        </form>
                        <form method="get" class="d-flex flex-wrap align-items-center gap-2 mb-3">
                            <input type="hidden" name="view" value="<?= $viewId ?>">
                            <label for="etichetta_file">Filtra per etichetta</label>
                            <select class="form-select w-auto" name="etichetta_file" id="etichetta_file">
                                <option value="">Tutti</option>
                                <?php foreach ($ETICHETTE_FILE as $voce): ?>
                                    <option value="<?= htmlspecialchars($voce) ?>" <?= $filtroEtichetta === $voce ? 'selected' : '' ?>><?= htmlspecialchars($voce) ?></option>
                                <?php endforeach; ?>
                                <option value="senza" <?= $filtroEtichetta === 'senza' ? 'selected' : '' ?>>Senza etichetta</option>
                            </select>
                            <button class="btn btn-outline-secondary" type="submit">Filtra</button>
                        </form>
                        <div class="table-responsive">
                            <table class="table table-sm table-striped align-middle mb-0">
                                <thead><tr><th>Nome file</th><th>Etichetta</th><th>Tipo</th><th>Dimensione</th><th>Caricato il</th><th>Azioni</th></tr></thead>
                                <tbody>
                                <?php if (!$filesAzienda): ?>
                                    <tr><td colspan="6" class="text-center text-muted py-3"><?= $filtroEtichetta !== '' ? 'Nessun documento per questa etichetta' : 'Nessun file caricato.' ?></td></tr>
                                <?php endif; ?>
                                <?php foreach ($filesAzienda as $file): ?>
                                    <tr>
                                        <td><?= htmlspecialchars($file['nome_originale']) ?></td>
                                        <td><span class="badge text-bg-<?= $file['etichetta'] === null ? 'secondary' : 'primary' ?>"><?= htmlspecialchars($file['etichetta'] ?? 'Senza etichetta') ?></span></td>
                                        <td><?= htmlspecialchars($file['mime_type'] ?? '-') ?></td>
                                        <td><?= htmlspecialchars((string)$file['dimensione_bytes']) ?> bytes</td>
                                        <td><?= htmlspecialchars(formatDateIt($file['caricato_il'] ?? null)) ?></td>
                                        <td>
                                            <a class="btn btn-sm btn-outline-secondary" href="download_azienda_file.php?id=<?= (int)$file['id'] ?>&mode=view" target="_blank">Visualizza</a>
                                            <a class="btn btn-sm btn-outline-primary" href="download_azienda_file.php?id=<?= (int)$file['id'] ?>&mode=download">Scarica</a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($action !== 'new' && $editId <= 0): ?>
            <div class="card mb-4">
                <div class="card-header">Filtri Aziende</div>
                <div class="card-body">
                    <form method="get" class="row g-2">
                        <div class="col-md-2"><input class="form-control" name="f_partita_iva" placeholder="P.IVA" value="<?= htmlspecialchars($_GET['f_partita_iva'] ?? '') ?>"></div>
                        <div class="col-md-2"><input class="form-control" name="f_codice_fiscale" placeholder="Cod. Fiscale" value="<?= htmlspecialchars($_GET['f_codice_fiscale'] ?? '') ?>"></div>
                        <div class="col-md-3"><input class="form-control" name="f_ragione_sociale" placeholder="Ragione Sociale" value="<?= htmlspecialchars($_GET['f_ragione_sociale'] ?? '') ?>"></div>
                        <div class="col-md-2"><input class="form-control" name="f_telefono" placeholder="Telefono" value="<?= htmlspecialchars($_GET['f_telefono'] ?? '') ?>"></div>
                        <div class="col-md-3"><input class="form-control" name="f_email" placeholder="Email" value="<?= htmlspecialchars($_GET['f_email'] ?? '') ?>"></div>
                        <div class="col-md-3"><input class="form-control" name="f_pec" placeholder="PEC" value="<?= htmlspecialchars($_GET['f_pec'] ?? '') ?>"></div>
                        <div class="col-md-3"><input class="form-control" name="f_url_sito" placeholder="URL" value="<?= htmlspecialchars($_GET['f_url_sito'] ?? '') ?>"></div>
                        <div class="col-md-2"><input class="form-control" name="f_via" placeholder="Via" value="<?= htmlspecialchars($_GET['f_via'] ?? '') ?>"></div>
                        <div class="col-md-2"><input class="form-control" name="f_numero_civico" placeholder="Civico" value="<?= htmlspecialchars($_GET['f_numero_civico'] ?? '') ?>"></div>
                        <div class="col-md-2"><input class="form-control" name="f_cap" placeholder="CAP" value="<?= htmlspecialchars($_GET['f_cap'] ?? '') ?>"></div>
                        <div class="col-md-2"><input class="form-control" name="f_localita" placeholder="Località" value="<?= htmlspecialchars($_GET['f_localita'] ?? '') ?>"></div>
                        <div class="col-md-3">
                            <select class="form-select" name="f_regione" aria-label="Filtra per regione delle sedi">
                                <option value="">Tutte le regioni</option>
                                <?php foreach ($REGIONI_ITALIA as $regione): ?>
                                    <option value="<?= htmlspecialchars($regione) ?>" <?= (($_GET['f_regione'] ?? '') === $regione) ? 'selected' : '' ?>><?= htmlspecialchars($regione) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-1"><input class="form-control" name="f_provincia" placeholder="PR" value="<?= htmlspecialchars($_GET['f_provincia'] ?? '') ?>"></div>
                        <div class="col-md-2"><input class="form-control" name="f_organico_medio" placeholder="Numero di Dipendenti" value="<?= htmlspecialchars($_GET['f_organico_medio'] ?? '') ?>"></div>
                        <div class="col-md-2"><input class="form-control" name="f_fatturato" placeholder="Fatturato" value="<?= htmlspecialchars($_GET['f_fatturato'] ?? '') ?>"></div>

                        <div class="col-md-3">
                            <select class="form-select" name="f_tipologia_azienda">
                                <option value="">Tipologia</option>
                                <?php foreach ($TIPOLOGIE_AZIENDA as $tip): ?>
                                    <option value="<?= htmlspecialchars($tip) ?>" <?= (($_GET['f_tipologia_azienda'] ?? '') === $tip) ? 'selected' : '' ?>><?= htmlspecialchars($tip) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <select class="form-select" name="f_categoria">
                                <option value="">Settore di Attività</option>
                                <?php foreach ($CATEGORIE_MERCEOLOGICHE as $categoria): ?>
                                    <option value="<?= htmlspecialchars($categoria) ?>" <?= (($_GET['f_categoria'] ?? '') === $categoria) ? 'selected' : '' ?>><?= htmlspecialchars($categoria) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <select class="form-select" name="f_ea">
                                <option value="">EA</option>
                                <?php foreach ($EA_OPTIONS as $ea): ?>
                                    <option value="<?= htmlspecialchars($ea) ?>" <?= (($_GET['f_ea'] ?? '') === $ea) ? 'selected' : '' ?>><?= htmlspecialchars($ea) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <select class="form-select" name="f_conosciuto_come">
                                <option value="">Conosciuto Come</option>
                                <?php foreach ($CONOSCIUTO_COME_OPTIONS as $opzione): ?>
                                    <option value="<?= htmlspecialchars($opzione) ?>" <?= (($_GET['f_conosciuto_come'] ?? '') === $opzione) ? 'selected' : '' ?>><?= htmlspecialchars($opzione) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-4">
                            <select class="form-select" name="f_rco_utente_id">
                                <option value="">RCO</option>
                                <?php foreach ($utentiRco as $utente): ?>
                                    <option value="<?= (int)$utente['id'] ?>" <?= ((string)($_GET['f_rco_utente_id'] ?? '') === (string)$utente['id']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($utente['nome'] . ' ' . $utente['cognome']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <select class="form-select" name="f_segnalata_da_utente_id">
                                <option value="">Segnalata da</option>
                                <?php foreach ($utenti as $utente): ?>
                                    <option value="<?= (int)$utente['id'] ?>" <?= ((string)($_GET['f_segnalata_da_utente_id'] ?? '') === (string)$utente['id']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($utente['nome'] . ' ' . $utente['cognome']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <select class="form-select" name="f_promotore_utente_id">
                                <option value="">Promotore</option>
                                <?php foreach ($utentiPromotori as $utentePromotore): ?>
                                    <option value="<?= (int)$utentePromotore['id'] ?>" <?= ((string)($_GET['f_promotore_utente_id'] ?? '') === (string)$utentePromotore['id']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($utentePromotore['nome'] . ' ' . $utentePromotore['cognome']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-6"><input class="form-control" name="f_principali_prodotti" placeholder="Principali prodotti" value="<?= htmlspecialchars($_GET['f_principali_prodotti'] ?? '') ?>"></div>
                        <div class="col-md-6"><input class="form-control" name="f_note" placeholder="Note" value="<?= htmlspecialchars($_GET['f_note'] ?? '') ?>"></div>
                        <div class="col-md-2"><input class="form-control" name="f_iban" placeholder="IBAN" value="<?= htmlspecialchars($_GET['f_iban'] ?? '') ?>"></div>
                        <div class="col-md-2"><input class="form-control" name="f_codice_fatturazione" placeholder="Cod. fatturazione" value="<?= htmlspecialchars($_GET['f_codice_fatturazione'] ?? '') ?>"></div>

                        <div class="col-12 d-flex gap-2">
                            <button class="btn btn-outline-primary" type="submit">Filtra</button>
                            <a class="btn btn-outline-secondary" href="aziende.php">Reset</a>
                        </div>
                    </form>
                </div>
            </div>

            <div class="card">
                <div class="card-header">Elenco Aziende</div>
                <div class="table-responsive">
                    <table class="table table-striped table-hover mb-0 align-middle">
                        <thead class="table-light">
                        <tr>
                            <th>P.IVA</th>
                            <th>Ragione Sociale</th>
                            <th>Tipologia</th>
                            <th>Email</th>
                            <th>Telefono</th>
                            <th>RCO</th>
                            <th>Azioni</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php if (!$aziende): ?>
                            <tr><td colspan="7" class="text-center text-muted py-4">Nessuna azienda trovata.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($aziende as $azienda): ?>
                            <tr>
                                <td><?= htmlspecialchars($azienda['partita_iva'] ?? '-') ?></td>
                                <td><?= htmlspecialchars($azienda['ragione_sociale']) ?></td>
                                <td><?= htmlspecialchars($azienda['tipologia_azienda']) ?></td>
                                <td><?= htmlspecialchars($azienda['email'] ?? '-') ?></td>
                                <td><?= htmlspecialchars($azienda['telefono'] ?? '-') ?></td>
                                <td><?= htmlspecialchars(trim((string)($azienda['rco_nome'] ?? '')) ?: '-') ?></td>
                                <td>
                                    <div class="d-flex gap-1">
                                        <a class="btn btn-sm btn-outline-secondary" href="aziende.php?view=<?= (int)$azienda['id'] ?>">Visualizza</a>
                                        <a class="btn btn-sm btn-outline-primary" href="aziende.php?edit=<?= (int)$azienda['id'] ?>">Modifica</a>
                                        <form method="post" onsubmit="return confirm('Confermi eliminazione azienda?');">
<input type="hidden" name="csrf_company" value="<?= $_SESSION['csrf_company'] ?>">
                                            <input type="hidden" name="azione" value="delete">
                                            <input type="hidden" name="id" value="<?= (int)$azienda['id'] ?>">
                                            <button class="btn btn-sm btn-outline-danger" type="submit">Elimina</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <?php endif; ?>
        </main>
    </div>
</div>
<script>
const tipologieAzienda = document.querySelectorAll('input[name="tipologia_azienda[]"]');
if (tipologieAzienda.length) {
    const validaTipologie = () => {
        const scelta = [...tipologieAzienda].some(input => input.checked);
        tipologieAzienda[0].setCustomValidity(scelta ? '' : 'Seleziona almeno una tipologia di azienda.');
    };
    tipologieAzienda.forEach(input => input.addEventListener('change', validaTipologie));
    validaTipologie();
}

const comuniDatasetUrl = 'https://raw.githubusercontent.com/matteocontrini/comuni-json/master/comuni.json';
let comuniItaliaCache = null;

function normalizeProvincia(item) {
    return (item?.provincia?.sigla || item?.sigla || '').toString().trim().toUpperCase();
}

function normalizeRegione(item) {
    return (item?.regione?.nome || item?.regione || '').toString().trim();
}

function normalizeComune(item) {
    return (item?.nome || item?.comune || '').toString().trim();
}

async function loadComuniDataset() {
    if (comuniItaliaCache) return comuniItaliaCache;
    const response = await fetch(comuniDatasetUrl);
    if (!response.ok) throw new Error('Impossibile caricare dataset comuni/province.');
    comuniItaliaCache = await response.json();
    return comuniItaliaCache;
}

function fillSelectOptions(select, values, placeholder, selectedValue = '') {
    if (!select) return;
    const normalizedSelected = (selectedValue || '').toString();
    select.innerHTML = `<option value="">${placeholder}</option>`;
    // Conserva una selezione storica anche se il comune non figura più nel dataset.
    if (normalizedSelected && !values.includes(normalizedSelected)) values.push(normalizedSelected);
    values.forEach((value) => {
        const option = document.createElement('option');
        option.value = value;
        option.textContent = value;
        if (value === normalizedSelected) option.selected = true;
        select.appendChild(option);
    });
}

const sediAziendali = <?= $sediFormJson ?: '[]' ?>;
const referentiAziendali = <?= $referentiFormJson ?: '[]' ?>;
const sediHiddenFields = document.getElementById('sedi-hidden-fields');
const sediTableBody = document.getElementById('sedi-table-body');
const sedeModalElement = document.getElementById('modalSede');
const sedeModalError = document.getElementById('sede-modal-error');
const referentiHiddenFields = document.getElementById('referenti-hidden-fields');
const referentiTableBody = document.getElementById('referenti-table-body');
const referenteModalForm = document.getElementById('referente-modal-form');
const referenteModalElement = document.getElementById('modalReferente');
const referenteModalError = document.getElementById('referente-modal-error');

function addHiddenInput(container, name, value) {
    const input = document.createElement('input');
    input.type = 'hidden';
    input.name = name;
    input.value = value || '';
    container.appendChild(input);
}

function renderSedi() {
    if (!sediHiddenFields || !sediTableBody) return;
    sediHiddenFields.innerHTML = '';
    sediTableBody.innerHTML = '';

    if (sediAziendali.length === 0) {
        const row = document.createElement('tr');
        const cell = document.createElement('td');
        cell.colSpan = 7;
        cell.className = 'text-center text-muted py-3';
        cell.textContent = 'Nessuna sede inserita.';
        row.appendChild(cell);
        sediTableBody.appendChild(row);
        return;
    }

    sediAziendali.forEach((sede, index) => {
        addHiddenInput(sediHiddenFields, 'sede_tipo[]', sede.tipo_sede);
        addHiddenInput(sediHiddenFields, 'sede_via[]', sede.via);
        addHiddenInput(sediHiddenFields, 'sede_numero_civico[]', sede.numero_civico);
        addHiddenInput(sediHiddenFields, 'sede_cap[]', sede.cap);
        addHiddenInput(sediHiddenFields, 'sede_regione[]', sede.regione);
        addHiddenInput(sediHiddenFields, 'sede_provincia[]', sede.provincia);
        addHiddenInput(sediHiddenFields, 'sede_comune[]', sede.comune);

        const row = document.createElement('tr');
        [
            sede.tipo_sede,
            `${sede.via || ''} ${sede.numero_civico || ''}`.trim(),
            sede.cap,
            sede.comune,
            sede.provincia,
            sede.regione,
        ].forEach((value) => {
            const cell = document.createElement('td');
            cell.textContent = value || '-';
            row.appendChild(cell);
        });

        const actionsCell = document.createElement('td');
        actionsCell.className = 'text-nowrap';
        const editButton = document.createElement('button');
        editButton.type = 'button';
        editButton.className = 'btn btn-sm btn-outline-primary me-2';
        editButton.textContent = 'Modifica';
        editButton.dataset.bsToggle = 'modal';
        editButton.dataset.bsTarget = '#modalSede';
        editButton.dataset.index = index;
        actionsCell.appendChild(editButton);
        const removeButton = document.createElement('button');
        removeButton.type = 'button';
        removeButton.className = 'btn btn-sm btn-outline-danger';
        removeButton.textContent = 'Elimina';
        removeButton.addEventListener('click', () => {
            sediAziendali.splice(index, 1);
            renderSedi();
        });
        actionsCell.appendChild(removeButton);
        row.appendChild(actionsCell);
        sediTableBody.appendChild(row);
    });
}

function readSedeModal() {
    return {
        tipo_sede: document.getElementById('sede_tipo')?.value.trim() || '',
        via: document.getElementById('sede_via')?.value.trim() || '',
        numero_civico: document.getElementById('sede_numero_civico')?.value.trim() || '',
        cap: document.getElementById('sede_cap')?.value.trim() || '',
        regione: document.getElementById('sede_regione')?.value.trim() || '',
        provincia: document.getElementById('sede_provincia')?.value.trim().toUpperCase() || '',
        comune: document.getElementById('sede_comune')?.value.trim() || '',
    };
}

function validateSede(sede) {
    if (!sede.tipo_sede || !sede.via || !sede.numero_civico || !sede.cap || !sede.regione || !sede.provincia || !sede.comune) {
        return 'Compila tutti i campi della sede.';
    }
    if (!/^\d{5}$/.test(sede.cap)) {
        return 'Il CAP deve contenere 5 numeri.';
    }
    if (!/^[A-Z]{2}$/.test(sede.provincia)) {
        return 'La provincia deve essere una sigla di 2 lettere.';
    }
    return '';
}

if (sedeModalElement) {
    const regione = document.getElementById('sede_regione');
    const provincia = document.getElementById('sede_provincia');
    const comune = document.getElementById('sede_comune');
    const titolo = document.getElementById('modalSedeLabel');
    const salva = document.getElementById('salva-sede');
    let indiceModifica = null;
    let apertura = 0;
    let dataset = [];

    function refreshComuni(selezionato = '') {
        const comuni = [...new Set(dataset
            .filter(item => normalizeRegione(item) === regione.value && normalizeProvincia(item) === provincia.value)
            .map(normalizeComune).filter(Boolean))]
            .sort((a, b) => a.localeCompare(b, 'it'));
        fillSelectOptions(comune, comuni, provincia.value ? '-- Seleziona --' : '-- Seleziona prima la provincia --', selezionato);
    }

    function refreshProvince(sede = {}) {
        const province = [...new Set(dataset
            .filter(item => normalizeRegione(item) === regione.value)
            .map(normalizeProvincia).filter(Boolean))].sort();
        fillSelectOptions(provincia, province, regione.value ? '-- Seleziona --' : '-- Seleziona prima la regione --', sede.provincia);
        refreshComuni(sede.comune);
    }

    regione.addEventListener('change', () => refreshProvince());
    provincia.addEventListener('change', () => refreshComuni());

    sedeModalElement.addEventListener('show.bs.modal', async event => {
        const corrente = ++apertura;
        const index = event.relatedTarget?.dataset.index;
        indiceModifica = index === undefined ? null : Number(index);
        const sede = sediAziendali[indiceModifica];
        if (sede) {
            titolo.textContent = 'Modifica sede';
            salva.textContent = 'Salva modifiche';
            document.getElementById('sede_tipo').value = sede.tipo_sede;
            document.getElementById('sede_via').value = sede.via;
            document.getElementById('sede_numero_civico').value = sede.numero_civico;
            document.getElementById('sede_cap').value = sede.cap;
        }
        regione.disabled = salva.disabled = true;
        try {
            dataset = await loadComuniDataset();
        } catch {
            if (corrente !== apertura) return;
            sedeModalError.textContent = 'Impossibile caricare province e comuni. Chiudi e riapri la finestra per riprovare.';
            sedeModalError.classList.remove('d-none');
        }
        // Una richiesta lenta può terminare dopo la chiusura o la riapertura del popup.
        if (corrente !== apertura) return;
        regione.value = sede?.regione || '';
        if (sede?.regione && !regione.value) {
            const storica = new Option(sede.regione, sede.regione, false, true);
            storica.dataset.storica = '1';
            regione.add(storica);
        }
        refreshProvince(sede);
        regione.disabled = !dataset.length;
        salva.disabled = !dataset.length && !sede;
    });

    sedeModalElement.addEventListener('hidden.bs.modal', () => {
        apertura++;
        indiceModifica = null;
        if (regione.lastElementChild?.dataset.storica) regione.lastElementChild.remove();
        titolo.textContent = 'Aggiungi Sede';
        salva.textContent = 'Salva Sede';
        sedeModalElement.querySelectorAll('input, select').forEach(field => { field.value = ''; });
        refreshProvince();
        sedeModalError.classList.add('d-none');
        sedeModalError.textContent = '';
    });

    salva.addEventListener('click', () => {
        const sede = readSedeModal();
        const error = validateSede(sede);
        if (error) {
            sedeModalError.textContent = error;
            sedeModalError.classList.remove('d-none');
            return;
        }
        salva.disabled = true;
        if (indiceModifica === null) {
            sediAziendali.push(sede);
        } else {
            sediAziendali[indiceModifica] = sede;
        }
        renderSedi();
        bootstrap.Modal.getInstance(sedeModalElement).hide();
    });
}

function resetReferenteModal() {
    if (!referenteModalForm) return;
    ['referente_nome_cognome', 'referente_telefono', 'referente_email', 'referente_ruolo'].forEach((id) => {
        const field = document.getElementById(id);
        if (field) field.value = '';
    });
    if (referenteModalError) {
        referenteModalError.classList.add('d-none');
        referenteModalError.textContent = '';
    }
}

function renderReferenti() {
    if (!referentiHiddenFields || !referentiTableBody) return;
    referentiHiddenFields.innerHTML = '';
    referentiTableBody.innerHTML = '';

    if (referentiAziendali.length === 0) {
        const row = document.createElement('tr');
        const cell = document.createElement('td');
        cell.colSpan = 5;
        cell.className = 'text-center text-muted py-3';
        cell.textContent = 'Nessun referente inserito.';
        row.appendChild(cell);
        referentiTableBody.appendChild(row);
        return;
    }

    referentiAziendali.forEach((referente, index) => {
        addHiddenInput(referentiHiddenFields, 'referente_nome_cognome[]', referente.nome_cognome);
        addHiddenInput(referentiHiddenFields, 'referente_telefono[]', referente.telefono);
        addHiddenInput(referentiHiddenFields, 'referente_email[]', referente.email);
        addHiddenInput(referentiHiddenFields, 'referente_ruolo[]', referente.ruolo);

        const row = document.createElement('tr');
        [referente.nome_cognome, referente.telefono, referente.email, referente.ruolo].forEach((value) => {
            const cell = document.createElement('td');
            cell.textContent = value || '-';
            row.appendChild(cell);
        });

        const actionsCell = document.createElement('td');
        const removeButton = document.createElement('button');
        removeButton.type = 'button';
        removeButton.className = 'btn btn-sm btn-outline-danger';
        removeButton.textContent = 'Rimuovi';
        removeButton.addEventListener('click', () => {
            referentiAziendali.splice(index, 1);
            renderReferenti();
        });
        actionsCell.appendChild(removeButton);
        row.appendChild(actionsCell);
        referentiTableBody.appendChild(row);
    });
}

function readReferenteModal() {
    return {
        nome_cognome: document.getElementById('referente_nome_cognome')?.value.trim() || '',
        telefono: document.getElementById('referente_telefono')?.value.trim() || '',
        email: document.getElementById('referente_email')?.value.trim() || '',
        ruolo: document.getElementById('referente_ruolo')?.value.trim() || '',
    };
}

function validateReferente(referente) {
    if (!referente.nome_cognome) {
        return 'Inserisci nome e cognome del referente.';
    }
    if (referente.email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(referente.email)) {
        return 'Email referente non valida.';
    }
    return '';
}

if (referenteModalElement) {
    referenteModalElement.addEventListener('hidden.bs.modal', resetReferenteModal);
}

const salvaReferenteButton = document.getElementById('salva-referente');
if (salvaReferenteButton) {
    salvaReferenteButton.addEventListener('click', () => {
        const referente = readReferenteModal();
        const error = validateReferente(referente);
        if (error) {
            if (referenteModalError) {
                referenteModalError.textContent = error;
                referenteModalError.classList.remove('d-none');
            }
            return;
        }
        referentiAziendali.push(referente);
        renderReferenti();
        const modal = bootstrap.Modal.getInstance(referenteModalElement) || new bootstrap.Modal(referenteModalElement);
        modal.hide();
    });
}

renderSedi();
renderReferenti();
</script>
<script src="assets/js/company-autocomplete.js"></script>
<?php renderFooter(); ?>
