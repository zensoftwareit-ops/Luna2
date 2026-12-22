<?php

declare(strict_types=1);

namespace Luna\Service;

use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class VatComplianceService
{
    public function __construct(
        private readonly PDO $db,
        private readonly int $organizationId,
        private readonly int $userId,
    ) {
    }

    public function saveAdjustment(array $data): int
    {
        $year = (int) ($data['fiscal_year'] ?? date('Y'));
        $month = !empty($data['period_month']) ? (int) $data['period_month'] : null;
        $type = strtoupper((string) ($data['adjustment_type'] ?? 'OTHER'));
        $description = trim((string) ($data['description'] ?? ''));
        $debit = round($this->decimal($data['vat_debit_delta'] ?? 0), 2);
        $credit = round($this->decimal($data['vat_credit_delta'] ?? 0), 2);
        $types = ['PRO_RATA','PRIOR_CREDIT','ROUNDING','ANNUAL_CORRECTION','REFUND','COMPENSATION','OTHER'];
        if ($year < 2000 || $year > 2200 || ($month !== null && ($month < 1 || $month > 12))
            || !in_array($type, $types, true) || $description === '' || ($debit == 0.0 && $credit == 0.0)) {
            throw new InvalidArgumentException('Rettifica IVA non valida.');
        }
        $status = in_array($data['approved'] ?? null, [true, 1, '1', 'on'], true) ? 'APPROVED' : 'DRAFT';
        $ownsTransaction = !$this->db->inTransaction();
        if ($ownsTransaction) {
            $this->db->beginTransaction();
        }
        try {
            if ($month !== null && $status === 'APPROVED') {
                (new VatService($this->db, $this->organizationId, $this->userId))->invalidateForDate(sprintf('%04d-%02d-01', $year, $month));
            }
            $statement = $this->db->prepare(
                'INSERT INTO vat_adjustments
                 (organization_id, fiscal_year, period_month, adjustment_type, description, vat_debit_delta,
                  vat_credit_delta, status, created_by, approved_by, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())'
            );
            $statement->execute([
                $this->organizationId, $year, $month, $type, $description, $debit, $credit, $status,
                $this->userId, $status === 'APPROVED' ? $this->userId : null,
            ]);
            $id = (int) $this->db->lastInsertId();
            if ($ownsTransaction) {
                $this->db->commit();
            }
            return $id;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ($exception instanceof PDOException && (int) ($exception->errorInfo[1] ?? 0) === 1020) {
                throw new RuntimeException('Il periodo IVA è cambiato durante il salvataggio. Ricarica la pagina e ricontrolla lo stato prima di riprovare.', 0, $exception);
            }
            throw $exception;
        }
    }

    public function generateLipe(int $year, int $quarter): int
    {
        if ($year < 2000 || $year > 2200 || $quarter < 1 || $quarter > 4) {
            throw new InvalidArgumentException('Periodo LIPE non valido.');
        }
        $this->db->beginTransaction();
        try {
            $id = $this->buildLipe($year, $quarter);
            $this->db->commit();
            return $id;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $exception;
        }
    }

    private function buildLipe(int $year, int $quarter): int
    {
        $existing = $this->db->prepare(
            'SELECT id, status FROM lipe_communications WHERE organization_id = ? AND fiscal_year = ? AND quarter_number = ? FOR UPDATE'
        );
        $existing->execute([$this->organizationId, $year, $quarter]);
        $current = $existing->fetch();
        if ($current && in_array($current['status'], ['LOCKED', 'EXPORTED'], true)) {
            throw new RuntimeException('Il prospetto LIPE è bloccato o esportato: non è stato rigenerato.');
        }
        $monthFrom = (($quarter - 1) * 3) + 1;
        $monthTo = $quarter * 3;
        $settings = $this->settings();
        $months = [];
        for ($month = $monthFrom; $month <= $monthTo; $month++) {
            $months[$month] = $this->monthSummary($year, $month);
        }
        $settlements = $this->db->prepare(
            "SELECT id, period_type, period_number, vat_debit, vat_credit, previous_credit, previous_credit_mode,
                    interest_amount, balance, status, payment_due_date, payment_date, payment_reference, notes,
                    calculated_at, source_reconciliation_mode, excluded_document_rows, excluded_document_vat_debit,
                    excluded_document_vat_credit, excluded_document_purchase_vat
             FROM vat_settlements
             WHERE organization_id = ? AND period_year = ? AND
               ((period_type = 'MONTHLY' AND period_number BETWEEN ? AND ?)
                OR (period_type = 'QUARTERLY' AND period_number = ?))
             ORDER BY period_type, period_number"
        );
        $settlements->execute([$this->organizationId, $year, $monthFrom, $monthTo, $quarter]);
        $settlementRows = $settlements->fetchAll();
        $errors = [];
        $overlap = (new VatSourceOverlap($this->db, $this->organizationId))->periods($year, $monthFrom, $monthTo);
        if ($overlap !== []) {
            $errors[] = VatSourceOverlap::WARNING;
        }
        if ((new VatReceiptGuard($this->db, $this->organizationId))->hasPrematureDeduction($year, $monthFrom, $monthTo)) {
            $errors[] = VatReceiptGuard::WARNING;
        }
        $articleDetails = [];
        foreach ($months as $month => &$summary) {
            array_push($articleDetails, ...$summary['article_details']);
            foreach ($summary['issues'] as $issue) $errors[] = sprintf('%02d/%d: %s', $month, $year, $issue);
            unset($summary['article_details'], $summary['issues']);
        }
        unset($summary);
        $expected = $settings['vat_periodicity'] === 'MONTHLY' ? 3 : 1;
        $matching = array_values(array_filter($settlementRows, static fn (array $row): bool =>
            $row['period_type'] === ($expected === 3 ? 'MONTHLY' : 'QUARTERLY')));
        if (count($matching) !== $expected) {
            $errors[] = 'Mancano una o più liquidazioni coerenti con la periodicità configurata.';
        }
        foreach ($matching as $row) {
            if (!in_array($row['status'], ['CALCULATED', 'SUBMITTED', 'PAID'], true)) {
                $errors[] = 'La liquidazione del periodo ' . $row['period_number'] . ' non è calcolata.';
                continue;
            }
            $periodMonths = $expected === 3 ? [$months[(int) $row['period_number']]] : $months;
            if (abs(array_sum(array_column($periodMonths, 'vat_due')) - (float) $row['vat_debit']) >= .009
                || abs(array_sum(array_column($periodMonths, 'vat_credit')) - (float) $row['vat_credit']) >= .009) {
                $errors[] = 'VP4/VP5 non quadrano con la liquidazione del periodo ' . $row['period_number'] . '.';
            }
        }
        $payload = [
            'artifact' => 'LIPE_RECONCILIATION_DRAFT',
            'transmittable' => false,
            'schema_version' => $settings['lipe_schema_version'],
            'fiscal_year' => $year,
            'quarter' => $quarter,
            'periodicity' => $settings['vat_periodicity'],
            'months' => array_values($months),
            'article_detail_version' => 1,
            'article_details' => $articleDetails,
            'settlements' => $settlementRows,
            'source_overlap' => $overlap,
            'generated_at' => date(DATE_ATOM),
            'warning' => 'Prospetto di raccordo da validare con il software di controllo dell’Agenzia delle Entrate prima di ogni invio.',
        ];
        $validation = ['valid' => $errors === [], 'errors' => $errors, 'checked_at' => date(DATE_ATOM)];
        $statement = $this->db->prepare(
            "INSERT INTO lipe_communications
             (organization_id, fiscal_year, quarter_number, schema_version, payload_json, validation_json,
              status, created_by, updated_by, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, 'DRAFT', ?, ?, NOW(), NOW())"
            . ($current ? " ON DUPLICATE KEY UPDATE schema_version = VALUES(schema_version), payload_json = VALUES(payload_json),
              validation_json = VALUES(validation_json), status = 'DRAFT', export_checksum = NULL,
              updated_by = VALUES(updated_by), updated_at = NOW()" : '')
        );
        $statement->execute([
            $this->organizationId, $year, $quarter, $settings['lipe_schema_version'],
            $this->json($payload), $this->json($validation), $this->userId, $this->userId,
        ]);
        return $current ? (int) $current['id'] : (int) $this->db->lastInsertId();
    }

    public function saveLipeClassification(int $year, array $data): void
    {
        $code = trim((string) ($data['vat_code'] ?? ''));
        $active = (string) ($data['active_treatment'] ?? '');
        $passive = (string) ($data['passive_treatment'] ?? '');
        $reason = trim((string) ($data['reason'] ?? ''));
        if ($year < 2000 || $year > 2200 || $code === '' || $code === 'N/D' || mb_strlen($code) > 20
            || !in_array($active, ['REVIEW','INCLUDE','EXCLUDE'], true) || !in_array($passive, ['REVIEW','INCLUDE','EXCLUDE'], true)
            || $reason === '' || mb_strlen($reason) > 255) {
            throw new InvalidArgumentException('Classificazione LIPE non valida: indicare articolo, criteri e motivazione.');
        }
        $article = $this->db->prepare(
            'SELECT code FROM vat_codes WHERE organization_id = ? AND code = ?
             UNION SELECT vat_code FROM vat_movements WHERE organization_id = ? AND period_year = ? AND vat_code = ? LIMIT 1'
        );
        $article->execute([$this->organizationId, $code, $this->organizationId, $year, $code]);
        if ($article->fetchColumn() === false) throw new InvalidArgumentException('Codice IVA non presente per questa azienda.');
        $this->db->prepare(
            'INSERT INTO lipe_article_classifications (organization_id, fiscal_year, vat_code, active_treatment, passive_treatment, reason, updated_by)
             VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE active_treatment = VALUES(active_treatment),
               passive_treatment = VALUES(passive_treatment), reason = VALUES(reason), updated_by = VALUES(updated_by), updated_at = NOW()'
        )->execute([$this->organizationId, $year, $code, $active, $passive, $reason, $this->userId]);
    }

    public function generateAnnual(int $year): int
    {
        if ($year < 2000 || $year > 2200) {
            throw new InvalidArgumentException('Anno IVA non valido.');
        }
        $this->db->beginTransaction();
        try {
            $id = $this->buildAnnual($year);
            $this->db->commit();
            return $id;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $exception;
        }
    }

    private function buildAnnual(int $year): int
    {
        $existing = $this->db->prepare('SELECT id, status FROM vat_annual_summaries WHERE organization_id = ? AND fiscal_year = ? FOR UPDATE');
        $existing->execute([$this->organizationId, $year]);
        $current = $existing->fetch();
        if ($current && in_array($current['status'], ['LOCKED', 'EXPORTED'], true)) {
            throw new RuntimeException('Il prospetto annuale è bloccato.');
        }
        $settings = $this->settings();
        $movement = $this->db->prepare(
            "SELECT
                COALESCE(SUM(CASE WHEN register_type IN ('SALES','CORRISPETTIVI') THEN taxable_amount * CASE WHEN document_fiscal_type IN ('TD04','TD08') THEN -1 ELSE 1 END ELSE 0 END), 0) AS sales_taxable,
                COALESCE(SUM(CASE WHEN register_type = 'PURCHASES' THEN taxable_amount * CASE WHEN document_fiscal_type IN ('TD04','TD08') THEN -1 ELSE 1 END ELSE 0 END), 0) AS purchases_taxable,
                COALESCE(SUM(CASE WHEN register_type = 'PURCHASES' AND purchase_classification = 'DEPRECIABLE_ASSET' THEN taxable_amount * CASE WHEN document_fiscal_type IN ('TD04','TD08') THEN -1 ELSE 1 END ELSE 0 END), 0) AS capital_goods_taxable,
                COALESCE(SUM(CASE WHEN register_type = 'PURCHASES' AND purchase_classification = 'DEPRECIABLE_ASSET' THEN vat_amount * CASE WHEN document_fiscal_type IN ('TD04','TD08') THEN -1 ELSE 1 END ELSE 0 END), 0) AS capital_goods_vat,
                COALESCE(SUM(vat_due_amount * CASE WHEN document_fiscal_type IN ('TD04','TD08') THEN -1 ELSE 1 END), 0) AS vat_debit,
                COALESCE(SUM(CASE WHEN register_type = 'PURCHASES' AND collectability NOT IN ('CASH','DEFERRED') THEN deductible_vat * CASE WHEN document_fiscal_type IN ('TD04','TD08') THEN -1 ELSE 1 END ELSE 0 END), 0) AS vat_credit
             FROM vat_movements m WHERE organization_id = ? AND period_year = ? AND lipe_excluded = 0
               AND NOT (m.source_type = 'DOCUMENT' AND EXISTS (
                   SELECT 1 FROM vat_movements authoritative
                   WHERE authoritative.organization_id = m.organization_id
                     AND authoritative.period_year = m.period_year
                     AND authoritative.period_month = m.period_month
                     AND authoritative.register_type = m.register_type
                     AND authoritative.source_type = 'DATEV_PDF'
               ))"
        );
        $movement->execute([$this->organizationId, $year]);
        $totals = $movement->fetch();
        $cash = $this->db->prepare(
            "SELECT COALESCE(SUM(e.recognized_vat_due),0) AS debit, COALESCE(SUM(e.recognized_vat_credit),0) AS credit
             FROM vat_cash_events e JOIN vat_movements m ON m.id = e.vat_movement_id
             WHERE e.organization_id = ? AND YEAR(e.recognition_date) = ?
               AND NOT (m.source_type = 'DOCUMENT' AND EXISTS (
                   SELECT 1 FROM vat_movements authoritative
                   WHERE authoritative.organization_id = m.organization_id
                     AND authoritative.period_year = YEAR(e.recognition_date)
                     AND authoritative.period_month = MONTH(e.recognition_date)
                     AND authoritative.register_type = m.register_type
                     AND authoritative.source_type = 'DATEV_PDF'
               ))"
        );
        $cash->execute([$this->organizationId, $year]);
        $cashTotals = $cash->fetch();
        $adjustments = $this->db->prepare(
            "SELECT COALESCE(SUM(vat_debit_delta),0) AS debit, COALESCE(SUM(vat_credit_delta),0) AS credit
             FROM vat_adjustments WHERE organization_id = ? AND fiscal_year = ? AND status IN ('APPROVED','POSTED')"
        );
        $adjustments->execute([$this->organizationId, $year]);
        $adjustmentTotals = $adjustments->fetch();
        $settlements = $this->db->prepare(
            "SELECT * FROM vat_settlements WHERE organization_id = ? AND period_year = ? AND period_type = ? ORDER BY period_number"
        );
        $settlements->execute([$this->organizationId, $year, $settings['vat_periodicity']]);
        $settlementRows = $settlements->fetchAll();
        $vatDebit = round((float) $totals['vat_debit'] + (float) $cashTotals['debit'], 2);
        $vatCredit = round((float) $totals['vat_credit'] + (float) $cashTotals['credit'], 2);
        $adjustDebit = round((float) $adjustmentTotals['debit'], 2);
        $adjustCredit = round((float) $adjustmentTotals['credit'], 2);
        $payments = round(array_sum(array_map(static fn (array $row): float =>
            $row['status'] === 'PAID' ? max(0, (float) $row['balance']) : 0.0, $settlementRows)), 2);
        $priorCredit = $settlementRows ? (float) ($settlementRows[0]['previous_credit'] ?? 0) : 0.0;
        $final = round($vatDebit + $adjustDebit - $vatCredit - $adjustCredit - $priorCredit - $payments, 2);
        $errors = [];
        $overlap = (new VatSourceOverlap($this->db, $this->organizationId))->periods($year, 1, 12);
        if ($overlap !== []) {
            $errors[] = VatSourceOverlap::WARNING;
        }
        if ((new VatReceiptGuard($this->db, $this->organizationId))->hasPrematureDeduction($year, 1, 12)) {
            $errors[] = VatReceiptGuard::WARNING;
        }
        if ($settlementRows === []) {
            $errors[] = 'Nessuna liquidazione IVA disponibile per l’esercizio.';
        }
        if (array_filter($settlementRows, static fn (array $row): bool => $row['status'] === 'DRAFT')) {
            $errors[] = 'Sono presenti liquidazioni IVA da ricalcolare.';
        }
        $detail = [
            'artifact' => 'VAT_ANNUAL_RECONCILIATION_DRAFT', 'transmittable' => false,
            'schema_version' => $settings['vat_return_schema_version'], 'settlements' => $settlementRows,
            'cash_vat' => $cashTotals,
            'source_overlap' => $overlap,
            'capital_goods' => ['taxable' => (float) $totals['capital_goods_taxable'], 'vat' => (float) $totals['capital_goods_vat']],
            'generated_at' => date(DATE_ATOM),
            'warning' => 'Prospetto di raccordo, non file telematico IVA.',
        ];
        $validation = ['valid' => $errors === [], 'errors' => $errors, 'checked_at' => date(DATE_ATOM)];
        $statement = $this->db->prepare(
            "INSERT INTO vat_annual_summaries
             (organization_id, fiscal_year, schema_version, sales_taxable, purchases_taxable, capital_goods_taxable, capital_goods_vat, vat_debit, vat_credit,
              adjustments_debit, adjustments_credit, prior_credit, payments_amount, final_balance, detail_json,
              validation_json, status, created_by, updated_by, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'DRAFT', ?, ?, NOW(), NOW())"
            . ($current ? " ON DUPLICATE KEY UPDATE schema_version = VALUES(schema_version), sales_taxable = VALUES(sales_taxable),
              purchases_taxable = VALUES(purchases_taxable), capital_goods_taxable = VALUES(capital_goods_taxable),
              capital_goods_vat = VALUES(capital_goods_vat), vat_debit = VALUES(vat_debit), vat_credit = VALUES(vat_credit),
              adjustments_debit = VALUES(adjustments_debit), adjustments_credit = VALUES(adjustments_credit),
              prior_credit = VALUES(prior_credit), payments_amount = VALUES(payments_amount), final_balance = VALUES(final_balance),
              detail_json = VALUES(detail_json), validation_json = VALUES(validation_json), status = 'DRAFT',
              export_checksum = NULL, updated_by = VALUES(updated_by), updated_at = NOW()" : '')
        );
        $statement->execute([
            $this->organizationId, $year, $settings['vat_return_schema_version'], $totals['sales_taxable'],
            $totals['purchases_taxable'], $totals['capital_goods_taxable'], $totals['capital_goods_vat'], $vatDebit, $vatCredit, $adjustDebit, $adjustCredit, $priorCredit,
            $payments, $final, $this->json($detail), $this->json($validation), $this->userId, $this->userId,
        ]);
        return $current ? (int) $current['id'] : (int) $this->db->lastInsertId();
    }

    public function changeStatus(string $table, int $id, string $status): void
    {
        $allowedTables = ['lipe_communications', 'vat_annual_summaries'];
        $status = strtoupper($status);
        if (!in_array($table, $allowedTables, true) || !in_array($status, ['DRAFT','REVIEWED','LOCKED'], true)) {
            throw new InvalidArgumentException('Stato del prospetto non valido.');
        }
        $this->db->beginTransaction();
        try {
            $detail = $table === 'lipe_communications' ? ', payload_json, quarter_number' : '';
            $check = $this->db->prepare("SELECT status, validation_json, fiscal_year{$detail} FROM `{$table}` WHERE id = ? AND organization_id = ? FOR UPDATE");
            $check->execute([$id, $this->organizationId]);
            $snapshot = $check->fetch();
            if (!$snapshot || in_array($snapshot['status'], ['LOCKED','EXPORTED'], true)) {
                throw new InvalidArgumentException('Prospetto non trovato o già bloccato.');
            }
            $reviewed = in_array($status, ['REVIEWED','LOCKED'], true);
            if ($reviewed) {
                $last = isset($snapshot['quarter_number']) ? (int) $snapshot['quarter_number'] * 3 : 12;
                $first = isset($snapshot['quarter_number']) ? $last - 2 : 1;
                if ((new VatSourceOverlap($this->db, $this->organizationId))->periods((int) $snapshot['fiscal_year'], $first, $last) !== []) {
                    throw new RuntimeException(VatSourceOverlap::WARNING);
                }
                if ((new VatReceiptGuard($this->db, $this->organizationId))->hasPrematureDeduction((int) $snapshot['fiscal_year'], $first, $last)) {
                    throw new RuntimeException(VatReceiptGuard::WARNING);
                }
                $validation = json_decode((string) ($snapshot['validation_json'] ?? ''), true);
                if ($table === 'lipe_communications' && empty(json_decode((string) ($snapshot['payload_json'] ?? ''), true)['article_detail_version'])) {
                    throw new RuntimeException('Prospetto storico senza classificazione per articolo: non è verificato con i nuovi criteri.');
                }
                if (!is_array($validation) || empty($validation['valid'])) {
                    throw new RuntimeException('Il prospetto contiene anomalie e non può essere revisionato o bloccato.');
                }
            }
            $statement = $this->db->prepare(
                "UPDATE `{$table}` SET status = ?, reviewed_by = IF(? = 1, ?, reviewed_by),
                 reviewed_at = IF(? = 1, NOW(), reviewed_at), updated_by = ?, updated_at = NOW()
                 WHERE id = ? AND organization_id = ? AND status NOT IN ('LOCKED','EXPORTED')"
            );
            $statement->execute([$status, (int) $reviewed, $this->userId, (int) $reviewed, $this->userId, $id, $this->organizationId]);
            if ($statement->rowCount() === 0) {
                throw new InvalidArgumentException('Prospetto non trovato, invariato o già bloccato.');
            }
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $exception;
        }
    }

    private function monthSummary(int $year, int $month): array
    {
        $statement = $this->db->prepare(
            "SELECT
                COALESCE(SUM(vat_due_amount * CASE WHEN document_fiscal_type IN ('TD04','TD08') THEN -1 ELSE 1 END),0) AS vat_due,
                COALESCE(SUM(CASE WHEN register_type = 'PURCHASES' AND collectability NOT IN ('CASH','DEFERRED') THEN deductible_vat * CASE WHEN document_fiscal_type IN ('TD04','TD08') THEN -1 ELSE 1 END ELSE 0 END),0) AS vat_credit
             FROM vat_movements m WHERE organization_id = ? AND period_year = ? AND period_month = ? AND lipe_excluded = 0
               AND NOT (m.source_type = 'DOCUMENT' AND EXISTS (
                   SELECT 1 FROM vat_movements authoritative
                   WHERE authoritative.organization_id = m.organization_id
                     AND authoritative.period_year = m.period_year
                     AND authoritative.period_month = m.period_month
                     AND authoritative.register_type = m.register_type
                     AND authoritative.source_type = 'DATEV_PDF'
               ))"
        );
        $statement->execute([$this->organizationId, $year, $month]);
        $row = $statement->fetch();
        $articles = $this->db->prepare(
            "SELECT m.register_type, m.operation_type, m.collectability, m.vat_code, m.vat_description, m.document_fiscal_type, m.lipe_excluded,
                    m.taxable_amount, m.vat_amount, m.vat_due_amount, m.deductible_vat,
                    c.active_treatment, c.passive_treatment, c.reason AS classification_reason,
                    (m.source_type = 'DOCUMENT' AND EXISTS (
                       SELECT 1 FROM vat_movements a WHERE a.organization_id = m.organization_id
                         AND a.period_year = m.period_year AND a.period_month = m.period_month
                         AND a.register_type = m.register_type AND a.source_type = 'DATEV_PDF'
                    )) AS shadowed,
                    EXISTS (SELECT 1 FROM vat_movements p WHERE p.organization_id = m.organization_id
                              AND p.register_type = 'PURCHASES' AND p.lipe_excluded = 0
                              AND p.document_id IN (m.document_id, d.source_document_id)) AS paired_purchase,
                    EXISTS (SELECT 1 FROM vat_movements p WHERE p.organization_id = m.organization_id
                              AND p.register_type = 'PURCHASES' AND p.lipe_excluded = 0 AND p.vat_due_amount <> 0
                              AND p.period_year = m.period_year AND p.period_month = m.period_month
                              AND p.document_id IN (m.document_id, d.source_document_id)) AS paired_tax_already_due,
                    EXISTS (SELECT 1 FROM vat_movements s LEFT JOIN documents sd ON sd.id = s.document_id AND sd.organization_id = s.organization_id
                            WHERE s.organization_id = m.organization_id AND s.register_type = 'SALES' AND s.lipe_excluded = 0
                              AND s.period_year = m.period_year AND s.period_month = m.period_month AND s.vat_due_amount <> 0
                              AND (s.document_fiscal_type IN ('TD16','TD17','TD18','TD19') OR s.operation_type = 'REVERSE_CHARGE')
                              AND (s.document_id = m.document_id OR sd.source_document_id = m.document_id)) AS paired_sales_tax
             FROM vat_movements m
             LEFT JOIN documents d ON d.id = m.document_id AND d.organization_id = m.organization_id
             LEFT JOIN lipe_article_classifications c ON c.organization_id = m.organization_id
                   AND c.fiscal_year = m.period_year AND c.vat_code = m.vat_code
             WHERE m.organization_id = ? AND m.period_year = ? AND m.period_month = ?
             ORDER BY m.register_type, m.vat_code, m.id"
        );
        $articles->execute([$this->organizationId, $year, $month]);
        $articleSummary = LipeArticleSummary::summarize($month, $articles->fetchAll());
        $cash = $this->db->prepare(
            "SELECT COALESCE(SUM(e.recognized_taxable),0) AS taxable, COALESCE(SUM(e.recognized_vat_due),0) AS vat_due,
                    COALESCE(SUM(e.recognized_vat_credit),0) AS vat_credit
             FROM vat_cash_events e JOIN vat_movements m ON m.id = e.vat_movement_id
             WHERE e.organization_id = ? AND YEAR(e.recognition_date) = ? AND MONTH(e.recognition_date) = ?
               AND NOT (m.source_type = 'DOCUMENT' AND EXISTS (
                   SELECT 1 FROM vat_movements authoritative
                   WHERE authoritative.organization_id = m.organization_id
                     AND authoritative.period_year = YEAR(e.recognition_date)
                     AND authoritative.period_month = MONTH(e.recognition_date)
                     AND authoritative.register_type = m.register_type
                     AND authoritative.source_type = 'DATEV_PDF'
               ))"
        );
        $cash->execute([$this->organizationId, $year, $month]);
        $cashRow = $cash->fetch();
        $adjustments = $this->db->prepare(
            "SELECT COALESCE(SUM(vat_debit_delta),0) AS debit, COALESCE(SUM(vat_credit_delta),0) AS credit,
                    SUM(CASE WHEN adjustment_type IN ('PRIOR_CREDIT','REFUND','COMPENSATION','OTHER') THEN 1 ELSE 0 END) AS review_count
             FROM vat_adjustments
             WHERE organization_id = ? AND fiscal_year = ? AND period_month = ? AND status IN ('APPROVED','POSTED')"
        );
        $adjustments->execute([$this->organizationId, $year, $month]);
        $adjustment = $adjustments->fetch();
        if (!empty($adjustment['review_count'])) {
            $articleSummary['issues'][] = 'Verificare il rigo LIPE delle rettifiche approvate (credito precedente, rimborso, compensazione o altro).';
        }
        return [
            'month' => $month,
            'cash_recognized_taxable' => round((float) $cashRow['taxable'], 2),
            'vat_adjustment_debit' => (float) $adjustment['debit'],
            'vat_adjustment_credit' => (float) $adjustment['credit'],
            'vat_due' => round((float) $row['vat_due'] + (float) $cashRow['vat_due'] + (float) $adjustment['debit'], 2),
            'vat_credit' => round((float) $row['vat_credit'] + (float) $cashRow['vat_credit'] + (float) $adjustment['credit'], 2),
        ] + $articleSummary;
    }

    private function settings(): array
    {
        $statement = $this->db->prepare('SELECT * FROM accounting_settings WHERE organization_id = ?');
        $statement->execute([$this->organizationId]);
        return $statement->fetch() ?: [
            'vat_periodicity' => 'MONTHLY', 'lipe_schema_version' => '2026-draft',
            'vat_return_schema_version' => 'IVA26-draft',
        ];
    }

    private function decimal(mixed $value): float
    {
        $value = trim((string) $value);
        if (str_contains($value, ',')) {
            $value = str_replace('.', '', $value);
            $value = str_replace(',', '.', $value);
        }
        return (float) $value;
    }

    private function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
