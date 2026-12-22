<?php

declare(strict_types=1);

namespace Luna\Service;

use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class VatService
{
    private const REGISTERS = ['SALES', 'PURCHASES', 'CORRISPETTIVI'];

    public function __construct(private readonly PDO $db, private readonly int $organizationId, private readonly int $userId)
    {
    }

    public function syncDocuments(): int
    {
        $statement = $this->db->prepare(
            "SELECT id FROM documents
             WHERE organization_id = ?
               AND document_type IN ('SALES_INVOICE','PURCHASE_INVOICE','CREDIT_NOTE')
               AND status IN ('ISSUED','RECEIVED','PARTIALLY_PAID','PAID','OVERDUE')
             ORDER BY document_date, id"
        );
        $statement->execute([$this->organizationId]);
        $count = 0;
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $documentId) {
            $count += $this->syncDocument((int) $documentId);
        }
        return $count;
    }

    public function syncDocument(int $documentId): int
    {
        $ownsTransaction = !$this->db->inTransaction();
        if ($ownsTransaction) {
            $this->db->beginTransaction();
        }
        try {
            $statement = $this->db->prepare(
                "SELECT id, document_type, number, document_date, registration_date, counterparty_name, counterparty_type,
                        fatturapa_type, vat_collectability
                 FROM documents WHERE id = ? AND organization_id = ? FOR UPDATE"
            );
            $statement->execute([$documentId, $this->organizationId]);
            $document = $statement->fetch();
            if (!$document || !in_array($document['document_type'], ['SALES_INVOICE', 'PURCHASE_INVOICE', 'CREDIT_NOTE'], true)) {
                if ($ownsTransaction) {
                    $this->db->commit();
                }
                return 0;
            }

            $registrationDate = (string) ($document['registration_date'] ?: $document['document_date']);
            $date = new DateTimeImmutable($registrationDate);
            $this->assertPeriodOpen((int) $date->format('Y'), (int) $date->format('n'));
            $isCreditNote = $this->isCreditNote($document);
            $register = $this->isPurchaseDocument($document) ? 'PURCHASES' : 'SALES';
            $registerId = $this->defaultRegisterId($register);
            $protocolStatement = $this->db->prepare('SELECT MIN(NULLIF(protocol_number, \'\')) FROM vat_movements WHERE organization_id = ? AND document_id = ?');
            $protocolStatement->execute([$this->organizationId, $documentId]);
            $protocol = (string) ($protocolStatement->fetchColumn() ?: '');
            if ($protocol === '' || $protocol === (string) $document['number']) {
                $protocol = $this->nextVatProtocol($register, $registrationDate);
            }
            $this->ensureDocumentVatSummary($documentId);
            $statement = $this->db->prepare(
                "SELECT vat_code,
                        COALESCE(vat_nature, '') AS vat_nature, vat_rate, COALESCE(deductible_percent, 100) AS deductible_percent,
                        COALESCE(purchase_classification, 'ORDINARY') AS purchase_classification,
                        MAX(COALESCE(vat_description, '')) AS vat_description,
                        MAX(COALESCE(vat_legal_reference, '')) AS vat_legal_reference,
                        MAX(COALESCE(vat_reverse_charge, 0)) AS vat_reverse_charge,
                        MAX(COALESCE(vat_split_payment, 0)) AS vat_split_payment,
                        MAX(COALESCE(vat_fatturapa_type, '')) AS vat_fatturapa_type,
                        SUM(taxable_amount) AS taxable_amount, SUM(vat_amount) AS vat_amount
                 FROM document_vat_summaries WHERE document_id = ? AND organization_id = ?
                 GROUP BY vat_code,
                          COALESCE(vat_nature, ''), vat_rate, COALESCE(deductible_percent, 100), COALESCE(purchase_classification, 'ORDINARY')"
            );
            $statement->execute([$documentId, $this->organizationId]);
            $groups = $statement->fetchAll();

            $cashEvents = $this->db->prepare(
                'SELECT COUNT(*) FROM vat_cash_events e JOIN vat_movements m ON m.id = e.vat_movement_id
                 WHERE m.organization_id = ? AND m.document_id = ?'
            );
            $cashEvents->execute([$this->organizationId, $documentId]);
            if ((int) $cashEvents->fetchColumn() > 0) {
                throw new RuntimeException('Il documento ha già eventi IVA per cassa: stornare prima i pagamenti collegati.');
            }
            $this->db->prepare('DELETE FROM vat_movements WHERE organization_id = ? AND document_id = ?')
                ->execute([$this->organizationId, $documentId]);
            $insert = $this->db->prepare(
                'INSERT INTO vat_movements
                 (organization_id, document_id, source_type, document_fiscal_type, register_type, vat_register_id, operation_type, collectability,
                   movement_date, tax_point_date, protocol_number, document_reference, document_reference_date, counterparty_name, description, vat_code,
                  vat_rate, vat_nature, vat_description, vat_legal_reference,
                  taxable_amount, vat_amount, vat_due_amount, deductible_vat, deductibility_percent, purchase_classification, pro_rata_amount,
                  period_year, period_month, created_by, created_at, updated_at)
                  VALUES (?, ?, \'DOCUMENT\', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())'
            );
            $proRata = $this->proRataPercent();
            foreach ($groups as $group) {
                $metadata = $this->vatMetadata(
                    (string) ($group['vat_code'] ?: 'N/D'),
                    (float) $group['vat_rate'],
                    (string) $group['vat_nature'],
                );
                if ((string) $group['vat_description'] !== '') $metadata['description'] = (string) $group['vat_description'];
                if ((string) $group['vat_legal_reference'] !== '') $metadata['legal_reference'] = (string) $group['vat_legal_reference'];
                // I gestionali e gli XML FatturaPA espongono normalmente TD04/TD08 con importi positivi.
                // Il verso contabile viene determinato dal tipo documento, non dal segno degli importi.
                $taxable = round($isCreditNote ? abs((float) $group['taxable_amount']) : (float) $group['taxable_amount'], 2);
                $vat = round($isCreditNote ? abs((float) $group['vat_amount']) : (float) $group['vat_amount'], 2);
                $operation = !empty($group['vat_reverse_charge'])
                    ? 'REVERSE_CHARGE'
                    : $this->operationType($metadata['nature'], (string) ($document['vat_collectability'] ?? ''));
                $collectability = $this->collectability((string) ($document['vat_collectability'] ?? ''), $operation);
                if (!empty($group['vat_split_payment'])) $collectability = 'SPLIT';
                if ($this->cashVatEnabled() && $collectability === 'IMMEDIATE') {
                    $collectability = 'CASH';
                    $operation = 'CASH';
                }
                $lineDeductibility = min(100, max(0, (float) ($group['deductible_percent'] ?? 100)));
                $effectiveDeductibility = $register === 'PURCHASES' ? round($lineDeductibility * $proRata / 100, 4) : 0.0;
                $deductible = $register === 'PURCHASES' ? round($vat * $effectiveDeductibility / 100, 2) : 0.0;
                $proRataAmount = $register === 'PURCHASES' ? round($vat - $deductible, 2) : 0.0;
                $vatDue = match (true) {
                    $collectability === 'SPLIT' || in_array($collectability, ['CASH', 'DEFERRED'], true) => 0.0,
                    $register === 'PURCHASES' && $operation !== 'REVERSE_CHARGE' => 0.0,
                    default => $vat,
                };
                $insert->execute([
                    $this->organizationId, $documentId,
                    strtoupper((string) ($group['vat_fatturapa_type'] ?: $document['fatturapa_type'] ?: ($isCreditNote ? 'TD04' : 'TD01'))),
                    $register, $registerId, $operation, $collectability,
                    $registrationDate, in_array($collectability, ['IMMEDIATE', 'SPLIT'], true) ? $document['document_date'] : null,
                    $protocol, $document['number'], $document['document_date'], $document['counterparty_name'], $isCreditNote
                        ? ($register === 'PURCHASES' ? 'Nota di credito fornitore' : 'Nota di credito cliente')
                        : $this->documentDescription((string) $document['document_type']),
                    $metadata['code'], $metadata['rate'], $metadata['nature'], $metadata['description'], $metadata['legal_reference'],
                    $taxable, $vat,
                    $vatDue, $deductible, $effectiveDeductibility, $group['purchase_classification'], $proRataAmount,
                    (int) $date->format('Y'), (int) $date->format('n'), $this->userId,
                ]);
            }
            $this->invalidateCalculatedPeriods((int) $date->format('Y'), (int) $date->format('n'));
            if ($ownsTransaction) {
                $this->db->commit();
            }
            return count($groups);
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    private function ensureDocumentVatSummary(int $documentId): void
    {
        $existing = $this->db->prepare('SELECT COUNT(*) FROM document_vat_summaries WHERE organization_id = ? AND document_id = ?');
        $existing->execute([$this->organizationId, $documentId]);
        if ((int) $existing->fetchColumn() > 0) return;

        $groups = $this->db->prepare(
            "SELECT COALESCE(NULLIF(vat_code, ''), NULLIF(vat_nature, ''), CONCAT(REPLACE(FORMAT(vat_rate, 2), '.00', ''), '%')) AS vat_code,
                    vat_rate, COALESCE(vat_nature, '') AS vat_nature,
                    MAX(COALESCE(vat_description, '')) AS vat_description,
                    MAX(COALESCE(vat_legal_reference, '')) AS vat_legal_reference,
                    MAX(COALESCE(vat_reverse_charge, 0)) AS vat_reverse_charge,
                    MAX(COALESCE(vat_split_payment, 0)) AS vat_split_payment,
                    MAX(COALESCE(vat_fatturapa_type, '')) AS vat_fatturapa_type,
                    COALESCE(deductible_percent, 100) AS deductible_percent,
                    COALESCE(purchase_classification, 'ORDINARY') AS purchase_classification,
                    ABS(SUM(taxable_amount)) AS taxable_amount, ABS(SUM(vat_amount)) AS vat_amount
             FROM document_lines WHERE document_id = ? AND organization_id = ?
             GROUP BY COALESCE(NULLIF(vat_code, ''), NULLIF(vat_nature, ''), CONCAT(REPLACE(FORMAT(vat_rate, 2), '.00', ''), '%')),
                      vat_rate, COALESCE(vat_nature, ''), COALESCE(deductible_percent, 100),
                      COALESCE(purchase_classification, 'ORDINARY')
             HAVING ABS(SUM(taxable_amount)) > 0.005 OR ABS(SUM(vat_amount)) > 0.005
             ORDER BY vat_rate DESC, vat_code"
        );
        $groups->execute([$documentId, $this->organizationId]);
        $insert = $this->db->prepare(
            'INSERT INTO document_vat_summaries
             (organization_id, document_id, line_number, vat_code, vat_rate, vat_nature, vat_description,
              vat_legal_reference, vat_reverse_charge, vat_split_payment, vat_fatturapa_type,
              deductible_percent, purchase_classification, taxable_amount, vat_amount, source_type,
              created_by, updated_by, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'GENERATED\', ?, ?, NOW(), NOW())'
        );
        foreach ($groups->fetchAll() as $index => $group) {
            $insert->execute([
                $this->organizationId, $documentId, $index + 1, $group['vat_code'], $group['vat_rate'],
                $group['vat_nature'] ?: null, $group['vat_description'] ?: null, $group['vat_legal_reference'] ?: null,
                (int) $group['vat_reverse_charge'], (int) $group['vat_split_payment'], $group['vat_fatturapa_type'] ?: null,
                $group['deductible_percent'], $group['purchase_classification'], $group['taxable_amount'], $group['vat_amount'],
                $this->userId ?: null, $this->userId ?: null,
            ]);
        }
    }

    public function saveManual(array $data): int
    {
        return $this->save($data, false);
    }

    public function saveImported(array $data): int
    {
        return $this->save($data, true);
    }

    private function save(array $data, bool $allowClosedPeriod): int
    {
        $register = strtoupper((string) ($data['register_type'] ?? ''));
        $operation = strtoupper((string) ($data['operation_type'] ?? 'DOMESTIC'));
        $collectability = strtoupper((string) ($data['collectability'] ?? 'IMMEDIATE'));
        $purchaseClassification = strtoupper((string) ($data['purchase_classification'] ?? 'ORDINARY'));
        $date = $this->isoDate($data['movement_date'] ?? date('Y-m-d'));
        $documentReference = trim((string) ($data['document_reference'] ?? ''));
        $documentFiscalType = strtoupper(trim((string) ($data['document_fiscal_type'] ?? ''))) ?: 'TD01';
        if (!preg_match('/^TD[0-9]{2}$/', $documentFiscalType)) {
            throw new InvalidArgumentException('Tipo documento fiscale non valido.');
        }
        $documentDate = !empty($data['document_reference_date']) ? $this->isoDate($data['document_reference_date'])->format('Y-m-d') : null;
        if (strlen($documentReference) > 100) { throw new InvalidArgumentException('Numero documento troppo lungo.'); }
        $taxable = $this->decimal($data['taxable_amount'] ?? 0);
        $vat = $this->decimal($data['vat_amount'] ?? 0);
        $deductibleInput = trim((string) ($data['deductible_vat'] ?? ''));
        $deductibility = min(100, max(0, $this->decimal($data['deductibility_percent'] ?? $this->proRataPercent())));
        $deductible = $register === 'PURCHASES'
            ? ($deductibleInput === '' ? round($vat * $deductibility / 100, 2) : $this->decimal($deductibleInput))
            : 0.0;
        if (in_array($documentFiscalType, ['TD04', 'TD08'], true)) {
            $taxable = abs($taxable);
            $vat = abs($vat);
            $deductible = abs($deductible);
        }
        $operations = ['DOMESTIC','REVERSE_CHARGE','SELF_INVOICE','SPLIT_PAYMENT','CASH','INTRA_EU','EXTRA_EU','MARGIN','EXEMPT','NON_TAXABLE','ADJUSTMENT'];
        if (!in_array($register, self::REGISTERS, true) || !in_array($operation, $operations, true)
            || !in_array($collectability, ['IMMEDIATE','DEFERRED','SPLIT','CASH'], true)
            || !in_array($purchaseClassification, ['ORDINARY','DEPRECIABLE_ASSET','NON_DEPRECIABLE_ASSET','LEASING','RESALE'], true)
            || trim((string) ($data['vat_code'] ?? '')) === '') {
            throw new InvalidArgumentException('Registro e codice IVA sono obbligatori.');
        }
        $registerId = !empty($data['vat_register_id']) ? (int) $data['vat_register_id'] : $this->defaultRegisterId($register);
        $vatDue = $this->decimal($data['vat_due_amount'] ?? match (true) {
            $collectability === 'SPLIT' || in_array($collectability, ['CASH', 'DEFERRED'], true) => 0,
            $register === 'PURCHASES' && $operation !== 'REVERSE_CHARGE' => 0,
            default => $vat,
        });
        if (in_array($documentFiscalType, ['TD04', 'TD08'], true)) {
            $vatDue = abs($vatDue);
        }
        if (!$allowClosedPeriod && $taxable == 0.0 && $vat == 0.0) {
            throw new InvalidArgumentException('Il movimento IVA non può avere imponibile e imposta entrambi a zero.');
        }
        if (abs($deductible) > abs($vat) + .005) {
            throw new InvalidArgumentException('L’IVA detraibile non può superare l’IVA del movimento.');
        }
        if ($deductible != 0.0 && $vat != 0.0 && ($deductible < 0) !== ($vat < 0)) {
            throw new InvalidArgumentException('IVA e IVA detraibile devono avere lo stesso segno.');
        }
        if (!$allowClosedPeriod) {
            $this->assertPeriodOpen((int) $date->format('Y'), (int) $date->format('n'));
        }
        $metadata = $this->vatMetadata(
            trim((string) $data['vat_code']),
            isset($data['vat_rate']) && trim((string) $data['vat_rate']) !== '' ? $this->decimal($data['vat_rate']) : null,
            (string) ($data['vat_nature'] ?? ''),
        );
        $ownsTransaction = !$this->db->inTransaction();
        if ($ownsTransaction) {
            $this->db->beginTransaction();
        }
        try {
            $statement = $this->db->prepare(
                'INSERT INTO vat_movements
                 (organization_id, document_id, source_type, document_fiscal_type, register_type, vat_register_id, operation_type, collectability,
                  movement_date, tax_point_date, protocol_number, counterparty_name, description, vat_code,
                  vat_rate, vat_nature, vat_description, vat_legal_reference,
                  taxable_amount, vat_amount, vat_due_amount, deductible_vat, deductibility_percent, purchase_classification, pro_rata_amount,
                  period_year, period_month, created_by, created_at, updated_at)
                 VALUES (?, NULL, \'MANUAL\', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())'
            );
            $statement->execute([
                $this->organizationId, $documentFiscalType, $register, $registerId, $operation, $collectability, $date->format('Y-m-d'),
                in_array($collectability, ['IMMEDIATE', 'SPLIT'], true) ? $date->format('Y-m-d') : null,
                $this->nullValue($data['protocol_number'] ?? null),
                $this->nullValue($data['counterparty_name'] ?? null), $this->nullValue($data['description'] ?? null),
                $metadata['code'], $metadata['rate'], $metadata['nature'], $metadata['description'], $metadata['legal_reference'],
                round($taxable, 2), round($vat, 2), round($vatDue, 2), round($deductible, 2),
                $deductibility, $register === 'PURCHASES' ? $purchaseClassification : 'ORDINARY', round($register === 'PURCHASES' ? $vat - $deductible : 0, 2),
                (int) $date->format('Y'), (int) $date->format('n'), $this->userId,
            ]);
            $movementId = (int) $this->db->lastInsertId();
            $this->db->prepare('UPDATE vat_movements SET document_reference = ?, document_reference_date = ? WHERE id = ? AND organization_id = ?')
                ->execute([$documentReference ?: null, $documentDate, $movementId, $this->organizationId]);
            $this->invalidateCalculatedPeriods((int) $date->format('Y'), (int) $date->format('n'));
            if ($ownsTransaction) {
                $this->db->commit();
            }
            return $movementId;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    public function deleteManual(int $movementId): bool
    {
        $statement = $this->db->prepare(
            "SELECT period_year, period_month FROM vat_movements
             WHERE id = ? AND organization_id = ? AND source_type = 'MANUAL' AND document_id IS NULL"
        );
        $statement->execute([$movementId, $this->organizationId]);
        $movement = $statement->fetch();
        if (!$movement) {
            return false;
        }
        $this->assertPeriodOpen((int) $movement['period_year'], (int) $movement['period_month']);
        $delete = $this->db->prepare('DELETE FROM vat_movements WHERE id = ? AND organization_id = ?');
        $delete->execute([$movementId, $this->organizationId]);
        $this->invalidateCalculatedPeriods((int) $movement['period_year'], (int) $movement['period_month']);
        return $delete->rowCount() > 0;
    }

    public function calculateSettlement(array $data): int
    {
        $periodType = strtoupper((string) ($data['period_type'] ?? 'MONTHLY'));
        $year = (int) ($data['period_year'] ?? date('Y'));
        $period = (int) ($data['period_number'] ?? date('n'));
        if (!in_array($periodType, ['MONTHLY', 'QUARTERLY'], true)
            || $year < 2000 || $year > 2200
            || ($periodType === 'MONTHLY' && ($period < 1 || $period > 12))
            || ($periodType === 'QUARTERLY' && ($period < 1 || $period > 4))) {
            throw new InvalidArgumentException('Periodo di liquidazione non valido.');
        }
        [$monthFrom, $monthTo] = $periodType === 'MONTHLY'
            ? [$period, $period]
            : [(($period - 1) * 3) + 1, $period * 3];

        $settings = $this->db->prepare('SELECT vat_periodicity FROM accounting_settings WHERE organization_id = ?');
        $settings->execute([$this->organizationId]);
        $configuredType = (string) ($settings->fetchColumn() ?: 'MONTHLY');
        if ($configuredType !== $periodType) {
            throw new InvalidArgumentException('La liquidazione non rispetta la periodicitÃ  IVA configurata.');
        }

        $existing = $this->db->prepare(
            'SELECT id, status FROM vat_settlements
             WHERE organization_id = ? AND period_type = ? AND period_year = ? AND period_number = ?'
        );
        $existing->execute([$this->organizationId, $periodType, $year, $period]);
        $settlement = $existing->fetch();
        if ($settlement && in_array($settlement['status'], ['SUBMITTED', 'PAID'], true)) {
            throw new RuntimeException('La liquidazione è definitiva e non può essere ricalcolata.');
        }

        // Prima di calcolare riallinea i documenti del periodo: in questo modo anche le note di credito
        // FatturaPA TD04/TD08, comprese quelle ricevute, entrano sempre con il segno corretto.
        $this->syncDocumentsForPeriod($year, $monthFrom, $monthTo);

        // Corregge in modo idempotente le note di credito prodotte dalle prime versioni
        // dell'estrattore DATEV, che azzeravano erroneamente l'IVA detraibile negativa.
        $this->repairImportedCreditNotes($year, $monthFrom, $monthTo);

        // Conserva il calcolo precedente come anteprima; la precedenza tecnica
        // per mese/registro non dimostra né completezza né duplicazione (L24).
        $reconciliation = $this->sourceReconciliation($year, $monthFrom, $monthTo);

        $summary = $this->db->prepare(
            "SELECT
                COALESCE(SUM(vat_debit), 0) AS vat_debit,
                COALESCE(SUM(vat_credit), 0) AS vat_credit
             FROM (
                SELECT vat_due_amount * CASE WHEN document_fiscal_type IN ('TD04','TD08') THEN -1 ELSE 1 END AS vat_debit,
                       CASE WHEN register_type = 'PURCHASES' AND collectability NOT IN ('CASH','DEFERRED')
                            THEN deductible_vat * CASE WHEN document_fiscal_type IN ('TD04','TD08') THEN -1 ELSE 1 END ELSE 0 END AS vat_credit
                FROM vat_movements m
                WHERE organization_id = ? AND period_year = ? AND period_month BETWEEN ? AND ? AND lipe_excluded = 0
                  AND NOT (m.source_type = 'DOCUMENT' AND EXISTS (
                      SELECT 1 FROM vat_movements authoritative
                      WHERE authoritative.organization_id = m.organization_id
                        AND authoritative.period_year = m.period_year
                        AND authoritative.period_month = m.period_month
                        AND authoritative.register_type = m.register_type
                        AND authoritative.source_type = 'DATEV_PDF'
                  ))
                UNION ALL
                SELECT e.recognized_vat_due AS vat_debit, e.recognized_vat_credit AS vat_credit
                FROM vat_cash_events e
                JOIN vat_movements cash_m ON cash_m.id = e.vat_movement_id
                WHERE e.organization_id = ? AND YEAR(e.recognition_date) = ? AND MONTH(e.recognition_date) BETWEEN ? AND ?
                  AND NOT (cash_m.source_type = 'DOCUMENT' AND EXISTS (
                      SELECT 1 FROM vat_movements authoritative
                      WHERE authoritative.organization_id = cash_m.organization_id
                        AND authoritative.period_year = YEAR(e.recognition_date)
                        AND authoritative.period_month = MONTH(e.recognition_date)
                        AND authoritative.register_type = cash_m.register_type
                        AND authoritative.source_type = 'DATEV_PDF'
                  ))
                UNION ALL
                SELECT vat_debit_delta AS vat_debit, vat_credit_delta AS vat_credit
                FROM vat_adjustments
                WHERE organization_id = ? AND fiscal_year = ? AND period_month BETWEEN ? AND ?
                  AND status IN ('APPROVED','POSTED')
             ) totals"
        );
        $summary->execute([
            $this->organizationId, $year, $monthFrom, $monthTo,
            $this->organizationId, $year, $monthFrom, $monthTo,
            $this->organizationId, $year, $monthFrom, $monthTo,
        ]);
        $totals = $summary->fetch();
        $vatDebit = round((float) $totals['vat_debit'], 2);
        $vatCredit = round((float) $totals['vat_credit'], 2);
        $creditInput = trim((string) ($data['previous_credit'] ?? ''));
        $creditSource = null;
        $creditMode = $creditInput === '' ? 'AUTO' : 'MANUAL';
        if ($creditMode === 'AUTO') {
            $creditSource = $this->previousSettlementCredit($periodType, $year, $period);
            $previousCredit = $creditSource['credit'] ?? 0.0;
        } else {
            $previousCredit = round(max(0, $this->decimal($creditInput)), 2);
        }
        $interest = round(max(0, $this->decimal($data['interest_amount'] ?? 0)), 2);
        $balance = round($vatDebit - $vatCredit - $previousCredit + $interest, 2);

        $ownsTransaction = !$this->db->inTransaction();
        if ($ownsTransaction) {
            $this->db->beginTransaction();
        }
        try {
            $upsert = $this->db->prepare(
                "INSERT INTO vat_settlements
                 (organization_id, period_type, period_year, period_number, vat_debit, vat_credit,
                  previous_credit, previous_credit_mode, previous_credit_source_settlement_id, interest_amount, balance, status, payment_due_date, notes,
                  source_reconciliation_mode, excluded_document_rows, excluded_document_vat_debit,
                  excluded_document_vat_credit, excluded_document_purchase_vat,
                  created_by, updated_by, calculated_at, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'CALCULATED', ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), NOW())
                 ON DUPLICATE KEY UPDATE vat_debit = VALUES(vat_debit), vat_credit = VALUES(vat_credit),
                  previous_credit = VALUES(previous_credit), previous_credit_mode = VALUES(previous_credit_mode),
                  previous_credit_source_settlement_id = VALUES(previous_credit_source_settlement_id), interest_amount = VALUES(interest_amount),
                  balance = VALUES(balance), status = 'CALCULATED', payment_due_date = VALUES(payment_due_date),
                  notes = VALUES(notes), source_reconciliation_mode = VALUES(source_reconciliation_mode),
                  excluded_document_rows = VALUES(excluded_document_rows),
                  excluded_document_vat_debit = VALUES(excluded_document_vat_debit),
                  excluded_document_vat_credit = VALUES(excluded_document_vat_credit),
                  excluded_document_purchase_vat = VALUES(excluded_document_purchase_vat),
                  updated_by = VALUES(updated_by), calculated_at = NOW(), updated_at = NOW()"
            );
            $upsert->execute([
                $this->organizationId, $periodType, $year, $period, $vatDebit, $vatCredit, $previousCredit,
                $creditMode, $creditSource['id'] ?? null, $interest, $balance, $this->nullValue($data['payment_due_date'] ?? null),
                $this->nullValue($data['notes'] ?? null), $reconciliation['mode'], $reconciliation['rows'],
                $reconciliation['vat_debit'], $reconciliation['vat_credit'], $reconciliation['purchase_vat'],
                $this->userId, $this->userId,
            ]);
            if ($settlement) {
                $settlementId = (int) $settlement['id'];
            } else {
                $settlementId = (int) $this->db->lastInsertId();
            }
            $this->db->prepare('DELETE FROM vat_settlement_details WHERE settlement_id = ? AND organization_id = ?')
                ->execute([$settlementId, $this->organizationId]);
            $details = $this->db->prepare(
                "SELECT register_type, vat_code, vat_rate, vat_nature, vat_description, vat_legal_reference, purchase_classification,
                        SUM(taxable_amount) AS taxable_amount,
                        SUM(vat_amount) AS vat_amount, SUM(vat_due_amount) AS vat_due_amount,
                        SUM(deductible_vat) AS deductible_vat, SUM(non_deductible_vat) AS non_deductible_vat,
                        SUM(suspended_vat) AS suspended_vat
                 FROM (
                    SELECT register_type, COALESCE(vat_code, 'N/D') AS vat_code, vat_rate, vat_nature,
                           vat_description, vat_legal_reference, purchase_classification,
                           taxable_amount * CASE WHEN document_fiscal_type IN ('TD04','TD08') THEN -1 ELSE 1 END AS taxable_amount,
                           vat_amount * CASE WHEN document_fiscal_type IN ('TD04','TD08') THEN -1 ELSE 1 END AS vat_amount,
                           vat_due_amount * CASE WHEN document_fiscal_type IN ('TD04','TD08') THEN -1 ELSE 1 END AS vat_due_amount,
                           CASE WHEN register_type = 'PURCHASES' AND collectability NOT IN ('CASH','DEFERRED')
                                THEN deductible_vat * CASE WHEN document_fiscal_type IN ('TD04','TD08') THEN -1 ELSE 1 END ELSE 0 END AS deductible_vat,
                           CASE WHEN register_type = 'PURCHASES' AND collectability NOT IN ('CASH','DEFERRED')
                                THEN (vat_amount - deductible_vat) * CASE WHEN document_fiscal_type IN ('TD04','TD08') THEN -1 ELSE 1 END ELSE 0 END AS non_deductible_vat,
                           CASE WHEN collectability IN ('CASH','DEFERRED')
                                THEN vat_amount * CASE WHEN document_fiscal_type IN ('TD04','TD08') THEN -1 ELSE 1 END ELSE 0 END AS suspended_vat
                    FROM vat_movements m
                    WHERE organization_id = ? AND period_year = ? AND period_month BETWEEN ? AND ? AND lipe_excluded = 0
                      AND NOT (m.source_type = 'DOCUMENT' AND EXISTS (
                          SELECT 1 FROM vat_movements authoritative
                          WHERE authoritative.organization_id = m.organization_id
                            AND authoritative.period_year = m.period_year
                            AND authoritative.period_month = m.period_month
                            AND authoritative.register_type = m.register_type
                            AND authoritative.source_type = 'DATEV_PDF'
                      ))
                    UNION ALL
                    SELECT m.register_type, COALESCE(m.vat_code, 'N/D'), m.vat_rate, m.vat_nature,
                           m.vat_description, m.vat_legal_reference, m.purchase_classification, e.recognized_taxable,
                           e.recognized_vat_due + e.recognized_vat_credit, e.recognized_vat_due,
                           e.recognized_vat_credit, 0, 0
                    FROM vat_cash_events e JOIN vat_movements m ON m.id = e.vat_movement_id
                    WHERE e.organization_id = ? AND YEAR(e.recognition_date) = ? AND MONTH(e.recognition_date) BETWEEN ? AND ?
                      AND NOT (m.source_type = 'DOCUMENT' AND EXISTS (
                          SELECT 1 FROM vat_movements authoritative
                          WHERE authoritative.organization_id = m.organization_id
                            AND authoritative.period_year = YEAR(e.recognition_date)
                            AND authoritative.period_month = MONTH(e.recognition_date)
                            AND authoritative.register_type = m.register_type
                            AND authoritative.source_type = 'DATEV_PDF'
                      ))
                 ) detail_rows
                 GROUP BY register_type, vat_code, vat_rate, vat_nature, vat_description, vat_legal_reference, purchase_classification"
            );
            $details->execute([
                $this->organizationId, $year, $monthFrom, $monthTo,
                $this->organizationId, $year, $monthFrom, $monthTo,
            ]);
            $insert = $this->db->prepare(
                'INSERT INTO vat_settlement_details
                 (organization_id, settlement_id, register_type, vat_code, vat_rate, vat_nature,
                  vat_description, vat_legal_reference, purchase_classification, taxable_amount, vat_amount, vat_due_amount,
                  deductible_vat, non_deductible_vat, suspended_vat, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
            );
            foreach ($details->fetchAll() as $detail) {
                $insert->execute([
                    $this->organizationId, $settlementId, $detail['register_type'], $detail['vat_code'],
                    $detail['vat_rate'], $detail['vat_nature'], $detail['vat_description'], $detail['vat_legal_reference'], $detail['purchase_classification'],
                    $detail['taxable_amount'], $detail['vat_amount'], $detail['vat_due_amount'],
                    $detail['deductible_vat'], $detail['non_deductible_vat'], $detail['suspended_vat'],
                ]);
            }
            if ($ownsTransaction) {
                $this->db->commit();
            }
            return $settlementId;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    public function updateSettlementStatus(int $settlementId, string $status, ?string $paymentDate = null, ?string $paymentReference = null): void
    {
        $status = strtoupper($status);
        if (!in_array($status, ['CALCULATED', 'SUBMITTED', 'PAID'], true)) {
            throw new InvalidArgumentException('Stato liquidazione non valido.');
        }
        if ($status === 'PAID') {
            $this->isoDate($paymentDate ?: date('Y-m-d'));
            if (trim((string) $paymentReference) === '' || strlen((string) $paymentReference) > 190) {
                throw new InvalidArgumentException('Indicare il riferimento del versamento F24 (massimo 190 caratteri).');
            }
        }
        $ownTransaction = !$this->db->inTransaction();
        if ($ownTransaction) {
            $this->db->beginTransaction();
        }
        try {
            $this->writeSettlementStatus($settlementId, $status, $paymentDate, $paymentReference);
            if ($ownTransaction) {
                $this->db->commit();
            }
        } catch (Throwable $exception) {
            if ($ownTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    private function writeSettlementStatus(int $settlementId, string $status, ?string $paymentDate, ?string $paymentReference): void
    {
        $check = $this->db->prepare('SELECT status, period_type, period_year, period_number, source_reconciliation_mode
            FROM vat_settlements WHERE id = ? AND organization_id = ? FOR UPDATE');
        $check->execute([$settlementId, $this->organizationId]);
        $current = $check->fetch();
        if (!$current || $current['status'] === 'DRAFT') {
            throw new InvalidArgumentException('Liquidazione non trovata o non calcolata.');
        }
        if (in_array($status, ['SUBMITTED', 'PAID'], true) && !in_array($current['status'], ['SUBMITTED', 'PAID'], true)) {
            if ((new VatSourceOverlap($this->db, $this->organizationId))->settlementNeedsReview($current)) {
                throw new InvalidArgumentException(VatSourceOverlap::WARNING . ' La liquidazione non può diventare definitiva.');
            }
            if ((new VatReceiptGuard($this->db, $this->organizationId))->settlementNeedsReview($current)) {
                throw new InvalidArgumentException(VatReceiptGuard::WARNING);
            }
        }
        $statement = $this->db->prepare(
            "UPDATE vat_settlements SET status = ?, payment_date = ?, payment_reference = ?, updated_by = ?, updated_at = NOW()
             WHERE id = ? AND organization_id = ? AND status <> 'DRAFT'"
        );
        $statement->execute([$status, $status === 'PAID' ? ($paymentDate ?: date('Y-m-d')) : null,
            $status === 'PAID' ? trim((string) $paymentReference) : null, $this->userId, $settlementId, $this->organizationId]);
        if ($statement->rowCount() === 0) {
            throw new InvalidArgumentException('Liquidazione non trovata o non calcolata.');
        }
    }

    /** @return array{id:int,credit:float}|null */
    private function previousSettlementCredit(string $periodType, int $year, int $period): ?array
    {
        $previousYear = $year;
        $previousPeriod = $period - 1;
        if ($previousPeriod < 1) {
            $previousYear--;
            $previousPeriod = $periodType === 'MONTHLY' ? 12 : 4;
        }
        $statement = $this->db->prepare(
            "SELECT id, balance, status, period_type, period_year, period_number, source_reconciliation_mode FROM vat_settlements
             WHERE organization_id = ? AND period_type = ? AND period_year = ? AND period_number = ?
               AND status IN ('CALCULATED','SUBMITTED','PAID') LIMIT 1"
        );
        $statement->execute([$this->organizationId, $periodType, $previousYear, $previousPeriod]);
        $row = $statement->fetch();
        if (!$row) {
            return null;
        }
        $credit = round(max(0, -(float) $row['balance']), 2);
        if ($credit > 0 && $row['status'] === 'CALCULATED'
            && (new VatSourceOverlap($this->db, $this->organizationId))->settlementNeedsReview($row)) {
            throw new InvalidArgumentException(VatSourceOverlap::WARNING . ' Il credito provvisorio precedente non può essere riportato automaticamente.');
        }
        if ($credit > 0 && $row['status'] === 'CALCULATED'
            && (new VatReceiptGuard($this->db, $this->organizationId))->settlementNeedsReview($row)) {
            throw new InvalidArgumentException(VatReceiptGuard::WARNING . ' Il credito provvisorio precedente non può essere riportato automaticamente.');
        }
        return ['id' => (int) $row['id'], 'credit' => $credit];
    }

    public function invalidateForDate(string $date): void
    {
        $value = $this->isoDate($date);
        $this->invalidateCalculatedPeriods((int) $value->format('Y'), (int) $value->format('n'), true);
    }

    private function assertPeriodOpen(int $year, int $month, bool $locking = false): void
    {
        $date = sprintf('%04d-%02d-01', $year, $month);
        $suffix = $locking ? ' FOR UPDATE' : '';
        $lock = $this->db->prepare(
            "SELECT id FROM accounting_period_locks
             WHERE organization_id = ? AND scope IN ('VAT','ACCOUNTING') AND unlocked_at IS NULL
               AND ? BETWEEN starts_on AND ends_on ORDER BY id LIMIT 1{$suffix}"
        );
        $lock->execute([$this->organizationId, $date]);
        if ($lock->fetchColumn() !== false) {
            throw new RuntimeException('Il periodo IVA Ã¨ bloccato da una chiusura contabile o fiscale.');
        }
        $quarter = (int) ceil($month / 3);
        $statement = $this->db->prepare(
            "SELECT id FROM vat_settlements
             WHERE organization_id = ? AND period_year = ? AND status IN ('SUBMITTED','PAID')
               AND ((period_type = 'MONTHLY' AND period_number = ?)
                 OR (period_type = 'QUARTERLY' AND period_number = ?))
             ORDER BY id LIMIT 1{$suffix}"
        );
        $statement->execute([$this->organizationId, $year, $month, $quarter]);
        if ($statement->fetchColumn() !== false) {
            throw new RuntimeException('Il periodo IVA è definitivo: riapri la liquidazione prima di modificare i movimenti.');
        }
    }

    private function invalidateCalculatedPeriods(int $year, int $month, bool $requireOpen = false): void
    {
        $ownsTransaction = !$this->db->inTransaction();
        if ($ownsTransaction) {
            $this->db->beginTransaction();
        }
        try {
            if ($requireOpen) {
                $this->assertPeriodOpen($year, $month, true);
            }
            $this->invalidateLockedCalculatedPeriods($year, $month);
            if ($ownsTransaction) {
                $this->db->commit();
            }
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    private function invalidateLockedCalculatedPeriods(int $year, int $month): void
    {
        $quarter = (int) ceil($month / 3);
        $statement = $this->db->prepare(
            "SELECT id FROM vat_settlements
             WHERE organization_id = ? AND period_year = ? AND status = 'CALCULATED'
               AND ((period_type = 'MONTHLY' AND period_number = ?)
                 OR (period_type = 'QUARTERLY' AND period_number = ?))
             ORDER BY id FOR UPDATE"
        );
        $statement->execute([$this->organizationId, $year, $month, $quarter]);
        $ids = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
        if ($ids === []) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $update = $this->db->prepare(
            "UPDATE vat_settlements SET status = 'DRAFT', vat_debit = 0, vat_credit = 0,
             previous_credit = 0, previous_credit_mode = 'AUTO', previous_credit_source_settlement_id = NULL,
             interest_amount = 0, balance = 0, calculated_at = NULL, updated_at = NOW()
             WHERE organization_id = ? AND id IN ({$placeholders})"
        );
        $update->execute(array_merge([$this->organizationId], $ids));
        $delete = $this->db->prepare(
            "DELETE FROM vat_settlement_details WHERE organization_id = ? AND settlement_id IN ({$placeholders})"
        );
        $delete->execute(array_merge([$this->organizationId], $ids));
    }

    private function documentDescription(string $type): string
    {
        return match ($type) {
            'SALES_INVOICE' => 'Fattura di vendita',
            'PURCHASE_INVOICE' => 'Fattura di acquisto',
            'CREDIT_NOTE' => 'Nota di credito',
            default => 'Documento',
        };
    }

    private function nextVatProtocol(string $register, string $date): string
    {
        $year = (new DateTimeImmutable($date))->format('Y');
        $registerCode = match ($register) { 'PURCHASES' => 'ACQ', 'SALES' => 'VEN', default => 'COR' };
        $key = 'VAT-' . $registerCode . '-' . $year;
        $statement = $this->db->prepare('SELECT id, next_value FROM document_sequences WHERE organization_id = ? AND sequence_key = ? FOR UPDATE');
        $statement->execute([$this->organizationId, $key]);
        $sequence = $statement->fetch();
        if (!$sequence) {
            $this->db->prepare('INSERT INTO document_sequences (organization_id, sequence_key, prefix, next_value, padding, created_at, updated_at) VALUES (?, ?, ?, 2, 6, NOW(), NOW())')
                ->execute([$this->organizationId, $key, 'IVA-' . $registerCode . '-' . $year . '-']);
            $sequenceId = (int) $this->db->lastInsertId();
            $value = 1;
        } else {
            $sequenceId = (int) $sequence['id'];
            $value = (int) $sequence['next_value'];
        }
        $prefix = 'IVA-' . $registerCode . '-' . $year . '-';
        $exists = $this->db->prepare('SELECT 1 FROM vat_movements WHERE organization_id = ? AND protocol_number = ? LIMIT 1');
        do {
            $protocol = $prefix . str_pad((string) $value, 6, '0', STR_PAD_LEFT);
            $exists->execute([$this->organizationId, $protocol]);
            if (!$exists->fetchColumn()) break;
            $value++;
        } while (true);
        $this->db->prepare('UPDATE document_sequences SET next_value = GREATEST(next_value, ?), updated_at = NOW() WHERE id = ?')
            ->execute([$value + 1, $sequenceId]);
        return $protocol;
    }

    private function isCreditNote(array $document): bool
    {
        return (string) ($document['document_type'] ?? '') === 'CREDIT_NOTE'
            || in_array(strtoupper((string) ($document['fatturapa_type'] ?? '')), ['TD04', 'TD08'], true);
    }

    private function isPurchaseDocument(array $document): bool
    {
        return (string) ($document['document_type'] ?? '') === 'PURCHASE_INVOICE'
            || strtoupper((string) ($document['counterparty_type'] ?? '')) === 'SUPPLIER';
    }

    private function syncDocumentsForPeriod(int $year, int $monthFrom, int $monthTo): void
    {
        $statement = $this->db->prepare(
            "SELECT id FROM documents
             WHERE organization_id = ?
               AND document_type IN ('SALES_INVOICE','PURCHASE_INVOICE','CREDIT_NOTE')
               AND status IN ('ISSUED','RECEIVED','PARTIALLY_PAID','PAID','OVERDUE')
                AND YEAR(COALESCE(registration_date, document_date)) = ?
                AND MONTH(COALESCE(registration_date, document_date)) BETWEEN ? AND ?
              ORDER BY COALESCE(registration_date, document_date), id"
        );
        $statement->execute([$this->organizationId, $year, $monthFrom, $monthTo]);
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $documentId) {
            $this->syncDocument((int) $documentId);
        }
    }

    private function repairImportedCreditNotes(int $year, int $monthFrom, int $monthTo): void
    {
        $profiles = $this->db->prepare(
            "SELECT vat_code, MAX(deductibility_percent) AS deductibility_percent
             FROM vat_movements
             WHERE organization_id = ? AND period_year = ? AND period_month BETWEEN ? AND ?
               AND source_type = 'DATEV_PDF' AND register_type = 'PURCHASES' AND vat_amount > 0
             GROUP BY vat_code"
        );
        $profiles->execute([$this->organizationId, $year, $monthFrom, $monthTo]);
        $update = $this->db->prepare(
            "UPDATE vat_movements
             SET deductibility_percent = ?, deductible_vat = ROUND(vat_amount * ? / 100, 2),
                 pro_rata_amount = vat_amount - ROUND(vat_amount * ? / 100, 2), updated_at = NOW()
             WHERE organization_id = ? AND period_year = ? AND period_month BETWEEN ? AND ?
               AND source_type = 'DATEV_PDF' AND register_type = 'PURCHASES' AND vat_code = ?
               AND vat_amount < 0 AND deductible_vat = 0 AND deductibility_percent = 0"
        );
        foreach ($profiles->fetchAll() as $profile) {
            $percent = min(100, max(0, (float) $profile['deductibility_percent']));
            $update->execute([
                $percent, $percent, $percent, $this->organizationId, $year, $monthFrom, $monthTo,
                $profile['vat_code'],
            ]);
        }
    }

    /** @return array{mode:string,rows:int,vat_debit:float,vat_credit:float,purchase_vat:float} */
    private function sourceReconciliation(int $year, int $monthFrom, int $monthTo): array
    {
        $statement = $this->db->prepare(
            "SELECT COUNT(*) AS excluded_rows,
                    COALESCE(SUM(m.vat_due_amount * CASE WHEN m.document_fiscal_type IN ('TD04','TD08') THEN -1 ELSE 1 END), 0) AS vat_debit,
                    COALESCE(SUM(CASE WHEN m.register_type = 'PURCHASES'
                                      AND m.collectability NOT IN ('CASH','DEFERRED')
                                 THEN m.deductible_vat * CASE WHEN m.document_fiscal_type IN ('TD04','TD08') THEN -1 ELSE 1 END ELSE 0 END), 0) AS vat_credit,
                    COALESCE(SUM(CASE WHEN m.register_type = 'PURCHASES'
                                 THEN m.vat_amount * CASE WHEN m.document_fiscal_type IN ('TD04','TD08') THEN -1 ELSE 1 END ELSE 0 END), 0) AS purchase_vat
             FROM vat_movements m
             WHERE m.organization_id = ? AND m.period_year = ? AND m.period_month BETWEEN ? AND ?
               AND m.source_type = 'DOCUMENT' AND m.lipe_excluded = 0
               AND EXISTS (
                   SELECT 1 FROM vat_movements authoritative
                   WHERE authoritative.organization_id = m.organization_id
                     AND authoritative.period_year = m.period_year
                     AND authoritative.period_month = m.period_month
                     AND authoritative.register_type = m.register_type
                     AND authoritative.source_type = 'DATEV_PDF'
               )"
        );
        $statement->execute([$this->organizationId, $year, $monthFrom, $monthTo]);
        $row = $statement->fetch() ?: [];
        $count = (int) ($row['excluded_rows'] ?? 0);
        $overlap = $count > 0 || (new VatSourceOverlap($this->db, $this->organizationId))->periods($year, $monthFrom, $monthTo) !== [];
        return [
            'mode' => $overlap ? 'DATEV_PRIORITY' : 'STANDARD',
            'rows' => $count,
            'vat_debit' => round((float) ($row['vat_debit'] ?? 0), 2),
            'vat_credit' => round((float) ($row['vat_credit'] ?? 0), 2),
            'purchase_vat' => round((float) ($row['purchase_vat'] ?? 0), 2),
        ];
    }

    private function defaultRegisterId(string $type): ?int
    {
        $statement = $this->db->prepare(
            'SELECT id FROM vat_registers WHERE organization_id = ? AND register_type = ? AND active = 1
             ORDER BY is_default DESC, id LIMIT 1'
        );
        $statement->execute([$this->organizationId, $type]);
        return ($id = $statement->fetchColumn()) ? (int) $id : null;
    }

    private function proRataPercent(): float
    {
        $statement = $this->db->prepare('SELECT pro_rata_percent FROM accounting_settings WHERE organization_id = ?');
        $statement->execute([$this->organizationId]);
        $value = $statement->fetchColumn();
        return $value === false ? 100.0 : min(100, max(0, (float) $value));
    }

    private function cashVatEnabled(): bool
    {
        $statement = $this->db->prepare('SELECT cash_vat_enabled FROM accounting_settings WHERE organization_id = ?');
        $statement->execute([$this->organizationId]);
        return (bool) $statement->fetchColumn();
    }

    private function vatMetadata(string $code, ?float $rate = null, string $nature = ''): array
    {
        $code = trim($code) ?: 'N/D';
        $statement = $this->db->prepare(
            'SELECT description, rate, nature, legal_reference FROM vat_codes
             WHERE organization_id = ? AND code = ? LIMIT 1'
        );
        $statement->execute([$this->organizationId, $code]);
        $catalog = $statement->fetch() ?: [];
        if ($rate === null || ($rate == 0.0 && (float) ($catalog['rate'] ?? 0) > 0)) {
            if (array_key_exists('rate', $catalog)) {
                $rate = (float) $catalog['rate'];
            } elseif (preg_match('/^([0-9]+(?:[.,][0-9]+)?)%?$/', $code, $match)) {
                $rate = (float) str_replace(',', '.', $match[1]);
            } else {
                $rate = 0.0;
            }
        }
        $nature = trim($nature) ?: trim((string) ($catalog['nature'] ?? ''));
        if ($nature === '' && str_starts_with(strtoupper($code), 'N')) {
            $nature = strtoupper($code);
        }
        return [
            'code' => $code,
            'rate' => round($rate, 2),
            'nature' => $nature,
            'description' => trim((string) ($catalog['description'] ?? '')) ?: $code,
            'legal_reference' => $this->nullValue($catalog['legal_reference'] ?? null),
        ];
    }

    private function operationType(string $nature, string $collectability): string
    {
        $nature = strtoupper($nature);
        return match (true) {
            str_starts_with($nature, 'N6') => 'REVERSE_CHARGE',
            strtoupper($collectability) === 'S' => 'SPLIT_PAYMENT',
            $nature === 'N4' => 'EXEMPT',
            str_starts_with($nature, 'N2') || str_starts_with($nature, 'N3') => 'NON_TAXABLE',
            default => 'DOMESTIC',
        };
    }

    private function collectability(string $value, string $operation): string
    {
        return match (strtoupper($value)) {
            'S' => 'SPLIT',
            'D' => 'DEFERRED',
            default => $operation === 'CASH' ? 'CASH' : 'IMMEDIATE',
        };
    }

    private function decimal(mixed $value): float
    {
        $string = trim((string) $value);
        if (str_contains($string, ',')) {
            $string = str_replace('.', '', $string);
            $string = str_replace(',', '.', $string);
        }
        return (float) $string;
    }

    private function nullValue(mixed $value): ?string
    {
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }

    private function isoDate(mixed $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', trim((string) $value));
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new InvalidArgumentException('Data movimento IVA non valida.');
        }
        return $date;
    }
}
