<div id="economia" data-planned="<?= $plannedTotal ?>" data-actual="<?= $actualTotal ?>">
    <div id="elenco-spese"><?php require __DIR__ . '/spese.php'; ?></div>
    <section class="card mb-4">
        <h3 class="card-header h5">Riepilogo economico complessivo</h3>
        <dl class="list-group list-group-flush mb-0" aria-live="polite">
            <?php foreach (['preventivo'=>'Totale preventivo', 'delta'=>'Delta', 'spesa'=>'Ulteriori Spese',
                            'trasferta'=>'Spese di Trasferta', 'totale'=>'Totale complessivo'] as $key=>$label): ?>
                <div class="list-group-item d-flex gap-2 justify-content-between flex-wrap <?= $key === 'totale' ? 'fs-5 fw-bold bg-body-tertiary' : '' ?>">
                    <dt><?= $label ?></dt><dd class="ms-auto mb-0 text-end" data-result="<?= $key ?>"></dd>
                </div>
            <?php endforeach; ?>
        </dl>
    </section>
    <div class="modal fade" id="modale-spesa" tabindex="-1" aria-labelledby="titolo-spesa" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" method="post" action="commesse.php?edit=<?= $editId ?>">
                <input type="hidden" name="azione" value="spesa">
                <input type="hidden" name="id" value="<?= $editId ?>">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_consuntivo'] ?>">
                <input type="hidden" name="tipo">
                <input type="hidden" name="voce">
                <div class="modal-header">
                    <h3 class="modal-title fs-5" id="titolo-spesa"></h3>
                    <button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Chiudi"></button>
                </div>
                <div class="modal-body">
                    <fieldset data-kind="trasferta" class="row g-2">
                        <label class="col-12">Data<input class="form-control" type="date" name="data_trasferta" required></label>
                        <label class="col-sm-6">Luogo Partenza<input class="form-control" name="luogo_partenza" maxlength="150" required></label>
                        <label class="col-sm-6">Luogo Arrivo<input class="form-control" name="luogo_arrivo" maxlength="150" required></label>
                        <label class="col-sm-6">Km Totali A/R<input class="form-control" inputmode="decimal" name="km_totali" pattern="[0-9]{1,8}([.,][0-9]{1,2})?" required></label>
                        <label class="col-sm-6">Costo a Km<input class="form-control" inputmode="decimal" name="costo_km" pattern="[0-9]{1,6}([.,][0-9]{1,4})?" required></label>
                        <label class="col-12">Costo Totale<input class="form-control" readonly id="costo-trasferta"></label>
                    </fieldset>
                    <fieldset data-kind="spesa" class="row g-2">
                        <label class="col-12">Data<input class="form-control" type="date" name="data_spesa" required></label>
                        <label class="col-12">Descrizione<input class="form-control" name="descrizione" maxlength="255" required></label>
                        <label class="col-12">Importo (€)<input class="form-control" name="importo" inputmode="decimal" pattern="[0-9]{1,10}([.,][0-9]{1,2})?" required></label>
                    </fieldset>
                    <label class="w-100 mt-2">Note<textarea class="form-control" name="note"></textarea></label>
                </div>
                <div class="modal-footer">
                    <button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Annulla</button>
                    <button class="btn btn-primary" type="submit">Salva</button>
                </div>
            </form>
        </div>
    </div>
</div>
<script src="assets/js/economia.js" defer></script>
