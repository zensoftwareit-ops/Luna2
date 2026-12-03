<?php

declare(strict_types=1);

namespace Luna\Service;

use InvalidArgumentException;
use PDO;
use Throwable;

final class DocumentNumberService
{
    private const FPR_PREFIX = 'FPR ';
    private const PREFIXES = [
        'QUOTE' => 'PREV', 'SALES_ORDER' => 'ORD', 'DDT' => 'DDT',
        'PROFORMA' => 'PF', 'SALES_INVOICE' => 'FT', 'CREDIT_NOTE' => 'NC',
        'PURCHASE_ORDER' => 'ORDF', 'PURCHASE_INVOICE' => 'FP',
    ];

    public function __construct(private readonly PDO $db, private readonly int $organizationId)
    {
    }

    public function next(string $documentType, string $date): string
    {
        $year = (int) substr($date, 0, 4);
        $sequence = $this->lockSequence($documentType, $year);
        $prefix = (string) $sequence['prefix'];
        $next = (int) $sequence['next_value'];
        $padding = (int) $sequence['padding'];
        $fpr = $documentType === 'SALES_INVOICE' && $prefix === self::FPR_PREFIX;
        if ($fpr) {
            $next = max($next, $this->lastFprProgressive($year) + 1);
        }
        do {
            $number = $prefix . str_pad((string) $next++, $padding, '0', STR_PAD_LEFT)
                . ($fpr ? '/' . self::shortYear($year) : '');
        } while ($documentType === 'SALES_INVOICE' && $this->invoiceNumberInUse($year, $number));
        $this->db->prepare('UPDATE document_sequences SET next_value = ?, updated_at = NOW() WHERE id = ?')
            ->execute([$next, $sequence['id']]);
        return $number;
    }

    public function renameSalesDraft(int $documentId, int $year, string $number, bool $continueFpr, int $userId): array
    {
        $number = trim($number);
        if (!preg_match('/\A[\x20-\x7E]{1,20}\z/', $number) || !preg_match('/[0-9]/', $number)) {
            throw new InvalidArgumentException('Inserisci un numero da 1 a 20 caratteri che contenga almeno una cifra.');
        }
        $fpr = self::fprProgressive($number, $year);
        if ($continueFpr && $fpr === null) {
            throw new InvalidArgumentException('Per continuare la serie usa il formato FPR seguito dal progressivo e da /' . self::shortYear($year) . '.');
        }
        $this->db->beginTransaction();
        try {
            $sequence = $this->lockSequence('SALES_INVOICE', $year);
            $query = $this->db->prepare(
                "SELECT d.number FROM documents d WHERE d.id = ? AND d.organization_id = ?
                 AND d.document_type = 'SALES_INVOICE' AND d.fiscal_year = ? AND d.status = 'DRAFT'
                 AND d.source_import_batch_id IS NULL
                 AND NOT EXISTS (SELECT 1 FROM sdi_transmissions st WHERE st.organization_id = d.organization_id AND st.document_id = d.id)
                 AND NOT EXISTS (SELECT 1 FROM journal_entries j WHERE j.organization_id = d.organization_id AND j.source_type = 'DOCUMENT' AND j.source_id = d.id)
                 AND NOT EXISTS (SELECT 1 FROM vat_movements v WHERE v.organization_id = d.organization_id AND v.document_id = d.id)
                 FOR UPDATE"
            );
            $query->execute([$documentId, $this->organizationId, $year]);
            $previous = $query->fetchColumn();
            if ($previous === false) {
                throw new InvalidArgumentException('Puoi rinumerare solo una bozza non importata, non registrata e mai trasmessa da Luna.');
            }
            $seriesNumbers = $fpr !== null ? $this->fprProgressives($year, $documentId) : [];
            if ($this->invoiceNumberInUse($year, $number, $documentId) || in_array($fpr, $seriesNumbers, true)) {
                throw new InvalidArgumentException('Numero già usato da un’altra fattura attiva di questo anno.');
            }
            if ($continueFpr) {
                $last = max([0, ...$seriesNumbers]);
                $next = max($last + 1, (string) $sequence['prefix'] === self::FPR_PREFIX ? (int) $sequence['next_value'] : 1);
                if ($fpr !== $next && strcasecmp((string) $previous, $number) !== 0) {
                    throw new InvalidArgumentException('Il prossimo numero disponibile della serie è FPR ' . $next . '/' . self::shortYear($year) . '.');
                }
                $this->db->prepare('UPDATE document_sequences SET prefix = ?, next_value = ?, padding = ?, updated_at = NOW() WHERE id = ?')
                    ->execute([self::FPR_PREFIX, max($next, $fpr + 1), strlen(explode('/', substr($number, 4), 2)[0]), $sequence['id']]);
            }
            $this->db->prepare('UPDATE documents SET number = ?, updated_by = ?, updated_at = NOW() WHERE id = ? AND organization_id = ?')
                ->execute([$number, $userId, $documentId, $this->organizationId]);
            $this->db->commit();
            return ['previous_number' => (string) $previous, 'number' => $number, 'continued_fpr' => $continueFpr, 'year' => $year];
        } catch (Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
    }

    private function lockSequence(string $documentType, int $year): array
    {
        $key = $documentType . '-' . $year;
        $prefix = (self::PREFIXES[$documentType] ?? $documentType) . '-' . $year . '-';
        $this->db->prepare(
            'INSERT INTO document_sequences (organization_id, sequence_key, prefix, next_value, padding, created_at, updated_at)
             VALUES (?, ?, ?, 1, 4, NOW(), NOW()) ON DUPLICATE KEY UPDATE id = id'
        )->execute([$this->organizationId, $key, $prefix]);
        $statement = $this->db->prepare('SELECT id, prefix, next_value, padding FROM document_sequences WHERE organization_id = ? AND sequence_key = ? FOR UPDATE');
        $statement->execute([$this->organizationId, $key]);
        return $statement->fetch();
    }

    private function invoiceNumberInUse(int $year, string $number, int $exceptId = 0): bool
    {
        $query = $this->db->prepare("SELECT 1 FROM documents WHERE organization_id = ?
            AND document_type = 'SALES_INVOICE' AND fiscal_year = ? AND number = ? AND id <> ? LIMIT 1 FOR UPDATE");
        $query->execute([$this->organizationId, $year, $number, $exceptId]);
        return (bool) $query->fetchColumn();
    }

    private function lastFprProgressive(int $year): int
    {
        return max([0, ...$this->fprProgressives($year)]);
    }

    private function fprProgressives(int $year, int $exceptId = 0): array
    {
        $query = $this->db->prepare("SELECT number FROM documents WHERE organization_id = ?
            AND document_type = 'SALES_INVOICE' AND fiscal_year = ? AND id <> ? AND number LIKE ? FOR UPDATE");
        $query->execute([$this->organizationId, $year, $exceptId, 'FPR %/' . self::shortYear($year)]);
        $progressives = [];
        foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $number) {
            $progressive = self::fprProgressive((string) $number, $year);
            if ($progressive !== null) $progressives[] = $progressive;
        }
        return $progressives;
    }

    private static function fprProgressive(string $number, int $year): ?int
    {
        if (!preg_match('/\AFPR ([0-9]{1,13})\/' . self::shortYear($year) . '\z/i', $number, $matches)) return null;
        return (int) $matches[1] ?: null;
    }

    private static function shortYear(int $year): string
    {
        return sprintf('%02d', $year % 100);
    }
}
