<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/assegnazione.php';

if (!isLoggedIn()) {
    header('Location: login.php');
    exit;
}

$current = currentUser();
$utenteId = (int) ($current['id'] ?? 0);
$nomeCompleto = trim((string) ($current['nome_completo'] ?? ''));

ensureAssignmentSchema($pdo);
$ruoli = assignmentRoles($pdo, $utenteId);
$isConsulente = in_array('Consulente', $ruoli, true);
$isAdminOrArea = canAssignConsultant($ruoli);
[$messaggioSuccesso, $messaggioErrore] = handleAssignment($pdo, $isAdminOrArea);
$consulentiDisponibili = $isAdminOrArea ? availableConsultants($pdo) : [];
$hasJobs = $pdo->query("SHOW TABLES LIKE 'commesse'")->fetchColumn()
    && $pdo->query('SELECT 1 FROM commesse LIMIT 1')->fetchColumn();

$commesseVisibili = [];
if ($isConsulente && $hasJobs) {
    $sqlCommesse =
        'SELECT c.id, c.protocollo, c.offerta_id, c.creata_il, o.protocollo AS offerta_protocollo, o.servizio, o.stato,
                COALESCE(a_commessa.ragione_sociale, a_offerta.ragione_sociale) AS azienda_nome
         FROM commesse c
         LEFT JOIN offerte o ON o.id = c.offerta_id
         LEFT JOIN aziende a_offerta ON a_offerta.id = o.azienda_id
         LEFT JOIN aziende a_commessa ON a_commessa.id = c.azienda_cliente_id
         WHERE ' . ASSIGNED_USER_SQL . ' = :utente_id
         ORDER BY c.creata_il DESC';
    $stmtCommesse = $pdo->prepare($sqlCommesse);
    $stmtCommesse->execute([':utente_id' => $utenteId]);
    $commesseVisibili = $stmtCommesse->fetchAll();
}

$commesseDaAssegnare = [];
if ($isAdminOrArea && $hasJobs) {
    $stmtDaAssegnare = $pdo->prepare(
        "SELECT c.id, c.protocollo, o.protocollo AS offerta_protocollo, o.consulente_incaricato,
                o.servizio, o.note,
                COALESCE(importi.subtotale, 0) * (1 - COALESCE(o.sconto_percentuale, 0) / 100) AS importo_totale,
                COALESCE(a_commessa.ragione_sociale, a_offerta.ragione_sociale) AS azienda_nome
         FROM commesse c
         INNER JOIN offerte o ON o.id = c.offerta_id
         LEFT JOIN aziende a_offerta ON a_offerta.id = o.azienda_id
         LEFT JOIN aziende a_commessa ON a_commessa.id = c.azienda_cliente_id
         LEFT JOIN (
             SELECT offerta_id, SUM(costo_totale) AS subtotale
             FROM offerta_momenti_lavorazione GROUP BY offerta_id
         ) importi ON importi.offerta_id = o.id
         WHERE " . ASSIGNABLE_SQL . "
         ORDER BY c.creata_il DESC"
    );
    $stmtDaAssegnare->execute();
    $commesseDaAssegnare = $stmtDaAssegnare->fetchAll();
}

renderHeader('Simplex - Bacheca');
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
            <div class="text-white small border-top pt-3">
                <div>Connesso come:</div>
                <strong><?= htmlspecialchars($nomeCompleto ?: '-') ?></strong><br>
                <span class="text-light-emphasis"><?= htmlspecialchars(implode(', ', $ruoli)) ?></span>
                <div class="mt-2"><a class="btn btn-outline-light btn-sm" href="logout.php"><?= menuIcon('Logout') ?> Logout</a></div>
            </div>
        </nav>

        <main class="col-12 col-md-9 col-lg-10 p-4">
            <h2 class="mb-4">Bacheca</h2>

            <?php if ($messaggioSuccesso): ?>
                <div class="alert alert-success"><?= htmlspecialchars($messaggioSuccesso) ?></div>
            <?php endif; ?>
            <?php if ($messaggioErrore): ?>
                <div class="alert alert-danger"><?= htmlspecialchars($messaggioErrore) ?></div>
            <?php endif; ?>

            <?php if ($isAdminOrArea): ?>
                <div class="card mb-4">
                    <div class="card-header">Commesse da Assegnare</div>
                    <div class="table-responsive">
                        <table class="table table-striped table-hover mb-0 align-middle">
                            <thead class="table-light">
                            <tr>
                                <th>Protocollo Commessa</th>
                                <th>Protocollo Offerta</th>
                                <th>Azienda</th>
                                <th>Servizio</th>
                                <th class="text-end">Importo</th>
                                <th>Note</th>
                                <th>Consulente incaricato</th>
                                <th class="text-center">Assegna</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php if (!$commesseDaAssegnare): ?>
                                <tr><td colspan="8" class="text-center text-muted py-4">Nessuna commessa aggiudicata presente.</td></tr>
                            <?php endif; ?>
                            <?php foreach ($commesseDaAssegnare as $commessa): ?>
                                <tr>
                                    <td><a href="commesse.php?edit=<?= (int) $commessa['id'] ?>"><?= htmlspecialchars($commessa['protocollo']) ?></a></td>
                                    <td><?= htmlspecialchars($commessa['offerta_protocollo'] ?? '-') ?></td>
                                    <td><?= htmlspecialchars($commessa['azienda_nome'] ?? '-') ?></td>
                                    <td><?= htmlspecialchars($commessa['servizio'] ?? '-') ?></td>
                                    <td class="text-end">€ <?= number_format((float)$commessa['importo_totale'], 2, ',', '.') ?></td>
                                    <td>
                                        <?php if (trim((string)($commessa['note'] ?? '')) !== ''): ?>
                                            <button type="button" class="btn btn-sm btn-outline-secondary js-note-offerta"
                                                    data-bs-toggle="modal" data-bs-target="#modalNoteOfferta"
                                                    data-note="<?= htmlspecialchars($commessa['note'], ENT_QUOTES) ?>"
                                                    title="Visualizza note offerta" aria-label="Visualizza note offerta"><?= menuIcon('Note') ?></button>
                                        <?php else: ?>
                                            <span class="text-muted">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= htmlspecialchars($commessa['consulente_incaricato'] ?? '-') ?></td>
                                    <td class="text-center">
                                        <button type="button" class="btn btn-sm btn-outline-primary js-assegna-consulente"
                                                data-bs-toggle="modal" data-bs-target="#modalAssegnaConsulente"
                                                data-commessa-id="<?= (int) $commessa['id'] ?>"
                                                data-commessa-protocollo="<?= htmlspecialchars($commessa['protocollo'], ENT_QUOTES) ?>"
                                                data-consulente="<?= htmlspecialchars($commessa['consulente_incaricato'] ?? '', ENT_QUOTES) ?>"
                                                title="Assegna consulente"
                                                aria-label="Assegna consulente alla commessa <?= htmlspecialchars($commessa['protocollo'], ENT_QUOTES) ?>">👤</button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($isConsulente): ?>
                <div class="card mb-4">
                    <div class="card-header">Commesse assegnate al tuo account (Consulente)</div>
                    <div class="table-responsive">
                        <table class="table table-striped table-hover mb-0 align-middle">
                            <thead class="table-light">
                            <tr>
                                <th>Protocollo Commessa</th>
                                <th>Protocollo Offerta</th>
                                <th>Azienda</th>
                                <th>Servizio</th>
                                <th>Stato Offerta</th>
                                <th>Data Creazione</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php if (!$commesseVisibili): ?>
                                <tr><td colspan="6" class="text-center text-muted py-4">Nessuna commessa assegnata.</td></tr>
                            <?php endif; ?>
                            <?php foreach ($commesseVisibili as $commessa): ?>
                                <tr>
                                    <td><a href="commesse.php?edit=<?= (int)$commessa['id'] ?>"><?= htmlspecialchars($commessa['protocollo']) ?></a></td>
                                    <td><a href="offerte.php?view=<?= (int)$commessa['offerta_id'] ?>"><?= htmlspecialchars($commessa['offerta_protocollo'] ?? '-') ?></a></td>
                                    <td><?= htmlspecialchars($commessa['azienda_nome'] ?? '-') ?></td>
                                    <td><?= htmlspecialchars($commessa['servizio'] ?? '-') ?></td>
                                    <td><?= htmlspecialchars($commessa['stato'] ?? '-') ?></td>
                                    <td><?= htmlspecialchars(formatDateIt($commessa['creata_il'] ?? null)) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>

            <?php if (!$isConsulente && !$isAdminOrArea): ?>
                <div class="alert alert-info">Nessun contenuto disponibile per i tuoi ruoli correnti.</div>
            <?php endif; ?>
        </main>
    </div>
</div>

<?php if ($isAdminOrArea): ?>
<?php require __DIR__ . '/includes/assegnazione_modal.php'; ?>
<div class="modal fade" id="modalNoteOfferta" tabindex="-1" aria-labelledby="modalNoteOffertaLabel" aria-hidden="true">
    <div class="modal-dialog"><div class="modal-content">
        <div class="modal-header">
            <h5 class="modal-title" id="modalNoteOffertaLabel">Note offerta</h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
        </div>
        <div class="modal-body"><p id="testoNoteOfferta" class="text-break" style="white-space: pre-wrap"></p></div>
    </div></div>
</div>
<script>
document.getElementById('modalNoteOfferta').addEventListener('show.bs.modal', (event) => {
    document.getElementById('testoNoteOfferta').textContent = event.relatedTarget?.dataset.note || '';
});
</script>
<?php endif; ?>
<?php renderFooter(); ?>
