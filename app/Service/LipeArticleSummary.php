<?php

declare(strict_types=1);

namespace Luna\Service;

final class LipeArticleSummary
{
    public const COLUMNS = [
        'month' => 'Mese', 'field' => 'Rigo', 'vat_code' => 'Codice IVA', 'vat_description' => 'Articolo IVA',
        'registered' => 'Imponibile registrato', 'included' => 'Imponibile incluso',
        'excluded' => 'Imponibile escluso', 'unclassified' => 'Da classificare',
        'vat_amount' => 'IVA registrata', 'deductible' => 'IVA detraibile', 'non_deductible' => 'IVA indetraibile',
        'reason' => 'Motivazione',
    ];

    public const AMOUNTS = ['registered','included','excluded','unclassified','vat_amount','deductible','non_deductible'];

    public static function summarize(int $month, array $movements): array
    {
        $details = $issues = [];
        $base = ['VP2' => 0, 'VP3' => 0];
        foreach ($movements as $movement) {
            $purchase = $movement['register_type'] === 'PURCHASES';
            $field = $purchase ? 'VP3' : 'VP2';
            $code = trim((string) ($movement['vat_code'] ?? '')) ?: 'N/D';
            $description = (string) ($movement['vat_description'] ?? $code);
            $type = strtoupper((string) ($movement['document_fiscal_type'] ?? ''));
            $treatment = $movement[$purchase ? 'passive_treatment' : 'active_treatment'] ?? 'REVIEW';
            $reason = (string) ($movement['classification_reason'] ?? '');
            $auxiliary = !$purchase && $movement['register_type'] === 'SALES'
                && (in_array($type, ['TD16','TD17','TD18','TD19'], true)
                    || (!empty($movement['paired_purchase']) && ($movement['operation_type'] ?? '') === 'REVERSE_CHARGE'));
            if (!empty($movement['shadowed'])) {
                $treatment = 'EXCLUDE';
                $reason = 'Precedenza DATEV: movimento nativo escluso; completezza e duplicati da verificare';
            } elseif (!empty($movement['lipe_excluded'])) {
                $treatment = 'EXCLUDE';
                $reason = 'Movimento già escluso fiscalmente in origine';
            } elseif ($auxiliary) {
                $treatment = 'EXCLUDE';
                $reason = 'Integrazione di acquisto: non costituisce un’operazione attiva';
                if (empty($movement['paired_purchase'])) {
                    $issues['integration-' . $code] = 'Integrazione ' . $code . ': verificare l’abbinamento all’acquisto e che l’IVA non sia duplicata.';
                } elseif (!empty($movement['paired_tax_already_due']) && abs((float) $movement['vat_due_amount']) >= .005) {
                    $issues['duplicate-tax-' . $code] = 'Integrazione ' . $code . ': IVA a debito presente sia sull’acquisto collegato sia sull’integrazione.';
                }
            }
            if ($purchase && empty($movement['shadowed']) && empty($movement['lipe_excluded'])
                && abs((float) $movement['vat_amount']) >= .005 && abs((float) $movement['vat_due_amount']) < .005) {
                if (in_array($movement['operation_type'] ?? '', ['REVERSE_CHARGE','INTRA_EU'], true) && empty($movement['paired_sales_tax'])) {
                    $issues['missing-tax-' . $code] = 'Acquisto ' . $code . ': verificare in VP4 l’imposta da integrazione non trovata nello stesso periodo.';
                } elseif (($movement['collectability'] ?? '') === 'SPLIT') {
                    $issues['purchase-split-' . $code] = 'Acquisto ' . $code . ' in split payment: confermare se l’imposta deve partecipare al VP4.';
                }
            }
            $treatment = in_array($treatment, ['INCLUDE','EXCLUDE'], true) ? $treatment : 'REVIEW';
            if ($treatment === 'REVIEW') {
                $reason = 'Classificazione fiscale non confermata' . ($reason === '' ? '' : ': ' . $reason);
            } elseif ($reason === '') {
                $reason = match ($treatment) {
                    'INCLUDE' => 'Inclusione dall’articolo IVA',
                    'EXCLUDE' => 'Esclusione dall’articolo IVA',
                    default => 'Classificazione fiscale non confermata',
                };
            }
            $taxable = self::cents($movement['taxable_amount'], $type);
            $vat = self::cents($movement['vat_amount'], $type);
            $deductible = $purchase ? self::cents($movement['deductible_vat'], $type) : 0;
            if ($type === 'TD04' || $type === 'TD08') {
                if ((float) $movement['vat_due_amount'] < 0 || ($purchase && (float) $movement['deductible_vat'] < 0)) {
                    $issues['credit-sign-' . $code] = 'Verificare il segno IVA delle note di credito già registrate in negativo per ' . $code . '.';
                }
            }
            if ($treatment === 'REVIEW' && $taxable !== 0) {
                $issues[$field . '-' . $code] = $field . ' · codice ' . $code . ': imponibile da classificare.';
            }
            $bucket = match ($treatment) {
                'INCLUDE' => 'included', 'EXCLUDE' => 'excluded', default => 'unclassified',
            };
            $key = serialize([$field, $code, $description, $treatment, $reason]);
            $details[$key] ??= compact('month', 'field', 'reason') + ['vat_code' => $code, 'vat_description' => $description]
                + array_fill_keys(self::AMOUNTS, 0);
            $details[$key]['registered'] += $taxable;
            $details[$key][$bucket] += $taxable;
            $details[$key]['vat_amount'] += $vat;
            $details[$key]['deductible'] += $deductible;
            $details[$key]['non_deductible'] += $purchase ? $vat - $deductible : 0;
            if ($treatment === 'INCLUDE') $base[$field] += $taxable;
        }
        foreach ($details as &$detail) {
            foreach (self::AMOUNTS as $amount) $detail[$amount] /= 100;
        }
        unset($detail);
        return [
            'active_operations' => $base['VP2'] / 100, 'passive_operations' => $base['VP3'] / 100,
            'article_details' => array_values($details), 'issues' => array_values($issues),
        ];
    }

    public static function cents(mixed $value, string $type): int
    {
        $cents = (int) round((float) $value * 100);
        return in_array($type, ['TD04','TD08'], true) ? -abs($cents) : $cents;
    }
}
