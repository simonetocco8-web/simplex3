<?php
// Solo CLI, in manutenzione. Le stesse migrazioni additive sono usate dalle pagine.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if ($argc > 2 || ($argc === 2 && $argv[1] !== '--collega')) {
    fwrite(STDERR, "Uso: php scripts/aggiorna_simplex3.php [--collega]\n");
    exit(1);
}
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/company.php';
require_once __DIR__ . '/../includes/assegnazione.php';
require_once __DIR__ . '/../includes/momenti.php';

$apply = $argc === 2;
$tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
if (in_array('aziende_file', $tables, true)) ensureCompanyFileLabel($pdo);
ensureAssignmentSchema($pdo);
$required = ['commesse', 'offerte', 'offerta_momenti_lavorazione', 'commessa_momenti_lavorazione'];
$missing = array_diff($required, $tables);
if ($missing) {
    echo 'Moduli ancora da inizializzare: ' . implode(', ', $missing) . ".\n";
    exit(1);
}
ensureMomentiSchema($pdo);
ensureConsuntivoSchema($pdo);
checkMomentCascades($pdo);
echo "Schema aggiornato.\n";

$source = $pdo->prepare('SELECT * FROM offerta_momenti_lavorazione WHERE offerta_id=? ORDER BY id');
$target = $pdo->prepare('SELECT * FROM commessa_momenti_lavorazione WHERE commessa_id=? AND attivo=1 ORDER BY id');
$update = $pdo->prepare('UPDATE commessa_momenti_lavorazione SET offerta_momento_id=?
    WHERE id=? AND commessa_id=? AND attivo=1 AND offerta_momento_id IS NULL');
$count = $errors = 0;
$pdo->beginTransaction();
try {
    $jobs = $pdo->query('SELECT c.id, c.offerta_id, o.id AS origine FROM commesse c
        LEFT JOIN offerte o ON c.offerta_id=o.id ORDER BY c.id');
    foreach ($jobs as $job) {
        $jobId = (int)$job['id'];
        $offerId = (int)$job['offerta_id'];
        if (!$job['origine']) {
            fwrite(STDERR, "Commessa #$jobId senza offerta #$offerId.\n");
            $errors++;
            continue;
        }
        $source->execute([$offerId]);
        $target->execute([$jobId]);
        try {
            $links = legacyMomentLinks($offerId, $jobId, $source->fetchAll(), $target->fetchAll());
        } catch (DomainException $e) {
            fwrite(STDERR, $e->getMessage() . "\n");
            $errors++;
            continue;
        }
        $count += count($links);
        if ($apply) {
            foreach ($links as $id => $origin) {
                $update->execute([$origin, $id, $jobId]);
                if ($update->rowCount() !== 1) throw new RuntimeException("Momento #$id modificato durante la verifica.");
            }
        }
    }
    $orphans = $pdo->query('SELECT m.id, m.commessa_id FROM commessa_momenti_lavorazione m
        LEFT JOIN commesse c ON c.id=m.commessa_id WHERE c.id IS NULL');
    foreach ($orphans as $row) {
        fwrite(STDERR, "Momento #{$row['id']} senza commessa #{$row['commessa_id']}.\n");
        $errors++;
    }
    echo "Collegamenti certi da applicare: $count. Anomalie: $errors.\n";
    if (!$apply || $errors) {
        $pdo->rollBack();
        echo "Nessun collegamento modificato.\n";
        exit($errors ? 2 : 0);
    }
    $pdo->commit();
    echo "Collegamenti applicati.\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
}
