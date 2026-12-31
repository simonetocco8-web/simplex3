<?php
$expenses = jobExpenses($pdo, $editId);
$money = fn(int $amount) => number_format($amount / 100, 2, ',', '.') . ' €';
foreach ($expenses as $type => $rows):
    $trip = $type === 'trasferta';
    $sum = $km = 0;
?>
<section class="card mb-4" data-type="<?= $type ?>">
    <div class="card-header d-flex flex-wrap gap-2 justify-content-between align-items-center">
        <h3 class="h5 mb-0"><?= $trip ? 'Spesa di Trasferta' : 'Ulteriori Spese' ?></h3>
        <button type="button" class="btn btn-primary btn-sm" data-edit>+ Aggiungi <?= $type ?></button>
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead><tr><th>Data</th>
                <?php if ($trip): ?>
                    <th>Partenza</th><th>Arrivo</th><th class="text-end">Km A/R</th><th class="text-end">€/Km</th>
                    <th class="text-end">Totale</th><th>Note</th>
                <?php else: ?>
                    <th>Descrizione</th><th>Origine</th><th class="text-end">Importo</th>
                <?php endif; ?>
                <th class="text-end">Azioni</th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $item):
                $automatic = isset($item['offerta']);
                $cost = consuntivoCents($trip ? $item['costo_totale'] : $item['importo']);
                $sum += $cost;
                $km += consuntivoCents($item['km_totali'] ?? 0);
            ?>
                <tr>
                    <td data-label="Data"><?= formatDateIt($item['data_' . $type]) ?></td>
                    <?php if ($trip): ?>
                        <td data-label="Partenza"><?= htmlspecialchars($item['luogo_partenza']) ?></td>
                        <td data-label="Arrivo"><?= htmlspecialchars($item['luogo_arrivo']) ?></td>
                        <td data-label="Km A/R" class="text-end"><?= number_format($item['km_totali'], 2, ',', '.') ?></td>
                        <td data-label="€/Km" class="text-end"><?= number_format($item['costo_km'], 4, ',', '.') ?></td>
                    <?php elseif ($automatic): ?>
                        <td data-label="Descrizione">Compenso Promotore/Segnalatore – <?= htmlspecialchars($item['ragione_sociale']) ?>
                            (<?= number_format($item['commissione_valore'], 2, ',', '.') . ($item['commissione_tipo']==='euro' ? ' €' : '%') ?>)
                            <div class="small">Offerta <?= htmlspecialchars($item['protocollo']) ?></div></td>
                        <td data-label="Origine"><span class="badge text-bg-info">Offerta</span></td>
                    <?php else: ?>
                        <td data-label="Descrizione"><?= htmlspecialchars($item['descrizione']) ?><div class="small text-muted text-break"><?= htmlspecialchars($item['note'] ?? '') ?></div></td>
                        <td data-label="Origine"><span class="badge text-bg-secondary">Manuale</span></td>
                    <?php endif; ?>
                    <td data-label="<?= $trip ? 'Totale' : 'Importo' ?>" class="text-end text-nowrap"><?= $money($cost) ?></td>
                    <?php if ($trip): ?><td data-label="Note" class="text-break"><?= htmlspecialchars($item['note'] ?? '') ?></td><?php endif; ?>
                    <td data-label="Azioni" class="text-end">
                        <?php if ($automatic): ?>
                            <a href="offerte.php?edit=<?= (int)$item['offerta'] ?>">Vai all'offerta</a>
                        <?php else: ?>
                            <button type="button" class="btn btn-sm btn-outline-primary" data-edit="<?= htmlspecialchars(json_encode($item), ENT_QUOTES) ?>">Modifica</button>
                            <button type="button" class="btn btn-sm btn-outline-danger" data-delete="<?= (int)$item['id'] ?>">Elimina</button>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot class="fw-semibold bg-body-tertiary"><tr>
                <th colspan="3">Totale <?= $trip ? 'trasferte' : 'ulteriori spese' ?></th>
                <?php if ($trip): ?><th class="text-end"><?= number_format($km/100, 2, ',', '.') ?> km</th><td></td><?php endif; ?>
                <th class="text-end text-nowrap" data-sum="<?= $sum ?>"><?= $money($sum) ?></th>
                <td colspan="<?= $trip ? 2 : 1 ?>"></td>
            </tr></tfoot>
        </table>
    </div>
</section>
<?php endforeach; ?>
