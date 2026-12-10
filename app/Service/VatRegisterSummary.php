<?php

declare(strict_types=1);

namespace Luna\Service;

final class VatRegisterSummary
{
    public const PROFILE = ['register_type','register_code','vat_code','vat_description','vat_rate','vat_nature',
        'vat_legal_reference','deductibility_percent','purchase_classification','operation_type','collectability'];
    public const AMOUNTS = ['taxable_amount','vat_amount','vat_due_amount','deductible_vat','non_deductible_vat','operation_total'];

    public static function amounts(array $row): array
    {
        return [
            'non_deductible_vat' => ($row['register_type'] ?? '') === 'PURCHASES'
                ? round((float) $row['vat_amount'] - (float) $row['deductible_vat'], 2) : null,
            'operation_total' => round((float) $row['taxable_amount'] + (float) $row['vat_amount'], 2),
        ];
    }

    public static function summarize(array $movements): array
    {
        $summary = [];
        foreach ($movements as $movement) {
            $movement += self::amounts($movement);
            $profile = [];
            foreach (self::PROFILE as $field) $profile[$field] = $movement[$field] ?? null;
            if ($profile['register_type'] !== 'PURCHASES') $profile['deductibility_percent'] = null;
            $key = serialize($profile);
            $summary[$key] ??= $profile + array_fill_keys(self::AMOUNTS, 0);
            $type = strtoupper((string) ($movement['document_fiscal_type'] ?? ''));
            foreach (self::AMOUNTS as $field) {
                if ($movement[$field] === null) {
                    $summary[$key][$field] = null;
                } else {
                    $summary[$key][$field] += LipeArticleSummary::cents($movement[$field], $type);
                }
            }
        }
        foreach ($summary as &$row) {
            foreach (self::AMOUNTS as $amount) {
                if ($row[$amount] !== null) $row[$amount] /= 100;
            }
        }
        unset($row);
        $summary = array_values($summary);
        usort($summary, static fn (array $a, array $b): int => [$a['vat_code'], $a['vat_rate'], $a['deductibility_percent'], $a['register_code']]
            <=> [$b['vat_code'], $b['vat_rate'], $b['deductibility_percent'], $b['register_code']]);
        return $summary;
    }
}
