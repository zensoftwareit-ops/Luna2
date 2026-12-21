<?php

declare(strict_types=1);

use Luna\Service\BankingService;
use Luna\Service\FiscalEvidenceFile;
use Luna\Service\OfficialPrintService;

// Injected only by fiscal_prints.php after seeding the synthetic schema.
$bank = $add('bank_accounts', ['organization_id'=>$org, 'iban'=>'LAB-NOT-AN-IBAN', 'name'=>'Banca sintetica B4']);
$movement = static fn (int $amt): int => $add('bank_transactions', ['organization_id'=>$org, 'bank_account_id'=>$bank, 'booking_date'=>'2032-01-03', 'amount'=>$amt]);
$moveA = $movement(40);
$moveB = $movement(100);
$payment = $add('payments', ['organization_id'=>$org, 'bank_account_id'=>$bank, 'payment_type'=>'RECEIPT',
    'payment_date'=>'2032-01-04','amount'=>100,'bank_amount'=>100,'method'=>'MP05','status'=>'POSTED']);
$otherDb = new PDO("mysql:host=127.0.0.1;port=33317;dbname=$name;charset=utf8mb4", 'root', '', [
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES=>false,
]);
$banking = new BankingService($db, $org, $user);
$otherBanking = new BankingService($otherDb, $org, $user);
$db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
$db->beginTransaction();
try {
    $assert((int)$db->query("SELECT COUNT(*) FROM reconciliation_links WHERE payment_id=$payment")->fetchColumn() === 0, 'B4 old reader snapshot');
    $otherBanking->reconcile($moveA, $payment, 40);
    $rejected = false;
    try { $banking->reconcile($moveB, $payment, 70); }
    catch (InvalidArgumentException $e) { $rejected = str_contains($e->getMessage(), 'residuo'); }
    $assert($rejected && $db->inTransaction(), 'B4 concurrent allocation cannot exceed residual, caller transaction remains open');
} finally {
    $db->rollBack();
}
$rejected = false;
try { $banking->reconcile($moveB, $payment, 70); } catch (InvalidArgumentException $e) { $rejected = str_contains($e->getMessage(), 'residuo'); }
$assert($rejected && (float)$db->query("SELECT SUM(matched_amount) FROM reconciliation_links WHERE payment_id=$payment")->fetchColumn() === 40.0,
    'B4 retry uses the current residual and leaves the original link intact');
$banking->reconcile($moveB, $payment, 60);
$assert((int)$db->query("SELECT reconciled FROM payments WHERE id=$payment")->fetchColumn() === 1, 'B4 exact residual fully reconciles payment');
$link = (int)$db->query("SELECT id FROM reconciliation_links WHERE bank_transaction_id=$moveA")->fetchColumn();
$banking->unreconcile($link);
$assert((int)$db->query("SELECT reconciled FROM payments WHERE id=$payment")->fetchColumn() === 0
    && $db->query("SELECT reconciliation_status FROM bank_transactions WHERE id=$moveA")->fetchColumn() === 'UNMATCHED'
    && (float)$db->query("SELECT amount FROM payments WHERE id=$payment")->fetchColumn() === 100.0,
    'B4 detaching reopens the reconciliation without reversing the payment');
$wrongTenant = new BankingService($db, $other, $user);
$stillLinked = (int) $db->query("SELECT id FROM reconciliation_links WHERE bank_transaction_id=$moveB")->fetchColumn();
$denied = false;
try { $wrongTenant->unreconcile($stillLinked); } catch (InvalidArgumentException) { $denied = true; }
$assert($denied && (int) $db->query("SELECT COUNT(*) FROM reconciliation_links WHERE id=$stillLinked")->fetchColumn() === 1, 'B4 other tenant cannot detach a link');
$legacyMovement = $movement(10);
$legacyLink = $add('reconciliation_links', ['organization_id'=>$org,'bank_transaction_id'=>$legacyMovement,'matched_amount'=>10,'matched_at'=>'2032-01-05 00:00:00']);
$banking->unreconcile($legacyLink);
$assert((int)$db->query("SELECT COUNT(*) FROM reconciliation_links WHERE id=$legacyLink")->fetchColumn() === 0, 'B4 legacy link without payment remains detachable');

$book = static function (string $protocol, int $amount = 122, string $date = '2032-02-02') use ($add, $org, $account, $offset): int {
    $entry = $add('journal_entries', ['organization_id'=>$org,'protocol_number'=>$protocol,'entry_date'=>$date,'competence_date'=>$date,
        'entry_type'=>'MANUAL','status'=>'POSTED','description'=>'Scrittura sintetica B4','total_debit'=>$amount,'total_credit'=>$amount]);
    $add('journal_entry_lines', ['organization_id'=>$org,'journal_entry_id'=>$entry,'line_number'=>1,'account_id'=>$account,'debit'=>$amount,'credit'=>0]);
    $add('journal_entry_lines', ['organization_id'=>$org,'journal_entry_id'=>$entry,'line_number'=>2,'account_id'=>$offset,'debit'=>0,'credit'=>$amount]);
    return $entry;
};
$firstEntry = $book('B4-SNAPSHOT');
$stale = $prints->generate('JOURNAL','2032-02-01','2032-02-28',null);
$prints->validate($stale, 'SYNTHETIC-B4');
$late = $book('B4-LATE', 100);
$denied = false;
try { $prints->lock($stale); } catch (InvalidArgumentException $e) { $denied = str_contains($e->getMessage(), 'Rigenerare'); }
$assert($denied && $db->query("SELECT status FROM official_print_runs WHERE id=$stale")->fetchColumn() === 'VALIDATED'
    && (int)$db->query("SELECT SUM(is_finalized) FROM journal_entries WHERE id IN ($firstEntry,$late)")->fetchColumn() === 0
    && (int)$db->query("SELECT COUNT(*) FROM accounting_period_locks WHERE organization_id=$org AND starts_on='2032-02-01'")->fetchColumn() === 0,
    'B4 stale print never finalizes new entries or locks the period');
$carryOnly = $prints->generate('JOURNAL','2032-02-01','2032-02-28',null);
$prints->validate($carryOnly, 'SYNTHETIC-B4');
$book('B4-CARRY', 50, '2032-01-31');
$denied = false;
try { $prints->lock($carryOnly); } catch (InvalidArgumentException) { $denied = true; }
$assert($denied, 'B4 stale carry-forward blocks even when all period rows match');
$current = $prints->generate('JOURNAL','2032-02-01','2032-02-28',null);
$prints->validate($current, 'SYNTHETIC-B4');
$prints->lock($current);
$assert((int)$db->query("SELECT COUNT(*) FROM journal_entries WHERE id IN ($firstEntry,$late) AND finalized_print_run_id=$current")->fetchColumn() === 2,
    'B4 current print finalizes the exact synthetic rows represented');
[$path,$row,$original] = $prints->file($current);
try {
    file_put_contents($path, str_repeat('x', strlen($original)));
    $rejected = false;
    try { $prints->dossier($current); } catch (RuntimeException) { $rejected = true; }
    $assert($rejected && hash('sha256',$original) === $row['file_sha256'], 'B4 same-length changed bytes cannot enter the dossier');
} finally { file_put_contents($path, $original); }
$foreignArchive = $out . '/storage/private/official-prints/' . $other;
mkdir($foreignArchive, 0750, true);
file_put_contents($foreignArchive . '/other-tenant.pdf', $original);
$rejected = false;
try {
    FiscalEvidenceFile::read($out, 'storage/private/official-prints/' . $org,
        'storage/private/official-prints/' . $other . '/other-tenant.pdf', $row['file_sha256']);
} catch (RuntimeException) { $rejected = true; }
$assert($rejected, 'B4 evidence path outside the tenant archive is not accepted even with matching bytes');
$legacyEntry = $book('B4-LEGACY', 37, '2032-03-03');
$legacyPrint = $prints->generate('JOURNAL','2032-03-01','2032-03-31',null);
[, $legacyRun] = $prints->file($legacyPrint);
$legacySnapshot = json_decode($legacyRun['snapshot_json'], true, 512, JSON_THROW_ON_ERROR);
unset($legacySnapshot['journal_entry_ids']);
$legacyJson = json_encode($legacySnapshot, JSON_THROW_ON_ERROR);
$db->prepare('UPDATE official_print_runs SET snapshot_json=?, snapshot_sha256=? WHERE id=?')
    ->execute([$legacyJson, hash('sha256',$legacyJson), $legacyPrint]);
$prints->validate($legacyPrint, 'SYNTHETIC-LEGACY');
$prints->lock($legacyPrint);
$assert((int)$db->query("SELECT finalized_print_run_id FROM journal_entries WHERE id=$legacyEntry")->fetchColumn() === $legacyPrint,
    'B4 compatible pre-upgrade print without technical IDs can still be locked when every printed row agrees');
