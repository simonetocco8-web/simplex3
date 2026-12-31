<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/offerte_schema.php';
require_once __DIR__ . '/includes/proforma.php';

if (!isLoggedIn()) {
    header('Location: login.php');
    exit;
}

ensureOfferJobSchema($pdo);
require_once __DIR__ . '/includes/economia.php';

$pdo->exec("CREATE TABLE IF NOT EXISTS commesse_file (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    commessa_id INT UNSIGNED NOT NULL,
    nome_originale VARCHAR(255) NOT NULL,
    nome_salvato VARCHAR(255) NOT NULL,
    mime_type VARCHAR(100) NULL,
    dimensione_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    caricato_il TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_commessa_file_commessa FOREIGN KEY (commessa_id) REFERENCES commesse(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$pdo->exec("CREATE TABLE IF NOT EXISTS fatture (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    commessa_id INT UNSIGNED NOT NULL,
    momento_id INT UNSIGNED NOT NULL UNIQUE,
    numero VARCHAR(30) NOT NULL UNIQUE,
    anno_riferimento YEAR NOT NULL,
    importo DECIMAL(12,2) NOT NULL,
    pagata TINYINT(1) NOT NULL DEFAULT 0,
    creata_il TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_fattura_commessa FOREIGN KEY (commessa_id) REFERENCES commesse(id) ON DELETE CASCADE,
    CONSTRAINT fk_fattura_momento FOREIGN KEY (momento_id) REFERENCES commessa_momenti_lavorazione(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$pdo->exec("CREATE TABLE IF NOT EXISTS pagamenti (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    fattura_id INT UNSIGNED NOT NULL UNIQUE,
    data_pagamento DATE NOT NULL,
    modalita_pagamento ENUM('Contanti', 'Bonifico', 'Carta di Credito') NOT NULL,
    creato_il TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_pagamento_fattura FOREIGN KEY (fattura_id) REFERENCES fatture(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$migrations = [
    'data_rali' => 'ALTER TABLE commesse ADD COLUMN data_rali DATE NULL AFTER consulente_nome',
    'dtg_utente_id' => 'ALTER TABLE commesse ADD COLUMN dtg_utente_id INT UNSIGNED NULL AFTER data_rali',
    'budget' => 'ALTER TABLE commesse ADD COLUMN budget DECIMAL(12,2) NULL AFTER dtg_utente_id',
    'ente_certificazione_id' => 'ALTER TABLE commesse ADD COLUMN ente_certificazione_id INT UNSIGNED NULL AFTER budget',
    'importo_ente_certificazione' => 'ALTER TABLE commesse ADD COLUMN importo_ente_certificazione DECIMAL(12,2) NULL AFTER ente_certificazione_id',
    'azienda_cliente_id' => 'ALTER TABLE commesse ADD COLUMN azienda_cliente_id INT UNSIGNED NULL AFTER importo_ente_certificazione',
    'completato' => 'ALTER TABLE commessa_momenti_lavorazione ADD COLUMN completato TINYINT(1) NOT NULL DEFAULT 0 AFTER data_prevista',
    'completato_il' => 'ALTER TABLE commessa_momenti_lavorazione ADD COLUMN completato_il DATETIME NULL AFTER completato',
];
foreach ($migrations as $column => $sqlAlter) {
    $table = in_array($column, ['completato', 'completato_il'], true) ? 'commessa_momenti_lavorazione' : 'commesse';
    $exists = (bool) $pdo->query("SHOW COLUMNS FROM {$table} LIKE '{$column}'")->fetch();
    if (!$exists) {
        $pdo->exec($sqlAlter);
    }
}
ensureProformaSchema($pdo);
if (empty($_SESSION['csrf_consuntivo'])) {
    $_SESSION['csrf_consuntivo'] = bin2hex(random_bytes(32));
}
$consuntivi = [];
$consuntiviInput = [];

$utenteLoggato = currentUser();
$ruoli = assignmentRoles($pdo, (int)$utenteLoggato['id']);
$isAdminOrArea = canAssignConsultant($ruoli);
$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
[$success, $assignmentError] = handleAssignment($pdo, $isAdminOrArea, $editId);
$errors = $assignmentError ? [$assignmentError] : [];
$commessaInModifica = null;
$filesCommessa = [];
$momentiCommessa = [];
$momentiStorici = [];
$totaleMomentiEuro = 0.0;
$fatturePerMomento = [];

if ($editId > 0) {
    $stmtEdit = $pdo->prepare('SELECT id FROM commesse WHERE id = :id');
    $stmtEdit->execute([':id' => $editId]);
    $commessaInModifica = $stmtEdit->fetch();
    if ($commessaInModifica) ensureExpenseSchema($pdo);

    if (!$commessaInModifica) {
        $errors[] = 'Commessa non trovata.';
        $editId = 0;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $azione = $_POST['azione'] ?? '';

    if (in_array($azione, ['spesa', 'upload_file'], true)
        && (!is_string($_POST['csrf_token'] ?? null) || !hash_equals($_SESSION['csrf_consuntivo'], $_POST['csrf_token']))) {
        http_response_code(403);
        exit('Richiesta non valida.');
    }
    if ($azione === 'spesa') {
        if (!$commessaInModifica || (string)$editId !== ($_POST['id'] ?? '')) {
            http_response_code(404);
            exit('Commessa non trovata.');
        }
        try {
            saveExpense($pdo, $editId, $_POST);
        } catch (InvalidArgumentException $e) {
            http_response_code(422);
            exit($e->getMessage());
        }
        require __DIR__ . '/includes/spese.php';
        exit;
    }

    if ($azione === 'save_consuntivi') {
        if (!hash_equals($_SESSION['csrf_consuntivo'], (string)($_POST['csrf_token'] ?? ''))) {
            http_response_code(403);
            exit('Richiesta non valida.');
        }
        $id = (int)($_POST['id'] ?? 0);
        $consuntiviInput = $_POST['consuntivi'] ?? [];
        if (!$commessaInModifica || $id !== $editId || !is_array($consuntiviInput) || !$consuntiviInput) {
            $errors[] = 'Commessa o momenti a consuntivo non validi.';
            $consuntiviInput = [];
        } else {
            $validated = [];
            foreach ($consuntiviInput as $momentoId => $input) {
                if (!ctype_digit((string)$momentoId) || !is_array($input)) {
                    $errors[] = 'Il momento a consuntivo non appartiene a questa commessa.';
                    continue;
                }
                [$values, $rowErrors] = validateConsuntivo($input);
                foreach ($rowErrors as $error) $errors[] = 'Momento #' . (int)$momentoId . ': ' . $error;
                $validated[(int)$momentoId] = $values;
            }
            if (!$errors) {
                $fields = consuntivoFields();
                $columns = implode(', ', $fields);
                $placeholders = ':' . implode(', :', $fields);
                $updates = implode(', ', array_map(fn($field) =>
                    in_array($field, ['ore_studio', 'data_prevista'], true)
                        ? "$field = COALESCE(VALUES($field), $field)"
                        : "$field = VALUES($field)", $fields));
                $pdo->beginTransaction();
                try {
                    // Un salvataggio concorrente dell'offerta potrebbe aver archiviato la riga.
                    $stmtOwned = $pdo->prepare('SELECT id FROM commessa_momenti_lavorazione
                        WHERE commessa_id = :id AND attivo = 1 FOR UPDATE');
                    $stmtOwned->execute(['id' => $id]);
                    if (array_diff(array_keys($validated), $stmtOwned->fetchAll(PDO::FETCH_COLUMN))) {
                        throw new RuntimeException('Il momento a consuntivo non appartiene a questa commessa o non è più attivo.');
                    }
                    $stmtSave = $pdo->prepare("INSERT INTO commessa_momenti_consuntivo (momento_id, $columns)
                        VALUES (:momento_id, $placeholders) ON DUPLICATE KEY UPDATE $updates");
                    foreach ($validated as $momentoId => $values) {
                        $stmtSave->execute(['momento_id' => $momentoId] + $values);
                    }
                    $pdo->commit();
                    $success = 'Momenti a consuntivo salvati correttamente.';
                    $consuntiviInput = [];
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $errors[] = 'Impossibile salvare i momenti a consuntivo.';
                } catch (RuntimeException $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $errors[] = $e->getMessage();
                }
            }
        }
    }

    if ($azione === 'upload_file') {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id <= 0) {
            $errors[] = 'Commessa non valida per upload file.';
        } elseif (!isset($_FILES['allegato']) || !is_array($_FILES['allegato'])) {
            $errors[] = 'Nessun file ricevuto.';
        } else {
            $file = $_FILES['allegato'];
            if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $errors[] = 'Errore durante il caricamento del file.';
            } else {
                $uploadBase = __DIR__ . '/uploads/commesse/' . $id;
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
                            'INSERT INTO commesse_file (commessa_id, nome_originale, nome_salvato, mime_type, dimensione_bytes)
                             VALUES (:commessa_id, :nome_originale, :nome_salvato, :mime_type, :dimensione_bytes)'
                        );
                        $stmtIns->execute([
                            ':commessa_id' => $id,
                            ':nome_originale' => $originalName,
                            ':nome_salvato' => $storedName,
                            ':mime_type' => $mime,
                            ':dimensione_bytes' => (int) $size,
                        ]);
                        $success = 'File caricato correttamente.';
                        $editId = $id;
                    }
                }
            }
        }
    }

    if (in_array($azione, ['complete_momento', 'complete_commessa'], true)) {
        if (!hash_equals($_SESSION['csrf_consuntivo'], (string)($_POST['csrf_token'] ?? ''))) {
            http_response_code(403); exit('Richiesta non valida.');
        }
        $id = (int)($_POST['id'] ?? 0);
        if (!$commessaInModifica || $id !== $editId) {
            $errors[] = 'Commessa non valida.';
        } else {
            try {
                $proformaId = completeJobProforma($pdo, $id, $azione === 'complete_momento' ? (int)($_POST['momento_id'] ?? 0) : null);
                $success = $proformaId ? 'Commessa completata. Pro-Forma disponibile.' : 'Momento completato. La Pro-Forma sarà emessa al completamento della commessa.';
            } catch (PDOException $e) { $errors[] = 'Impossibile generare la Pro-Forma.'; }
            catch (RuntimeException $e) { $errors[] = $e->getMessage(); }
            catch (Throwable $e) { $errors[] = 'Impossibile completare la commessa e generare la Pro-Forma.'; }
        }
    }
}

if ($editId > 0) {
    $stmtEdit = $pdo->prepare(
        "SELECT c.*, o.servizio AS offerta_servizio, o.stato AS offerta_stato,
                o.protocollo AS offerta_protocollo, COALESCE(ac.id, ao.id) AS cliente_id,
                COALESCE(ac.ragione_sociale, ao.ragione_sociale) AS cliente_nome,
                COALESCE(NULLIF(TRIM(CONCAT(u.nome, ' ', u.cognome)), ''), " . ASSIGNMENT_NAME_SQL . ") AS incaricato,
                " . ASSIGNED_USER_SQL . " AS assegnato_a, " . ASSIGNABLE_SQL . " AS assegnabile
         FROM commesse c
         LEFT JOIN offerte o ON o.id = c.offerta_id
         LEFT JOIN aziende ac ON ac.id = c.azienda_cliente_id
         LEFT JOIN aziende ao ON ao.id = o.azienda_id
         LEFT JOIN utenti u ON u.id = c.consulente_utente_id
         WHERE c.id = :id"
    );
    $stmtEdit->execute([':id' => $editId]);
    $commessaInModifica = $stmtEdit->fetch();

    if ($commessaInModifica) {
        $stmtFiles = $pdo->prepare('SELECT * FROM commesse_file WHERE commessa_id = :commessa_id ORDER BY caricato_il DESC');
        $stmtFiles->execute([':commessa_id' => $editId]);
        $filesCommessa = $stmtFiles->fetchAll();

        $stmtMomenti = $pdo->prepare('SELECT * FROM commessa_momenti_lavorazione WHERE commessa_id = :commessa_id ORDER BY data_momento DESC, id DESC');
        $stmtMomenti->execute([':commessa_id' => $editId]);
        foreach ($stmtMomenti as $momento) {
            if ($momento['attivo']) {
                $momentiCommessa[] = $momento;
            } else {
                $momentiStorici[] = $momento;
            }
        }

        $stmtConsuntivi = $pdo->prepare('SELECT a.* FROM commessa_momenti_consuntivo a
            JOIN commessa_momenti_lavorazione m ON m.id = a.momento_id WHERE m.commessa_id = :id');
        $stmtConsuntivi->execute([':id' => $editId]);
        foreach ($stmtConsuntivi->fetchAll() as $consuntivo) {
            $consuntivi[(int)$consuntivo['momento_id']] = $consuntivo;
        }

        foreach ($momentiCommessa as $momento) {
            $valoreG = (float) $momento['valore_giornaliero_uomo'];
            $costoTotale = (float) ($momento['costo_totale'] ?? 0);
            $oreM = (float) $momento['ore'];
            $giorniM = (float) $momento['giorni'];
            $giornateCalcolate = $giorniM > 0 ? $giorniM : ($oreM / 8);
            $totaleMomentiEuro += $costoTotale > 0 ? $costoTotale : ($valoreG * $giornateCalcolate);
        }

        $stmtFatture = $pdo->prepare('SELECT id, momento_id, numero FROM fatture WHERE commessa_id = :commessa_id');
        $stmtFatture->execute([':commessa_id' => $editId]);
        foreach ($stmtFatture->fetchAll() as $fattura) {
            $fatturePerMomento[(int) $fattura['momento_id']] = $fattura;
        }
    }
}

$proformaCommessa = null;
$momentiInProforma = [];
if ($commessaInModifica) {
    $stmtProforma = $pdo->prepare('SELECT id,numero,righe_json FROM proforme WHERE commessa_id=:id');
    $stmtProforma->execute(['id' => $editId]);
    $proformaCommessa = $stmtProforma->fetch();
    if ($proformaCommessa) {
        $righeEmesse = json_decode($proformaCommessa['righe_json'], true);
        if (is_array($righeEmesse)) $momentiInProforma = array_column($righeEmesse, null, 'id');
    }
}

$puoAssegnare = $isAdminOrArea && !empty($commessaInModifica['assegnabile']);
$mostraNoteAssegnazione = $isAdminOrArea || (
    in_array('Consulente', $ruoli, true)
    && (int)($commessaInModifica['assegnato_a'] ?? 0) === (int)$utenteLoggato['id']
);

$stmtAnni = $pdo->query('SELECT DISTINCT anno_riferimento FROM commesse ORDER BY anno_riferimento DESC');
$anniCommesse = $stmtAnni->fetchAll(PDO::FETCH_COLUMN);

// Al primo accesso, le tabelle offerte e aziende potrebbero non esistere ancora.
$serviziOfferta = [];
$aziendeFiltro = [];
$commesse = [];
if (!$commessaInModifica && $anniCommesse) {
    $stmtServizi = $pdo->query(
        'SELECT DISTINCT o.servizio
         FROM commesse c
         LEFT JOIN offerte o ON o.id = c.offerta_id
         WHERE o.servizio IS NOT NULL AND o.servizio <> ""
         ORDER BY o.servizio'
    );
    $serviziOfferta = $stmtServizi->fetchAll(PDO::FETCH_COLUMN);

    $stmtAziende = $pdo->query(
        'SELECT DISTINCT COALESCE(a_commessa.id, a_offerta.id) AS azienda_id,
                COALESCE(a_commessa.ragione_sociale, a_offerta.ragione_sociale) AS ragione_sociale
         FROM commesse c
         LEFT JOIN offerte o ON o.id = c.offerta_id
         LEFT JOIN aziende a_commessa ON a_commessa.id = c.azienda_cliente_id
         LEFT JOIN aziende a_offerta ON a_offerta.id = o.azienda_id
         HAVING azienda_id IS NOT NULL
         ORDER BY ragione_sociale'
    );
    $aziendeFiltro = $stmtAziende->fetchAll();

    $filters = ['anno_riferimento', 'offerta_servizio', 'azienda_id', 'stato'];
    $where = [];
    $params = [];
    foreach ($filters as $field) {
        $key = 'f_' . $field;
        $value = trim((string) ($_GET[$key] ?? ''));
        if ($value === '') {
            continue;
        }

        if ($field === 'stato') {
            if ($value === 'Aperta') $where[] = "c.stato <> 'Completato'";
            elseif ($value === 'Chiusa') $where[] = "c.stato = 'Completato'";
        } elseif ($field === 'anno_riferimento') {
            $where[] = "c.anno_riferimento = :$key";
            $params[":$key"] = (int) $value;
        } elseif ($field === 'offerta_servizio') {
            $where[] = "o.servizio = :$key";
            $params[":$key"] = $value;
        } elseif ($field === 'azienda_id') {
            $where[] = "COALESCE(a.id, a_offerta.id) = :$key";
            $params[":$key"] = (int) $value;
        } else {
            $where[] = "c.$field LIKE :$key";
            $params[":$key"] = '%' . $value . '%';
        }
    }

    $sql = 'SELECT c.*, o.protocollo AS offerta_protocollo, o.servizio AS offerta_servizio, o.dettaglio_servizio AS offerta_dettaglio_servizio, o.stato AS offerta_stato,
                   CONCAT(u.nome, " ", u.cognome) AS dtg_nome,
                   COALESCE(a.ragione_sociale, a_offerta.ragione_sociale) AS azienda_cliente_nome
            FROM commesse c
            LEFT JOIN offerte o ON o.id = c.offerta_id
            LEFT JOIN utenti u ON u.id = c.dtg_utente_id
            LEFT JOIN aziende a ON a.id = c.azienda_cliente_id
            LEFT JOIN aziende a_offerta ON a_offerta.id = o.azienda_id';
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY c.id DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $commesse = $stmt->fetchAll();
}

$titoloCommessa = $commessaInModifica ? 'Commessa n° prot ' . $commessaInModifica['protocollo'] : 'Commesse';
renderHeader('Simplex - ' . $titoloCommessa);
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
                    <div class="mt-2"><a class="btn btn-outline-light btn-sm" href="logout.php"><?= menuIcon('Logout') ?> Logout</a></div>
                </div>
            <?php endif; ?>
        </nav>

        <main class="col-12 col-md-9 col-lg-10 p-4">
            <div class="d-flex justify-content-between align-items-center mb-4">
                <h2 class="mb-0"><?= htmlspecialchars($titoloCommessa) ?></h2>
            </div>

            <?php if ($success): ?><div class="alert alert-success"><?= htmlspecialchars($success) ?></div><?php endif; ?>
            <?php foreach ($errors as $error): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endforeach; ?>

            <?php if ($commessaInModifica): ?>
                <div class="card mb-4"><div class="card-body d-flex flex-wrap gap-3 align-items-center">
                    <div><strong>Azienda destinataria:</strong>
                        <?php if ($commessaInModifica['cliente_id']): ?>
                            <a href="aziende.php?view=<?= (int)$commessaInModifica['cliente_id'] ?>"><?= htmlspecialchars($commessaInModifica['cliente_nome']) ?></a>
                        <?php else: ?>–<?php endif; ?>
                    </div>
                    <div><strong>Offerta di riferimento:</strong>
                        <?php if ($commessaInModifica['offerta_protocollo']): ?>
                            <a href="offerte.php?view=<?= (int)$commessaInModifica['offerta_id'] ?>"><?= htmlspecialchars($commessaInModifica['offerta_protocollo']) ?></a>
                        <?php else: ?>–<?php endif; ?>
                    </div>
                    <strong>Stato commessa: <?= htmlspecialchars($commessaInModifica['stato']) ?></strong>
                    <div class="flex-grow-1 text-break">
                        <strong>Consulente incaricato:</strong>
                        <?php if ($commessaInModifica['incaricato'] !== null || $commessaInModifica['consulente_utente_id'] !== null): ?>
                            <?= htmlspecialchars($commessaInModifica['incaricato'] ?? ('Utente #' . $commessaInModifica['consulente_utente_id'])) ?>
                            <?php if ($mostraNoteAssegnazione && trim((string)$commessaInModifica['note_assegnazione']) !== ''): ?>
                                <div class="small text-muted mt-2">Note di assegnazione</div>
                                <div style="white-space: pre-wrap"><?= htmlspecialchars($commessaInModifica['note_assegnazione']) ?></div>
                            <?php endif; ?>
                        <?php else: ?>
                            Non assegnato
                            <?php if ($puoAssegnare): ?>
                                <button type="button" class="btn btn-sm btn-outline-primary ms-2"
                                        data-bs-toggle="modal" data-bs-target="#modalAssegnaConsulente"
                                        data-commessa-id="<?= $editId ?>"
                                        data-commessa-protocollo="<?= htmlspecialchars($commessaInModifica['protocollo'], ENT_QUOTES) ?>">Assegna consulente</button>
                            <?php elseif ($commessaInModifica['offerta_stato'] !== 'Aggiudicata'): ?>
                                <div class="small text-muted">Assegnazione disponibile solo per offerte aggiudicate.</div>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                    <?php if ($proformaCommessa): ?>
                        <a class="btn btn-outline-primary" href="proforme.php?view=<?= (int)$proformaCommessa['id'] ?>">Pro-Forma <?= htmlspecialchars($proformaCommessa['numero']) ?></a>
                    <?php else: ?>
                        <form method="post">
                            <input type="hidden" name="azione" value="complete_commessa">
                            <input type="hidden" name="id" value="<?= $editId ?>">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_consuntivo']) ?>">
                            <button class="btn btn-success" type="submit">Imposta Completato e genera Pro-Forma</button>
                        </form>
                    <?php endif; ?>
                </div></div>


                <div class="card mb-4">
                    <div class="card-header">Momenti di Lavorazione</div>
                    <div class="table-responsive">
                        <table class="table table-sm table-striped mb-0 align-middle">
                            <thead>
                                <tr>
                                    <th>Data</th><th>Tipologia</th><th>Valore Giornaliero Uomo (€)</th><th>Costo Totale (€)</th><th>Ore</th><th>Giorni</th><th># Incontri</th><th># ore di studio</th><th>Data Prevista</th><th>Completato</th><th>Documento</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!$momentiCommessa): ?>
                                    <tr><td colspan="11" class="text-center text-muted py-3">Nessun momento inserito.</td></tr>
                                <?php endif; ?>
                                <?php foreach ($momentiCommessa as $momento): ?>
                                    <tr>
                                        <td><?= htmlspecialchars(formatDateIt($momento['data_momento'] ?? null)) ?></td>
                                        <td><?= htmlspecialchars($momento['tipologia']) ?></td>
                                        <td><?= htmlspecialchars((string)$momento['valore_giornaliero_uomo']) ?></td>
                                        <td><?= htmlspecialchars((string)($momento['costo_totale'] ?? '0.00')) ?></td>
                                        <td><?= htmlspecialchars((string)$momento['ore']) ?></td>
                                        <td><?= htmlspecialchars((string)$momento['giorni']) ?></td>
                                        <td><?= htmlspecialchars((string)$momento['numero_incontri']) ?></td>
                                        <td><?= htmlspecialchars($momento['ore_studio'] ?? '-') ?></td>
                                        <td><?= htmlspecialchars(formatDateIt($momento['data_prevista'] ?? null)) ?></td>
                                        <td>
                                            <?php if ((int)($momento['completato'] ?? 0) === 1): ?>
                                                <span class="badge text-bg-success">Sì</span>
                                            <?php elseif ($proformaCommessa): ?>
                                                <span class="text-muted">Commessa completata</span>
                                            <?php else: ?>
                                                <form method="post" class="d-inline">
                                                    <input type="hidden" name="azione" value="complete_momento">
                                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_consuntivo']) ?>">
                                                    <input type="hidden" name="id" value="<?= (int)$commessaInModifica['id'] ?>">
                                                    <input type="hidden" name="momento_id" value="<?= (int)$momento['id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-primary">✔</button>
                                                </form>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php $fatturaMomento = $fatturePerMomento[(int) $momento['id']] ?? null; ?>
                                            <?php if ($fatturaMomento): ?>
                                                <a class="btn btn-sm btn-outline-success" title="Visualizza fattura" href="fatture.php?view=<?= (int) $fatturaMomento['id'] ?>">📄</a>
                                            <?php elseif (isset($momentiInProforma[$momento['id']])): ?>
                                                <a href="proforme.php?view=<?= (int)$proformaCommessa['id'] ?>">Pro-Forma</a>
                                            <?php elseif ($proformaCommessa): ?>
                                                Non incluso nella Pro-Forma emessa
                                            <?php else: ?>- commessa da completare<?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="card-footer">
                        <strong>Somma totale (€/uomo) su base ore/giorni (8h = 1 giorno):</strong>
                        € <?= number_format($totaleMomentiEuro, 2, ',', '.') ?>
                    </div>
                </div>

                <?php require __DIR__ . '/includes/consuntivo_form.php'; ?>
                <?php require __DIR__ . '/includes/economia_form.php'; ?>

                <div class="card mb-4">
                    <div class="card-header">File della commessa</div>
                    <div class="card-body">
                        <form method="post" enctype="multipart/form-data" class="row g-2 mb-3">
                            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_consuntivo'] ?>">
                            <input type="hidden" name="azione" value="upload_file"><input type="hidden" name="id" value="<?= (int)$commessaInModifica['id'] ?>">
                            <div class="col-md-9"><input type="file" class="form-control" name="allegato" required></div>
                            <div class="col-md-3 d-grid"><button class="btn btn-outline-primary" type="submit">Carica file</button></div>
                        </form>
                        <div class="table-responsive">
                            <table class="table table-sm table-striped align-middle mb-0">
                                <thead><tr><th>Nome file</th><th>Tipo</th><th>Dimensione</th><th>Caricato il</th><th>Azioni</th></tr></thead>
                                <tbody>
                                <?php if (!$filesCommessa): ?><tr><td colspan="5" class="text-center text-muted py-3">Nessun file caricato.</td></tr><?php endif; ?>
                                <?php foreach ($filesCommessa as $file): ?>
                                    <tr>
                                        <td><?= htmlspecialchars($file['nome_originale']) ?></td><td><?= htmlspecialchars($file['mime_type'] ?? '-') ?></td><td><?= htmlspecialchars((string)$file['dimensione_bytes']) ?> bytes</td><td><?= htmlspecialchars(formatDateIt($file['caricato_il'] ?? null)) ?></td>
                                        <td><a class="btn btn-sm btn-outline-secondary" href="download_commessa_file.php?id=<?= (int)$file['id'] ?>&mode=view" target="_blank">Visualizza</a> <a class="btn btn-sm btn-outline-primary" href="download_commessa_file.php?id=<?= (int)$file['id'] ?>&mode=download">Scarica</a></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <?php if (!$commessaInModifica): ?>
            <div class="card mb-4">
                <div class="card-header">Filtro ricerca commesse</div>
                <div class="card-body">
                    <form method="get" class="row g-2">
                        <div class="col-md-3">
                            <select class="form-select" name="f_anno_riferimento">
                                <option value="">Anno</option>
                                <?php foreach ($anniCommesse as $anno): ?>
                                    <option value="<?= htmlspecialchars((string)$anno) ?>" <?= ((string)($_GET['f_anno_riferimento'] ?? '') === (string)$anno) ? 'selected' : '' ?>><?= htmlspecialchars((string)$anno) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <select class="form-select" name="f_offerta_servizio">
                                <option value="">Servizio Offerta</option>
                                <?php foreach ($serviziOfferta as $servizio): ?>
                                    <option value="<?= htmlspecialchars((string)$servizio) ?>" <?= ((string)($_GET['f_offerta_servizio'] ?? '') === (string)$servizio) ? 'selected' : '' ?>><?= htmlspecialchars((string)$servizio) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <select class="form-select" name="f_azienda_id">
                                <option value="">Azienda</option>
                                <?php foreach ($aziendeFiltro as $azienda): ?>
                                    <option value="<?= (int)$azienda['azienda_id'] ?>" <?= ((string)($_GET['f_azienda_id'] ?? '') === (string)$azienda['azienda_id']) ? 'selected' : '' ?>><?= htmlspecialchars($azienda['ragione_sociale']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="visually-hidden" for="f-stato">Stato commessa</label>
                            <select class="form-select" id="f-stato" name="f_stato">
                                <option value="">Aperte e chiuse</option>
                                <?php foreach (['Aperta', 'Chiusa'] as $statoFiltro): ?>
                                    <option value="<?= $statoFiltro ?>" <?= ($_GET['f_stato'] ?? '') === $statoFiltro ? 'selected' : '' ?>><?= $statoFiltro ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2 d-grid"><button class="btn btn-outline-primary" type="submit">Filtra</button></div>
                        <div class="col-12"><a class="btn btn-outline-secondary" href="commesse.php">Reset</a></div>
                    </form>
                </div>
            </div>

            <div class="card">
                <div class="card-header">Elenco commesse generate</div>
                <div class="table-responsive">
                    <table class="table table-striped table-hover mb-0 align-middle">
                        <thead class="table-light">
                        <tr>
                            <th>Prot.</th><th>Azienda</th><th>Consulente</th><th>Protocollo Offerta</th><th>Data R.A.L.I</th><th>DTG</th><th>Budget (€)</th><th>Servizio</th><th>Dettaglio</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php if (!$commesse): ?><tr><td colspan="9" class="text-center text-muted py-4">Nessuna commessa trovata.</td></tr><?php endif; ?>
                        <?php foreach ($commesse as $commessa): ?>
                            <tr>
                                <td><a href="commesse.php?edit=<?= (int)$commessa['id'] ?>"><?= htmlspecialchars($commessa['protocollo']) ?></a></td>
                                <td><?= htmlspecialchars($commessa['azienda_cliente_nome'] ?? '-') ?></td>
                                <td><?= htmlspecialchars($commessa['consulente_nome']) ?></td>
                                <td><?php if (!empty($commessa['offerta_id'])): ?><a href="offerte.php?view=<?= (int)$commessa['offerta_id'] ?>"><?= htmlspecialchars($commessa['offerta_protocollo'] ?? '-') ?></a><?php else: ?>-<?php endif; ?></td>
                                <td><?= htmlspecialchars(formatDateIt($commessa['data_rali'] ?? null)) ?></td>
                                <td><?= htmlspecialchars($commessa['dtg_nome'] ?? '-') ?></td>
                                <td><?= htmlspecialchars((string)($commessa['budget'] ?? '-')) ?></td>
                                <td><?= htmlspecialchars($commessa['offerta_dettaglio_servizio'] ?? '-') ?></td>
                                <td><a class="btn btn-sm btn-outline-primary" href="commesse.php?edit=<?= (int)$commessa['id'] ?>">Dettaglio</a></td>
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

<?php
if ($puoAssegnare) {
    $consulentiDisponibili = availableConsultants($pdo);
    require __DIR__ . '/includes/assegnazione_modal.php';
}
renderFooter();
?>
