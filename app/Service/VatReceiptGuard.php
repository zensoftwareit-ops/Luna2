<?php

declare(strict_types=1);

namespace Luna\Service;

use PDO;

final class VatReceiptGuard
{
    public const WARNING = 'Ricezione SdI successiva al periodo: verificare le fatture passive prima di rendere definitivo il calcolo.';

    public function __construct(private readonly PDO $db, private readonly int $org)
    {
    }

    public function hasPrematureDeduction(int $year, int $first, int $last): bool
    {
        // Only a known receipt later than the movement's month is a definite
        // contradiction. Do not invent dates for imports, reperiodise or apply
        // a new rule to cash events or negative corrections.
        $check = $this->db->prepare(
            "SELECT 1 FROM vat_movements m
             JOIN documents d ON d.id=m.document_id AND d.organization_id=m.organization_id
             WHERE m.organization_id=? AND m.period_year=? AND m.period_month BETWEEN ? AND ?
               AND m.register_type='PURCHASES' AND m.source_type='DOCUMENT' AND m.lipe_excluded=0
               AND m.collectability NOT IN ('CASH','DEFERRED') AND m.deductible_vat>0
               AND (m.document_fiscal_type IS NULL OR m.document_fiscal_type NOT IN ('TD04','TD08'))
               AND d.sdi_received_at IS NOT NULL
               AND (YEAR(d.sdi_received_at)>m.period_year OR (YEAR(d.sdi_received_at)=m.period_year AND MONTH(d.sdi_received_at)>m.period_month))
             LIMIT 1"
        );
        $check->execute([$this->org, $year, $first, $last]);
        return $check->fetchColumn() !== false;
    }

    public function settlementNeedsReview(array $settlement): bool
    {
        $number = (int) $settlement['period_number'];
        $end = $settlement['period_type'] === 'QUARTERLY' ? $number * 3 : $number;
        $start = $settlement['period_type'] === 'QUARTERLY' ? $end - 2 : $end;
        return $this->hasPrematureDeduction((int) $settlement['period_year'], $start, $end);
    }
}
