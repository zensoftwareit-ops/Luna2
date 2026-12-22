<?php

declare(strict_types=1);

use Luna\Service\AccountingService;
use Luna\Service\InventoryService;
use Luna\Service\OfficialPrintService;
use Luna\Service\PartyLedgerService;
use Luna\Service\ReceivablesService;
use Luna\Service\VatComplianceService;
use Luna\Service\VatService;
use Luna\Service\VatSourceOverlap;
use Luna\Service\VatReceiptGuard;

// Runs only inside the synthetic schema prepared by fiscal_prints.php.
$mixedOrg = $add('organizations', [
    'business_name' => 'Fonti miste B6.1', 'tax_code' => '00000000001', 'address' => 'Via del Laboratorio 1',
    'postal_code' => '20100', 'city' => 'Milano',
]);
$fixturesVat = new VatService($db, $mixedOrg, $user);
$fixturesCompliance = new VatComplianceService($db, $mixedOrg, $user);
$overlap = new VatSourceOverlap($db, $mixedOrg);
$moveVat = static function (string $source, int $month, float $base, float $tax, array $extras = []) use ($add, $mixedOrg): int {
    return $add('vat_movements', $extras + [
        'organization_id' => $mixedOrg, 'register_type' => 'SALES', 'source_type' => $source,
        'period_year' => 2037, 'period_month' => $month, 'movement_date' => sprintf('2037-%02d-12', $month),
        'vat_code' => 'E01', 'vat_rate' => 22, 'taxable_amount' => $base, 'vat_amount' => $tax, 'vat_due_amount' => $tax,
    ]);
};
$calculateMonth = static fn (int $month): int => $fixturesVat->calculateSettlement([
    'period_type' => 'MONTHLY', 'period_year' => 2037, 'period_number' => $month, 'previous_credit' => '0',
]);
$readSettlement = static fn (int $id): array => $db->query("SELECT * FROM vat_settlements WHERE id=$id")->fetch();
$isBlocked = static function (callable $action): bool {
    try { $action(); }
    catch (RuntimeException|InvalidArgumentException $exception) {
        return str_contains($exception->getMessage(), VatSourceOverlap::WARNING);
    }
    return false;
};
$moveVat('DOCUMENT', 1, 100, 22);
$moveVat('DOCUMENT', 1, 50, 11);
$moveVat('DATEV_PDF', 1, 100, 22, ['organization_id' => $lipeOther]);
$moveVat('DATEV_PDF', 1, 100, 22, ['register_type' => 'PURCHASES', 'vat_due_amount' => 0]);
$moveVat('DATEV_PDF', 2, 100, 22);
$fixturesCompliance->saveLipeClassification(2037, [
    'vat_code' => 'E01', 'active_treatment' => 'INCLUDE', 'passive_treatment' => 'INCLUDE', 'reason' => 'Solo fixture',
]);
$jan = $calculateMonth(1);
$feb = $calculateMonth(2);
$calculateMonth(3);
$fixturesVat->updateSettlementStatus($feb, 'SUBMITTED');
$frozenFeb = $readSettlement($feb);
$assert($overlap->periods(2037, 1, 3) === [] && (float) $readSettlement($jan)['vat_debit'] === 33.0,
    'E01 no overlap across tenants, months or register types');
$mixedLipe = $fixturesCompliance->generateLipe(2037, 1);
$mixedAnnual = $fixturesCompliance->generateAnnual(2037);
$readValidation = static function (string $table, int $id) use ($db): array {
    return json_decode($db->query("SELECT validation_json FROM `$table` WHERE id=$id")->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
};
$assert($readValidation('lipe_communications', $mixedLipe)['valid'] && $readValidation('vat_annual_summaries', $mixedAnnual)['valid'],
    'E01 control: mixed sources in unrelated scopes remain reviewable');
$snapshotPrints = new OfficialPrintService($db, $mixedOrg, $user, $evidenceBase);
$stalePrint = $snapshotPrints->generate('VAT_LIQUIDATION', '2037-01-01', '2037-01-31', null);
$snapshotPrints->validate($stalePrint, 'E01 fixture');

$moveVat('DATEV_PDF', 1, 100, 22);
$assert($overlap->periods(2037, 1, 3) === [
    ['month' => 1, 'register_type' => 'SALES', 'movement_rows' => 2, 'cash_events' => 0],
], 'E01 duplicate candidate D1 and distinct D2 are both observable, never inferred');
$assert($isBlocked(fn () => $fixturesVat->updateSettlementStatus($jan, 'SUBMITTED'))
    && $isBlocked(fn () => $fixturesVat->updateSettlementStatus($jan, 'PAID', '2037-02-16', 'F24 fixture')),
    'E01 stale calculated settlement cannot be finalised or bypassed via direct PAID');
$assert($isBlocked(fn () => $fixturesCompliance->changeStatus('lipe_communications', $mixedLipe, 'REVIEWED'))
    && $isBlocked(fn () => $fixturesCompliance->changeStatus('vat_annual_summaries', $mixedAnnual, 'LOCKED')),
    'E01 stale green compliance drafts cannot bypass review');
$fixturesVat->invalidateForDate('2037-01-12');
$assert($readSettlement($jan)['status'] === 'DRAFT' && $isBlocked(fn () => $snapshotPrints->lock($stalePrint)),
    'E01/E10 stale validated fiscal print cannot be locked even after the settlement leaves the printable list');
$assert($calculateMonth(1) === $jan && $readSettlement($jan)['status'] === 'CALCULATED'
    && (float) $readSettlement($jan)['vat_debit'] === 22.0 && (float) $readSettlement($jan)['excluded_document_vat_debit'] === 33.0,
    'E01 legacy preview preserved without declaring 22 the approved result or assuming 150/33');
$assert($readSettlement($feb) === $frozenFeb, 'E01 unrelated finalised history was not rewritten');
$assert($fixturesCompliance->generateLipe(2037, 1) === $mixedLipe
    && !$readValidation('lipe_communications', $mixedLipe)['valid']
    && in_array(VatSourceOverlap::WARNING, $readValidation('lipe_communications', $mixedLipe)['errors'], true),
    'E01 even a numerically matching LIPE is not validated on unresolved sources');
$assert($fixturesCompliance->generateAnnual(2037) === $mixedAnnual
    && !$readValidation('vat_annual_summaries', $mixedAnnual)['valid'], 'E01 annual reconciliation flags unresolved sources');
$blockedPrint = $snapshotPrints->generate('VAT_LIQUIDATION', '2037-01-01', '2037-01-31', null);
$assert($isBlocked(fn () => $snapshotPrints->validate($blockedPrint, 'E01 fixture')), 'E01 current print with mixed sources not validatable');

$cashMove = $moveVat('DOCUMENT', 5, 50, 11, ['collectability' => 'CASH', 'vat_due_amount' => 0]);
$cashPayment = $add('payments', ['organization_id' => $mixedOrg, 'payment_type' => 'RECEIPT', 'payment_date' => '2037-06-05',
    'amount' => 61, 'method' => 'MP05', 'status' => 'POSTED']);
$add('vat_cash_events', ['organization_id' => $mixedOrg, 'vat_movement_id' => $cashMove, 'payment_id' => $cashPayment,
    'recognition_date' => '2037-06-05', 'recognized_taxable' => 50, 'recognized_vat_due' => 11]);
$moveVat('DATEV_PDF', 6, 100, 22);
$assert($overlap->periods(2037, 5, 6) === [
    ['month' => 6, 'register_type' => 'SALES', 'movement_rows' => 0, 'cash_events' => 1],
] && $isBlocked(fn () => $fixturesVat->updateSettlementStatus($calculateMonth(6), 'SUBMITTED')),
    'E01/E06 cash-only overlap uses the recognition month, not the movement month');
$moveVat('DOCUMENT', 11, 150, 33, ['register_type' => 'PURCHASES', 'deductible_vat' => 33, 'vat_due_amount' => 0]);
$moveVat('DATEV_PDF', 11, 100, 22, ['register_type' => 'PURCHASES', 'deductible_vat' => 22, 'vat_due_amount' => 0]);
$november = $calculateMonth(11);
$assert((float) $readSettlement($november)['balance'] === -22.0 && $isBlocked(fn () => $fixturesVat->calculateSettlement([
    'period_type' => 'MONTHLY', 'period_year' => 2037, 'period_number' => 12,
])) && (int) $db->query("SELECT COUNT(*) FROM vat_settlements WHERE organization_id=$mixedOrg AND period_year=2037 AND period_number=12")->fetchColumn() === 0,
    'E01 provisional mixed-source credit cannot silently propagate to the next period');

$stock = new InventoryService($db, $mixedOrg, $user);
$warehouse = $add('warehouses', ['organization_id' => $mixedOrg, 'code' => 'LAB-E11', 'name' => 'Magazzino sintetico']);
$product = $add('products', ['organization_id' => $mixedOrg, 'code' => 'LAB-E11', 'name' => 'Prodotto sintetico', 'track_inventory' => 1]);
$stockBase = ['warehouse_id' => $warehouse, 'product_id' => $product, 'movement_date' => '2037-07-12'];
$stock->postMovement($stockBase + ['movement_type' => 'IN', 'quantity' => 10, 'unit_cost' => 5]);
$out = $stock->postMovement($stockBase + ['movement_type' => 'OUT', 'quantity' => 4]);
$return = $stockBase + ['movement_type' => 'IN', 'quantity' => 1, 'reversed_movement_id' => $out,
    'movement_uuid' => '00000000-0000-4000-8000-000000000011'];
$returned = $stock->postMovement($return);
$assert($stock->postMovement($return) === $returned
    && (float) $db->query("SELECT quantity FROM inventory_balances WHERE organization_id=$mixedOrg AND product_id=$product")->fetchColumn() === 7.0
    && (int) $db->query("SELECT COUNT(*) FROM journal_entries WHERE organization_id=$mixedOrg")->fetchColumn() === 0,
    'E11 10 - 4 + 1 = 7; replay of the return is idempotent and produces no automatic financial posting');

$adjustment = ['fiscal_year' => 2037, 'period_month' => 7, 'adjustment_type' => 'PRO_RATA',
    'description' => 'Delta sintetico, non criterio fiscale', 'vat_credit_delta' => '20.00'];
$liquidation = $calculateMonth(7);
$draft = $fixturesCompliance->saveAdjustment($adjustment + ['approved' => '0']);
$assert($db->query("SELECT status FROM vat_adjustments WHERE id=$draft")->fetchColumn() === 'DRAFT'
    && $readSettlement($liquidation)['status'] === 'CALCULATED'
    && $calculateMonth(7) === $liquidation && (float) $readSettlement($liquidation)['vat_credit'] === 0.0,
    'E05 explicit false does not approve or alter the saved result');
$approved = $fixturesCompliance->saveAdjustment($adjustment + ['approved' => 'on']);
$assert($db->query("SELECT status FROM vat_adjustments WHERE id=$approved")->fetchColumn() === 'APPROVED'
    && $readSettlement($liquidation)['status'] === 'DRAFT'
    && $calculateMonth(7) === $liquidation && (float) $readSettlement($liquidation)['vat_credit'] === 20.0,
    'E05 approved delta stays separate and invalidates only the preliminary calculation');
$fixturesVat->updateSettlementStatus($liquidation, 'SUBMITTED');
$frozen = $readSettlement($liquidation);
$adjustmentCount = static fn (): int => (int) $db->query("SELECT COUNT(*) FROM vat_adjustments WHERE organization_id=$mixedOrg")->fetchColumn();
$before = $adjustmentCount();
$rejected = false;
try { $fixturesCompliance->saveAdjustment($adjustment + ['approved' => 1]); }
catch (RuntimeException $exception) { $rejected = str_contains($exception->getMessage(), 'periodo IVA è definitivo'); }
$assert($rejected && $adjustmentCount() === $before && $readSettlement($liquidation) === $frozen,
    'E05 failed approval in a final period leaves neither a new approved adjustment nor a changed snapshot');
$august = $calculateMonth(8);
$db->beginTransaction();
try {
    $assert($readSettlement($august)['status'] === 'CALCULATED', 'E05 create a stale reader snapshot');
    (new VatService($otherDb, $mixedOrg, $user))->updateSettlementStatus($august, 'SUBMITTED');
    $failure = '';
    try { $fixturesCompliance->saveAdjustment(array_replace($adjustment, ['period_month' => 8, 'approved' => 1])); }
    catch (RuntimeException $exception) { $failure = $exception->getMessage(); }
    $assert((str_contains($failure, 'periodo IVA è definitivo') || str_contains($failure, 'periodo IVA è cambiato'))
        && $adjustmentCount() === $before, 'E05 stale snapshot is refused before writing');
} finally {
    if ($db->inTransaction()) $db->rollBack();
}
$assert($readSettlement($august)['status'] === 'SUBMITTED' && $adjustmentCount() === $before, 'E05 concurrent final snapshot and adjustments unchanged');

$accounting = new AccountingService($db, $mixedOrg, $user);
$receivables = new ReceivablesService($db, $mixedOrg, $user);
$addAccount = static function (string $key, string $type) use ($add, $mixedOrg): int {
    $id = $add('chart_of_accounts', ['organization_id' => $mixedOrg, 'code' => $key, 'name' => $key, 'account_type' => $type]);
    $add('accounting_account_mappings', ['organization_id' => $mixedOrg, 'mapping_key' => $key, 'account_id' => $id]);
    return $id;
};
$payable = $addAccount('TRADE_PAYABLES', 'LIABILITY');
$addAccount('PURCHASE_COSTS', 'EXPENSE');
$addAccount('VAT_RECEIVABLE', 'ASSET');
$addAccount('CASH', 'ASSET');
$supplier = $add('suppliers', ['organization_id' => $mixedOrg, 'code' => 'LAB-E04', 'business_name' => 'Fornitore sintetico']);
$purchase = static function (string $number, float $base, float $iva, float $retention) use ($add, $mixedOrg, $supplier): int {
    $total = $base + $iva;
    return $add('documents', [
        'organization_id' => $mixedOrg, 'document_type' => 'PURCHASE_INVOICE', 'number' => $number, 'fiscal_year' => 2037,
        'document_date' => '2037-09-30', 'registration_date' => '2037-10-05', 'sdi_received_at' => '2037-10-02 09:00:00',
        'counterparty_type' => 'SUPPLIER', 'counterparty_id' => $supplier, 'counterparty_name' => 'Fornitore sintetico',
        'taxable_total' => $base, 'vat_total' => $iva, 'total' => $total, 'balance_due' => $total - $retention,
        'withholding_total' => $retention, 'status' => 'RECEIVED',
    ]);
};
$payInvoice = static function (int $doc, float $amount) use ($db, $receivables): void {
    $item = (int) $db->query("SELECT id FROM accounting_open_items WHERE document_id=$doc")->fetchColumn();
    $receivables->recordPayment(['open_item_id' => $item, 'amount' => $amount, 'payment_date' => '2037-11-02']);
};
$residual = static fn (int $doc): float => (float) $db->query("SELECT original_amount - settled_amount FROM accounting_open_items WHERE document_id=$doc")->fetchColumn();
$plain = $purchase('E03/37', 100, 22, 0);
$receivables->syncDocumentById($plain);
$step0 = $residual($plain);
$payInvoice($plain, 50);
$step1 = $residual($plain);
$payInvoice($plain, 72);
$assert([$step0, $step1, $residual($plain)] === [122.0, 72.0, 0.0], 'E03 real payment allocations have the expected residuals');

$subjectToWithholding = $purchase('E04/37', 300, 66, 60);
$mapMissing = false;
try { $accounting->postDocument($subjectToWithholding); }
catch (RuntimeException $exception) { $mapMissing = str_contains($exception->getMessage(), 'WITHHOLDING_PAYABLE'); }
$assert($mapMissing && (int) $db->query("SELECT COUNT(*) FROM journal_entries WHERE organization_id=$mixedOrg AND source_type='DOCUMENT' AND source_id=$subjectToWithholding")->fetchColumn() === 0
    && (int) $db->query("SELECT COUNT(*) FROM vat_movements WHERE document_id=$subjectToWithholding")->fetchColumn() === 0,
    'E04 missing mapping does not leave a partial posting or VAT movement');
$treasury = $addAccount('WITHHOLDING_PAYABLE', 'LIABILITY');
$entry = $accounting->postDocument($subjectToWithholding);
$creditLine = static fn (int $account): float => (float) $db->query("SELECT SUM(credit) FROM journal_entry_lines WHERE journal_entry_id=$entry AND account_id=$account")->fetchColumn();
$receivables->syncDocumentById($subjectToWithholding);
$payInvoice($subjectToWithholding, 100);
$assert($creditLine($payable) === 306.0 && $creditLine($treasury) === 60.0 && $residual($subjectToWithholding) === 206.0,
    'E04 supplier and treasury postings remain separate; no claim about withholding maturity');
$dates = $db->query("SELECT document_date, registration_date, sdi_received_at FROM documents WHERE id=$subjectToWithholding")->fetch();
$postingDate = $db->query("SELECT entry_date FROM journal_entries WHERE id=$entry")->fetchColumn();
$assert($dates === ['document_date' => '2037-09-30', 'registration_date' => '2037-10-05', 'sdi_received_at' => '2037-10-02 09:00:00']
    && $postingDate === '2037-10-05', 'E02 original dates not overwritten by posting; technical default, not a detraction rule');

$tooEarly = $purchase('E02/37', 100, 22, 0);
$db->exec("UPDATE documents SET registration_date='2037-09-30' WHERE id=$tooEarly");
$db->exec("INSERT INTO document_vat_summaries (organization_id,document_id,line_number,vat_code,vat_rate,taxable_amount,vat_amount,deductible_percent,source_type)
    VALUES ($mixedOrg,$tooEarly,1,'E02',22,100,22,100,'MANUAL')");
$september = $calculateMonth(9);
$guard = new VatReceiptGuard($db, $mixedOrg);
$blockedReceipt = false;
try { $fixturesVat->updateSettlementStatus($september, 'SUBMITTED'); }
catch (InvalidArgumentException $exception) { $blockedReceipt = $exception->getMessage() === VatReceiptGuard::WARNING; }
$assert($blockedReceipt && $guard->hasPrematureDeduction(2037, 9, 9)
    && $readSettlement($september)['status'] === 'CALCULATED'
    && $db->query("SELECT registration_date FROM documents WHERE id=$tooEarly")->fetchColumn() === '2037-09-30',
    'E02 the 22 with known receipt in October cannot be finalised in September; no date is silently moved');

$ledger = new PartyLedgerService($db,$mixedOrg);
$lockedEntry = $add('journal_entries', ['organization_id'=>$mixedOrg,'protocol_number'=>'E03-LOCKED','entry_date'=>'2037-11-15',
    'competence_date'=>'2037-11-15','entry_type'=>'MANUAL','description'=>'Test','counterparty'=>'Fornitore sintetico',
    'status'=>'POSTED','is_finalized'=>1,'total_debit'=>122,'total_credit'=>122]);
$lockedLine = $add('journal_entry_lines', ['organization_id'=>$mixedOrg,'journal_entry_id'=>$lockedEntry,'line_number'=>1,'account_id'=>$payable,
    'credit'=>122,'debit'=>0,'description'=>'Storico da attribuire']);
$ledger->synchronize();
$totals = $ledger->integrity('SUPPLIER');
$manualDenied = false;
try { $ledger->assignLine('SUPPLIER', $lockedLine, $supplier); }
catch (InvalidArgumentException) { $manualDenied = true; }
$assert($manualDenied && $totals['unassigned_credit'] === 122.0 && !$totals['is_balanced']
    && $totals['assigned_credit'] + $totals['unassigned_credit'] === $totals['total_credit']
    && $db->query("SELECT supplier_id FROM journal_entry_lines WHERE id=$lockedLine")->fetchColumn() === null,
    'E03 a definitive line stays unassigned; assigned plus unassigned exactly matches the control account');
