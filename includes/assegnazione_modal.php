<div class="modal fade" id="modalAssegnaConsulente" tabindex="-1" aria-labelledby="modalAssegnaConsulenteLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="post">
                <div class="modal-header">
                    <h5 class="modal-title" id="modalAssegnaConsulenteLabel">Assegna consulente alla commessa</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
                </div>
                <div class="modal-body">
                    <p>Commessa: <strong id="protocolloCommessaModal"></strong></p>
                    <input type="hidden" name="azione" value="assegna_consulente">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token_bacheca']) ?>">
                    <input type="hidden" name="commessa_id" id="commessaIdModal">
                    <label class="form-label" for="consulenteIncaricatoModal">Consulente incaricato</label>
                    <select class="form-select" name="consulente_utente_id" id="consulenteIncaricatoModal" required>
                        <option value="">-- Seleziona --</option>
                        <?php foreach ($consulentiDisponibili as $consulenteId => $consulente): ?>
                            <option value="<?= (int)$consulenteId ?>"><?= htmlspecialchars($consulente) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label class="form-label mt-3" for="noteAssegnazioneModal">Note</label>
                    <textarea class="form-control" rows="4" name="note_assegnazione" id="noteAssegnazioneModal"
                              placeholder="Inserisci eventuali indicazioni per il consulente"></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Annulla</button>
                    <button type="submit" class="btn btn-primary">Salva assegnazione</button>
                </div>
            </form>
        </div>
    </div>
</div>
<script>
document.getElementById('modalAssegnaConsulente').addEventListener('show.bs.modal', (event) => {
    document.getElementById('noteAssegnazioneModal').value = '';
    const button = event.relatedTarget;
    if (!button) return;
    document.getElementById('commessaIdModal').value = button.dataset.commessaId;
    document.getElementById('protocolloCommessaModal').textContent = button.dataset.commessaProtocollo;
    document.getElementById('consulenteIncaricatoModal').value = '';
});
</script>
