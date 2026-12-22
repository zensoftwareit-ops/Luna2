<?php

declare(strict_types=1);

namespace Luna\Service;

use PDO;

/**
 * Detects where the existing DATEV precedence hides native data. A hit is not
 * evidence of a duplicate, a complete register, or a proposed fiscal total.
 */
final class VatSourceOverlap
{
    public const WARNING = 'Fonti IVA da verificare: DATEV prevale sui movimenti nativi nello stesso periodo e tipo di registro, ma completezza e duplicati non sono verificati.';

    public function __construct(private readonly PDO $db, private readonly int $organizationId)
    {
    }

    /** @return list<array{month:int,register_type:string,movement_rows:int,cash_events:int}> */
    public function periods(int $year, int $from, int $to): array
    {
        $start = sprintf('%04d-%02d-01', $year, $from);
        $end = sprintf('%04d-%02d-01', $year + (int) ($to === 12), $to % 12 + 1);
        $statement = $this->db->prepare(
            "SELECT period_month, register_type, SUM(movement_rows) AS movement_rows, SUM(cash_events) AS cash_events
             FROM (
                SELECT m.period_month, m.register_type, COUNT(*) AS movement_rows, 0 AS cash_events
                FROM vat_movements m
                WHERE m.organization_id = ? AND m.period_year = ? AND m.period_month BETWEEN ? AND ?
                  AND m.source_type = 'DOCUMENT' AND m.lipe_excluded = 0
                  AND EXISTS (
                      SELECT 1 FROM vat_movements a WHERE a.organization_id = m.organization_id
                        AND a.period_year = m.period_year AND a.period_month = m.period_month
                        AND a.register_type = m.register_type AND a.source_type = 'DATEV_PDF'
                  )
                GROUP BY m.period_month, m.register_type
                UNION ALL
                SELECT MONTH(e.recognition_date), m.register_type, 0, COUNT(*)
                FROM vat_cash_events e
                JOIN vat_movements m ON m.id = e.vat_movement_id AND m.organization_id = e.organization_id
                WHERE e.organization_id = ? AND e.recognition_date >= ? AND e.recognition_date < ?
                  AND m.source_type = 'DOCUMENT'
                  AND EXISTS (
                      SELECT 1 FROM vat_movements a WHERE a.organization_id = e.organization_id
                        AND a.period_year = YEAR(e.recognition_date) AND a.period_month = MONTH(e.recognition_date)
                        AND a.register_type = m.register_type AND a.source_type = 'DATEV_PDF'
                  )
                GROUP BY MONTH(e.recognition_date), m.register_type
             ) overlap_rows
             GROUP BY period_month, register_type ORDER BY period_month, register_type"
        );
        $statement->execute([$this->organizationId, $year, $from, $to, $this->organizationId, $start, $end]);
        return array_map(static fn (array $row): array => [
            'month' => (int) $row['period_month'],
            'register_type' => $row['register_type'],
            'movement_rows' => (int) $row['movement_rows'],
            'cash_events' => (int) $row['cash_events'],
        ], $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    public function settlementNeedsReview(array $settlement): bool
    {
        if (($settlement['source_reconciliation_mode'] ?? '') === 'DATEV_PRIORITY') {
            return true;
        }
        $number = (int) $settlement['period_number'];
        $end = $settlement['period_type'] === 'QUARTERLY' ? $number * 3 : $number;
        $start = $settlement['period_type'] === 'QUARTERLY' ? $end - 2 : $end;
        return $this->periods((int) $settlement['period_year'], $start, $end) !== [];
    }
}
