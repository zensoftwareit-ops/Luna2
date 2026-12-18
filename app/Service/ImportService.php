<?php

declare(strict_types=1);

namespace Luna\Service;

use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use RuntimeException;
use SimpleXMLElement;
use Throwable;
use ZipArchive;

final class ImportService
{
    private const TARGETS = [
        'customers', 'suppliers', 'chart_of_accounts', 'journal_entries', 'payments', 'open_items',
        'vat_codes', 'vat_movements', 'fixed_assets', 'bank_transactions', 'fatturapa', 'datev_koinos',
    ];
    private const EXTENSIONS = ['csv', 'txt', 'xls', 'xlsx', 'xml', 'p7m', 'zip', 'pdf'];
    private int $unpackedBytes = 0;
    /** @var array<string,array{sdi_id:?string,sdi_received_at:?string}> */
    private array $fatturaPaMetadata = [];

    public function __construct(
        private readonly PDO $db,
        private readonly int $organizationId,
        private readonly int $userId,
        private readonly string $storagePath,
    ) {
    }

    public function upload(array $file, string $target, int $maxBytes): int
    {
        if (!in_array($target, self::TARGETS, true)) {
            throw new InvalidArgumentException('Tipo di importazione non supportato.');
        }
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
            throw new InvalidArgumentException('Caricamento file non riuscito.');
        }
        if ((int) ($file['size'] ?? 0) <= 0 || (int) $file['size'] > $maxBytes) {
            throw new InvalidArgumentException('Dimensione del file non ammessa.');
        }
        $originalName = basename((string) ($file['name'] ?? 'import'));
        $extension = mb_strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!in_array($extension, self::EXTENSIONS, true)) {
            throw new InvalidArgumentException('Formato non ammesso. Usa CSV, XLS, XLSX, XML FatturaPA, PDF o ZIP.');
        }
        if ($extension === 'pdf' && $target !== 'datev_koinos') throw new InvalidArgumentException('Per i PDF usa “Originali DATEV Koinos”: il registro viene archiviato, non trasformato automaticamente in movimenti.');
        $this->unpackedBytes = 0;

        $uuid = $this->uuid();
        $directory = $this->storagePath . '/imports/' . $uuid;
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException('Impossibile creare la cartella di importazione.');
        }
        $storedPath = $directory . '/original.' . $extension;
        if (!move_uploaded_file((string) $file['tmp_name'], $storedPath)) {
            throw new RuntimeException('Impossibile archiviare il file caricato.');
        }

        $statement = $this->db->prepare(
            "INSERT INTO import_batches
             (organization_id, uuid, source_system, import_type, status, original_filename, checksum_sha256, file_size,
              total_rows, valid_rows, error_rows, created_by, created_at, updated_at)
             VALUES (?, ?, 'DATEV_KOINOS', ?, 'STAGING', ?, ?, ?, 0, 0, 0, ?, NOW(), NOW())"
        );
        $statement->execute([
            $this->organizationId, $uuid, $target, $originalName, hash_file('sha256', $storedPath), filesize($storedPath), $this->userId,
        ]);
        $batchId = (int) $this->db->lastInsertId();

        try {
            $this->stageFile($batchId, $storedPath, $originalName, $target, $maxBytes, 0);
            $this->refreshCounters($batchId, 'READY');
        } catch (Throwable $exception) {
            $this->db->prepare("UPDATE import_batches SET status = 'ERROR', error_message = ?, updated_at = NOW() WHERE id = ? AND organization_id = ?")
                ->execute([mb_substr($exception->getMessage(), 0, 2000), $batchId, $this->organizationId]);
            throw $exception;
        }
        return $batchId;
    }

    public function commit(int $batchId, ?string $registrationDate = null, bool $automaticSdi = false): array
    {
        $this->db->beginTransaction();
        $started = false;
        try {
            $batch = $this->batch($batchId, true);
            if ($automaticSdi) {
                if ($batch['source_system'] !== 'SDI_API' || $batch['import_type'] !== 'fatturapa') {
                    throw new InvalidArgumentException('Il lotto non proviene dalla ricezione SdI.');
                }
                if (in_array($batch['status'], ['COMPLETED', 'COMPLETED_WITH_ERRORS', 'ROLLED_BACK'], true)) {
                    // A retry after a failed acknowledgement must not repost a processed batch.
                    $this->db->commit();
                    return ['imported' => 0, 'skipped' => 0, 'errors' => 0];
                }
                if ($batch['status'] !== 'READY') {
                    throw new InvalidArgumentException('Il lotto SdI non è pronto: verifica gli errori in Importazioni.');
                }
            }
            if (!in_array($batch['status'], ['READY', 'ERROR'], true)) throw new InvalidArgumentException('Il lotto non è pronto per l’importazione.');
            if ($batch['import_type'] === 'datev_koinos' && $batch['status'] !== 'READY') throw new InvalidArgumentException('Analisi Koinos incompleta: correggere il file e caricare un nuovo lotto. Nessuna acquisizione parziale consentita.');
            if ($batch['import_type'] === 'fatturapa') {
                $registrationDate = $this->registrationDate(
                    $registrationDate ?: substr((string) ($batch['created_at'] ?? ''), 0, 10),
                );
            }
            $started = true;
            $this->db->prepare("UPDATE import_batches SET status = 'IMPORTING', updated_at = NOW() WHERE id = ?")->execute([$batchId]);
            $statement = $this->db->prepare("SELECT * FROM import_rows WHERE batch_id = ? AND organization_id = ? AND status IN ('STAGED','VALID') ORDER BY source_file_id, source_row_number");
            $statement->execute([$batchId, $this->organizationId]);
            $rows = $statement->fetchAll();
            if ($automaticSdi && $rows === []) {
                throw new InvalidArgumentException('Il lotto SdI non contiene righe da registrare.');
            }
            $result = match ($batch['import_type']) {
                'customers' => $this->commitParties($batchId, $rows, 'customers'),
                'suppliers' => $this->commitParties($batchId, $rows, 'suppliers'),
                'chart_of_accounts' => $this->commitAccounts($batchId, $rows),
                'journal_entries' => $this->commitJournal($batchId, $rows),
                'payments' => $this->commitPayments($batchId, $rows),
                'open_items' => $this->commitOpenItems($batchId, $rows),
                'vat_codes' => $this->commitVatCodes($batchId, $rows),
                'vat_movements' => $this->commitVatMovements($batchId, $rows),
                'fixed_assets' => $this->commitFixedAssets($batchId, $rows),
                'bank_transactions' => $this->commitBankTransactions($batchId, $rows),
                'fatturapa' => $this->commitFatturaPa($batchId, $rows, (string) $registrationDate, $automaticSdi),
                'datev_koinos' => (new DatevKoinosImport($this->db, $this->organizationId, $this->userId))->commit($batchId, $rows),
                default => throw new InvalidArgumentException('Importazione non gestita.'),
            };
            $status = $result['errors'] > 0 ? 'COMPLETED_WITH_ERRORS' : 'COMPLETED';
            $this->db->prepare('UPDATE import_batches SET status = ?, imported_rows = ?, error_rows = ?, completed_at = NOW(), updated_at = NOW() WHERE id = ?')
                ->execute([$status, $result['imported'], $result['errors'], $batchId]);
            $this->db->commit();
            return $result;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ($started) $this->db->prepare("UPDATE import_batches SET status = 'ERROR', error_message = ?, updated_at = NOW() WHERE id = ? AND organization_id = ?")
                ->execute([mb_substr($exception->getMessage(), 0, 2000), $batchId, $this->organizationId]);
            throw $exception;
        }
    }

    public function ingestRemoteInvoices(array $files, int $maxBytes): int
    {
        $totalBytes=array_sum(array_map(static fn(array $file):int=>strlen((string)($file['content']??'')),$files));
        if($totalBytes<=0||$totalBytes>$maxBytes){throw new InvalidArgumentException('Dimensione complessiva delle fatture non ammessa.');}
        $checksum=hash('sha256',implode('',array_column($files,'content')));
        $existing=$this->db->prepare("SELECT id FROM import_batches WHERE organization_id=? AND source_system='SDI_API' AND checksum_sha256=? AND status<>'ERROR' ORDER BY id DESC LIMIT 1");
        $existing->execute([$this->organizationId,$checksum]);
        if($existingId=$existing->fetchColumn()){return (int)$existingId;}
        $uuid=$this->uuid();$directory=$this->storagePath.'/imports/'.$uuid;
        if(!is_dir($directory)&&!mkdir($directory,0750,true)&&!is_dir($directory)){throw new RuntimeException('Impossibile creare la cartella di importazione.');}
        $this->db->prepare("INSERT INTO import_batches (organization_id,uuid,source_system,import_type,status,original_filename,checksum_sha256,file_size,total_rows,valid_rows,error_rows,created_by,created_at,updated_at) VALUES (?,?,'SDI_API','fatturapa','STAGING','Ricezione endpoint SDI',?,?,0,0,0,?,NOW(),NOW())")
            ->execute([$this->organizationId,$uuid,$checksum,$totalBytes,$this->userId]);
        $batchId=(int)$this->db->lastInsertId();
        try{foreach($files as $index=>$file){$name=basename((string)($file['name']??('fattura-'.($index+1).'.xml')));if(mb_strtolower(pathinfo($name,PATHINFO_EXTENSION))!=='xml')continue;$this->fatturaPaMetadata[$this->invoiceMetadataKey($name)]=['sdi_id'=>$this->nullableString($file['sdi_id']??null),'sdi_received_at'=>$this->dateTimeValue($file['sdi_received_at']??null)];$path=$directory.'/'.($index+1).'.xml';if(file_put_contents($path,(string)$file['content'],LOCK_EX)===false){throw new RuntimeException('Impossibile archiviare una fattura ricevuta.');}$this->stageFile($batchId,$path,$name,'fatturapa',$maxBytes,0);} $this->refreshCounters($batchId,'READY');return $batchId;}
        catch(Throwable $exception){$this->db->prepare("UPDATE import_batches SET status='ERROR',error_message=?,updated_at=NOW() WHERE id=?")->execute([mb_substr($exception->getMessage(),0,2000),$batchId]);throw $exception;}
    }

    public function changeFatturaPaRegistrationDate(int $batchId, string $registrationDate): array
    {
        $registrationDate = $this->registrationDate($registrationDate);
        $this->db->beginTransaction();
        try {
            $batch = $this->batch($batchId, true);
            if ($batch['import_type'] !== 'fatturapa' || !in_array($batch['status'], ['COMPLETED', 'COMPLETED_WITH_ERRORS'], true)) {
                throw new InvalidArgumentException('Il lotto non è un’importazione FatturaPA già completata.');
            }
            $statement = $this->db->prepare(
                'SELECT id FROM documents
                 WHERE organization_id = ? AND source_import_batch_id = ?
                   AND document_type IN (\'SALES_INVOICE\',\'PURCHASE_INVOICE\',\'CREDIT_NOTE\')
                 ORDER BY id FOR UPDATE'
            );
            $statement->execute([$this->organizationId, $batchId]);
            $documentIds = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
            if ($documentIds === []) {
                throw new InvalidArgumentException('Nel lotto non risultano documenti operativi da aggiornare.');
            }

            $service = new AccountingService($this->db, $this->organizationId, $this->userId);
            foreach ($documentIds as $documentId) {
                $service->changeDocumentRegistrationDate($documentId, $registrationDate);
            }
            $this->db->commit();
            return ['updated' => count($documentIds), 'registration_date' => $registrationDate];
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    public function backfillFatturaPaSdiMetadata(int $batchId): array
    {
        $batch = $this->batch($batchId, true);
        if ($batch['import_type'] !== 'fatturapa' || !in_array($batch['status'], ['COMPLETED', 'COMPLETED_WITH_ERRORS'], true)) {
            throw new InvalidArgumentException('Il lotto non è un’importazione FatturaPA già completata.');
        }
        $extension = mb_strtolower(pathinfo((string) $batch['original_filename'], PATHINFO_EXTENSION));
        $path = $this->storagePath . '/imports/' . $batch['uuid'] . '/original.' . $extension;
        if ($extension !== 'zip' || !is_file($path)) {
            throw new InvalidArgumentException('Il pacchetto ZIP originale non è più disponibile.');
        }
        $this->fatturaPaMetadata = [];
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) throw new InvalidArgumentException('Il pacchetto ZIP originale non è leggibile.');
        try {
            $this->loadFatturaPaMetadataFromZip($zip, dirname($path));
        } finally {
            $zip->close();
        }
        if ($this->fatturaPaMetadata === []) {
            throw new InvalidArgumentException('Nel pacchetto non è presente un report con ID e data di ricezione SdI.');
        }

        $rows = $this->db->prepare(
            'SELECT r.imported_entity_id AS document_id, f.filename
             FROM import_rows r
             JOIN import_files f ON f.id = r.source_file_id AND f.organization_id = r.organization_id
             WHERE r.batch_id = ? AND r.organization_id = ? AND r.imported_entity_id IS NOT NULL'
        );
        $rows->execute([$batchId, $this->organizationId]);
        $documentRows = $rows->fetchAll();
        $update = $this->db->prepare(
            'UPDATE documents SET sdi_id = COALESCE(sdi_id, ?), sdi_received_at = COALESCE(sdi_received_at, ?),
                updated_by = ?, updated_at = NOW() WHERE id = ? AND organization_id = ?'
        );
        $matched = 0;
        $updated = 0;
        $this->db->beginTransaction();
        try {
            foreach ($documentRows as $row) {
                $metadata = $this->fatturaPaMetadata[$this->invoiceMetadataKey((string) $row['filename'])] ?? null;
                if (!$metadata) continue;
                $matched++;
                $update->execute([$metadata['sdi_id'], $metadata['sdi_received_at'], $this->userId,
                    (int) $row['document_id'], $this->organizationId]);
                $updated += $update->rowCount();
            }
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $exception;
        }
        if ($matched === 0) throw new InvalidArgumentException('Nessuna fattura del lotto corrisponde al report SdI.');
        return compact('matched', 'updated');
    }

    public function rollback(int $batchId): int
    {
        $batch = $this->batch($batchId, true);
        if ($batch['import_type'] === 'datev_koinos') throw new InvalidArgumentException('Le acquisizioni Koinos sono tracciate e non prevedono cancellazione massiva. Per annullare una migrazione usare il backup di collaudo.');
        if (!in_array($batch['status'], ['COMPLETED', 'COMPLETED_WITH_ERRORS'], true)) {
            throw new InvalidArgumentException('Questo lotto non può essere annullato.');
        }
        if ($batch['import_type'] === 'fatturapa') {
            return $this->rollbackFatturaPa($batchId);
        }
        $allowedTables = [
            'customers', 'suppliers', 'chart_of_accounts', 'journal_entries', 'payments', 'documents',
            'accounting_open_items', 'vat_codes', 'vat_movements', 'fixed_assets', 'bank_transactions',
        ];
        $statement = $this->db->prepare('SELECT * FROM import_records WHERE batch_id = ? AND organization_id = ? ORDER BY id DESC');
        $statement->execute([$batchId, $this->organizationId]);
        $records = $statement->fetchAll();
        $count = 0;

        $this->db->beginTransaction();
        try {
            foreach ($records as $record) {
                $table = (string) $record['entity_type'];
                if (!in_array($table, $allowedTables, true)) {
                    continue;
                }
                if ($record['operation'] === 'CREATE') {
                    $delete = $this->db->prepare("DELETE FROM `{$table}` WHERE id = ? AND organization_id = ?");
                    $delete->execute([$record['entity_id'], $this->organizationId]);
                    $count += $delete->rowCount();
                } elseif ($record['operation'] === 'UPDATE' && $record['before_data_json']) {
                    $before = json_decode((string) $record['before_data_json'], true, 512, JSON_THROW_ON_ERROR);
                    $allowed = $this->restorableColumns($table);
                    $values = array_intersect_key($before, array_flip($allowed));
                    if ($values === []) {
                        continue;
                    }
                    $sets = implode(', ', array_map(static fn (string $column): string => "`{$column}` = ?", array_keys($values)));
                    $update = $this->db->prepare("UPDATE `{$table}` SET {$sets}, updated_at = NOW() WHERE id = ? AND organization_id = ?");
                    $update->execute(array_merge(array_values($values), [$record['entity_id'], $this->organizationId]));
                    $count += $update->rowCount();
                }
            }
            $this->db->prepare("UPDATE import_batches SET status = 'ROLLED_BACK', rolled_back_at = NOW(), updated_at = NOW() WHERE id = ?")->execute([$batchId]);
            $this->db->commit();
            return $count;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Cancella in modo atomico una acquisizione FatturaPA e tutti gli effetti
     * contabili generati automaticamente. I record di audit del lotto restano
     * disponibili per ricostruire chi, quando e da quale file ha operato.
     */
    private function rollbackFatturaPa(int $batchId): int
    {
        $this->db->beginTransaction();
        try {
            $batch = $this->batch($batchId, true);
            if (!in_array($batch['status'], ['COMPLETED', 'COMPLETED_WITH_ERRORS'], true)) {
                throw new InvalidArgumentException('Questo lotto non può essere annullato.');
            }

            $updated = $this->db->prepare(
                "SELECT COUNT(*) FROM import_records
                 WHERE organization_id = ? AND batch_id = ? AND entity_type = 'documents' AND operation = 'UPDATE'"
            );
            $updated->execute([$this->organizationId, $batchId]);
            if ((int) $updated->fetchColumn() > 0) {
                throw new RuntimeException(
                    'Il lotto ha completato o modificato documenti già esistenti: il ripristino esatto richiede il backup precedente all’importazione.'
                );
            }

            $documents = $this->db->prepare(
                "SELECT d.id, COALESCE(d.registration_date, d.document_date) AS registration_date
                 FROM import_records r
                 JOIN documents d ON d.id = r.entity_id AND d.organization_id = r.organization_id
                 WHERE r.organization_id = ? AND r.batch_id = ? AND r.entity_type = 'documents'
                   AND r.operation = 'CREATE'
                 ORDER BY d.id FOR UPDATE"
            );
            $documents->execute([$this->organizationId, $batchId]);
            $documentRows = $documents->fetchAll();
            $documentIds = array_values(array_unique(array_map('intval', array_column($documentRows, 'id'))));
            if ($documentIds === []) {
                throw new InvalidArgumentException('Il lotto non contiene fatture create da eliminare.');
            }
            $placeholders = implode(',', array_fill(0, count($documentIds), '?'));
            $organizationAndDocuments = array_merge([$this->organizationId], $documentIds);

            $payments = $this->db->prepare(
                "SELECT COUNT(DISTINCT p.id)
                 FROM payments p
                 LEFT JOIN payment_allocations pa ON pa.payment_id = p.id
                 LEFT JOIN accounting_open_items oi ON oi.id = pa.open_item_id
                 WHERE p.organization_id = ? AND (
                    p.document_id IN ({$placeholders})
                    OR p.payment_schedule_id IN (
                        SELECT ps.id FROM payment_schedules ps
                        WHERE ps.organization_id = ? AND ps.document_id IN ({$placeholders})
                    )
                    OR oi.document_id IN ({$placeholders})
                 )"
            );
            $payments->execute(array_merge(
                $organizationAndDocuments,
                [$this->organizationId],
                $documentIds,
                $documentIds,
            ));
            if ((int) $payments->fetchColumn() > 0) {
                throw new RuntimeException('Rollback bloccato: una o più fatture del lotto hanno già pagamenti o incassi collegati.');
            }

            $dependencies = [
                ['fixed_assets', 'document_id', 'cespiti'],
                ['project_expenses', 'source_document_id', 'costi di commessa'],
                ['withholding_records', 'document_id', 'ritenute'],
            ];
            foreach ($dependencies as [$table, $column, $label]) {
                $dependency = $this->db->prepare(
                    "SELECT COUNT(*) FROM `{$table}` WHERE organization_id = ? AND `{$column}` IN ({$placeholders})"
                );
                $dependency->execute($organizationAndDocuments);
                if ((int) $dependency->fetchColumn() > 0) {
                    throw new RuntimeException("Rollback bloccato: le fatture hanno {$label} collegati.");
                }
            }

            $derivedDocuments = $this->db->prepare(
                "SELECT COUNT(*) FROM documents
                 WHERE organization_id = ? AND source_document_id IN ({$placeholders})
                   AND id NOT IN ({$placeholders})"
            );
            $derivedDocuments->execute(array_merge($organizationAndDocuments, $documentIds));
            if ((int) $derivedDocuments->fetchColumn() > 0) {
                throw new RuntimeException('Rollback bloccato: dal lotto sono stati generati altri documenti.');
            }

            $finalized = $this->db->prepare(
                "SELECT COUNT(*) FROM journal_entries
                 WHERE organization_id = ? AND source_type = 'DOCUMENT' AND source_id IN ({$placeholders})
                   AND is_finalized = 1"
            );
            $finalized->execute($organizationAndDocuments);
            if ((int) $finalized->fetchColumn() > 0) {
                throw new RuntimeException('Rollback bloccato: la prima nota del lotto è già definitiva. Riapri prima il giornale contabile.');
            }

            foreach (array_unique(array_filter(array_column($documentRows, 'registration_date'))) as $date) {
                (new VatService($this->db, $this->organizationId, $this->userId))->invalidateForDate((string) $date);
            }

            $count = 0;
            foreach ([
                "DELETE FROM accounting_open_items WHERE organization_id = ? AND document_id IN ({$placeholders})",
                "DELETE FROM vat_movements WHERE organization_id = ? AND document_id IN ({$placeholders})",
                "DELETE FROM journal_entries WHERE organization_id = ? AND source_type = 'DOCUMENT' AND source_id IN ({$placeholders}) AND is_finalized = 0",
                "DELETE FROM documents WHERE organization_id = ? AND id IN ({$placeholders})",
            ] as $sql) {
                $delete = $this->db->prepare($sql);
                $delete->execute($organizationAndDocuments);
                $count += $delete->rowCount();
            }

            foreach (['suppliers' => 'SUPPLIER', 'customers' => 'CUSTOMER'] as $table => $partyType) {
                $parties = $this->db->prepare(
                    "SELECT entity_id FROM import_records
                     WHERE organization_id = ? AND batch_id = ? AND entity_type = ? AND operation = 'CREATE'"
                );
                $parties->execute([$this->organizationId, $batchId, $table]);
                foreach (array_map('intval', $parties->fetchAll(PDO::FETCH_COLUMN)) as $partyId) {
                    $partyColumn = $partyType === 'SUPPLIER' ? 'supplier_id' : 'customer_id';
                    $supplierDependencies = $partyType === 'SUPPLIER'
                        ? ' AND NOT EXISTS (SELECT 1 FROM fixed_assets fa WHERE fa.organization_id = p.organization_id AND fa.supplier_id = p.id)'
                            . ' AND NOT EXISTS (SELECT 1 FROM project_expenses pe WHERE pe.organization_id = p.organization_id AND pe.supplier_id = p.id)'
                        : '';
                    $deleteParty = $this->db->prepare(
                        "DELETE p FROM `{$table}` p
                         WHERE p.id = ? AND p.organization_id = ? AND p.source_import_batch_id = ?
                           AND NOT EXISTS (SELECT 1 FROM documents d WHERE d.organization_id = p.organization_id AND d.counterparty_type = ? AND d.counterparty_id = p.id)
                           AND NOT EXISTS (SELECT 1 FROM accounting_open_items oi WHERE oi.organization_id = p.organization_id AND oi.party_type = ? AND oi.party_id = p.id)
                           AND NOT EXISTS (SELECT 1 FROM payments pay WHERE pay.organization_id = p.organization_id AND pay.`{$partyColumn}` = p.id)
                           AND NOT EXISTS (SELECT 1 FROM journal_entry_lines jl WHERE jl.organization_id = p.organization_id AND jl.`{$partyColumn}` = p.id)"
                            . $supplierDependencies
                    );
                    $deleteParty->execute([$partyId, $this->organizationId, $batchId, $partyType, $partyType]);
                    $count += $deleteParty->rowCount();
                }
            }

            $this->db->prepare(
                "UPDATE import_batches SET status = 'ROLLED_BACK', rolled_back_at = NOW(), updated_at = NOW()
                 WHERE id = ? AND organization_id = ?"
            )->execute([$batchId, $this->organizationId]);
            $this->db->commit();
            return $count;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    private function stageFile(int $batchId, string $path, string $name, string $target, int $maxBytes, int $depth): void
    {
        if ($depth > 2) {
            throw new InvalidArgumentException('Archivio ZIP annidato oltre il limite.');
        }
        $extension = mb_strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $fileStatement = $this->db->prepare(
            'INSERT INTO import_files (organization_id, batch_id, filename, media_type, checksum_sha256, file_size, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())'
        );
        $fileStatement->execute([$this->organizationId, $batchId, basename($name), $extension, hash_file('sha256', $path), filesize($path)]);
        $fileId = (int) $this->db->lastInsertId();
        if ($target === 'datev_koinos') {
            $root = realpath($this->storagePath . '/imports');
            $real = realpath($path);
            if (!$root || !$real || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) throw new InvalidArgumentException('Percorso sorgente non valido.');
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($real, strlen($root) + 1));
            $this->db->prepare('UPDATE import_files SET stored_relative_path=? WHERE id=? AND organization_id=?')->execute([$relative,$fileId,$this->organizationId]);
        }

        if ($extension === 'zip') {
            $zip = new ZipArchive();
            if ($zip->open($path) !== true) {
                throw new InvalidArgumentException('Archivio ZIP non leggibile.');
            }
            $total = 0;
            if ($zip->numFiles > 10000) { $zip->close(); throw new InvalidArgumentException('Archivio con troppi file.'); }
            if ($target === 'fatturapa') $this->loadFatturaPaMetadataFromZip($zip, dirname($path));
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                $entryName = (string) ($stat['name'] ?? '');
                if ($entryName === '' || str_ends_with($entryName, '/') || str_contains($entryName, '..') || str_starts_with($entryName, '/') || preg_match('/^[A-Za-z]:/', $entryName)) {
                    continue;
                }
                $total += (int) ($stat['size'] ?? 0);
                $this->unpackedBytes += (int) ($stat['size'] ?? 0);
                if ($total > $maxBytes * 4 || $this->unpackedBytes > $maxBytes * 4) {
                    $zip->close();
                    throw new InvalidArgumentException('Archivio ZIP troppo grande dopo la decompressione.');
                }
                $entryExtension = mb_strtolower(pathinfo($entryName, PATHINFO_EXTENSION));
                if (!in_array($entryExtension, self::EXTENSIONS, true)) {
                    continue;
                }
                $content = $zip->getFromIndex($index);
                if ($content === false) {
                    continue;
                }
                $childPath = dirname($path) . '/entry-' . $fileId . '-' . $index . '.' . $entryExtension;
                if (file_put_contents($childPath, $content, LOCK_EX) === false) throw new RuntimeException('Impossibile archiviare il contenuto ZIP.');
                $this->stageFile($batchId, $childPath, basename($entryName), $target, $maxBytes, $depth + 1);
            }
            $zip->close();
            return;
        }

        if ($target === 'datev_koinos' && in_array($extension, ['csv','xls','xlsx','pdf'],true)) {
            if ($extension === 'pdf' && !str_starts_with((string)file_get_contents($path,false,null,0,5),'%PDF-')) throw new InvalidArgumentException('Il file non è un PDF valido.');
            if ($extension === 'pdf') {
                $lowerName = mb_strtolower($name);
                $kind = str_contains($lowerName, 'libro giornale') ? 'journal_pdf'
                    : (str_contains($lowerName, 'cespit') || str_contains($lowerName, 'ammortizzabil') ? 'asset_register_pdf' : 'vat_pdf');
                $label = match ($kind) {
                    'journal_pdf' => 'Libro giornale conservato come evidenza; le righe operative vanno caricate con il tracciato contabile normalizzato e quadrato.',
                    'asset_register_pdf' => 'Registro cespiti conservato come evidenza dei valori civili e fiscali annuali.',
                    default => 'Registro IVA conservato come evidenza e controllo dei movimenti importati.',
                };
                $records = [['kind'=>$kind,'key'=>hash_file('sha256',$path),'line'=>1,'data'=>['filename'=>$name,'checksum_sha256'=>hash_file('sha256',$path)],'raw'=>[], 'issue'=>$label]];
            } else {
                $records = (new DatevKoinosReader())->read($path, $name);
            }
            foreach ($records as $record) $this->insertStagedRow($batchId,$fileId,$record['line'],$record['raw'],$record);
            return;
        }
        if ($extension === 'pdf') throw new InvalidArgumentException('PDF ammessi solo nel percorso Originali DATEV Koinos.');
        if ($target === 'datev_koinos' && $extension === 'txt') throw new InvalidArgumentException('Tracciato TXT non riconosciuto come originale Koinos.');
        // Invoice export ZIPs also contain an XLS index: never treat it as another invoice.
        if ($target === 'fatturapa' && in_array($extension,['xls','xlsx'],true)) return;

        if ($extension === 'xml') {
            $this->stageFatturaPa($batchId, $fileId, $path, $target === 'datev_koinos', $name);
            return;
        }
        if ($extension === 'p7m') {
            $xml = $this->extractXmlFromP7m((string) file_get_contents($path));
            if ($xml === null) {
                throw new InvalidArgumentException('Contenuto XML non estraibile dal file P7M. Verifica che sia una FatturaPA firmata CAdES.');
            }
            $xmlPath = dirname($path) . '/extracted-' . $fileId . '.xml';
            if (file_put_contents($xmlPath, $xml, LOCK_EX) === false) { throw new RuntimeException('Impossibile archiviare l’XML estratto.'); }
            $this->stageFatturaPa($batchId, $fileId, $xmlPath, $target === 'datev_koinos', $name);
            return;
        }
        if (in_array($extension, ['xls','xlsx'],true)) {
            $this->stageSpreadsheet($batchId, $fileId, $path);
            return;
        }
        $this->stageCsv($batchId, $fileId, $path);
    }

    private function stageCsv(int $batchId, int $fileId, string $path): void
    {
        $handle = fopen($path, 'rb');
        if (!$handle) {
            throw new RuntimeException('File CSV non leggibile.');
        }
        $sample = (string) fgets($handle);
        if (str_contains($sample, 'DK SET')) { fclose($handle); throw new InvalidArgumentException('Questa è una stampa Koinos: selezionare Originali DATEV Koinos, non il tracciato operativo standard.'); }
        rewind($handle);
        $delimiter = $this->detectDelimiter($sample);
        $headers = fgetcsv($handle, 0, $delimiter, '"', '');
        if (!$headers) {
            fclose($handle);
            throw new InvalidArgumentException('Intestazione CSV assente.');
        }
        $headers = array_map([$this, 'normalizeHeader'], $headers);
        $rowNumber = 1;
        while (($values = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            $rowNumber++;
            if ($rowNumber > 200001) {
                fclose($handle);
                throw new InvalidArgumentException('Il singolo file supera 200.000 righe.');
            }
            $values = array_pad($values, count($headers), null);
            $row = array_combine($headers, array_slice($values, 0, count($headers))) ?: [];
            if (count(array_filter($row, static fn (mixed $value): bool => trim((string) $value) !== '')) === 0) {
                continue;
            }
            $this->insertStagedRow($batchId, $fileId, $rowNumber, $row, $row);
        }
        fclose($handle);
    }

    private function extractXmlFromP7m(string $payload): ?string
    {
        $start = strpos($payload, '<?xml');
        if ($start === false) { $start = strpos($payload, '<p:FatturaElettronica'); }
        if ($start === false) { $start = strpos($payload, '<FatturaElettronica'); }
        if ($start === false) { return null; }
        foreach (['</p:FatturaElettronica>', '</FatturaElettronica>'] as $closing) {
            $end = strpos($payload, $closing, $start);
            if ($end !== false) { return substr($payload, $start, $end + strlen($closing) - $start); }
        }
        return null;
    }

    private function stageSpreadsheet(int $batchId, int $fileId, string $path): void
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);
        foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
            if (in_array($sheet->getTitle(), ['CGPrimaNota','BAProgressivi'], true)) { $spreadsheet->disconnectWorksheets(); throw new InvalidArgumentException('Questo foglio contiene testate o progressivi Koinos: usare Originali DATEV Koinos.'); }
            $rows = $sheet->toArray(null, true, true, false);
            if ($rows === []) {
                continue;
            }
            $headers = array_map([$this, 'normalizeHeader'], array_shift($rows));
            foreach ($rows as $index => $values) {
                $values = array_pad($values, count($headers), null);
                $row = array_combine($headers, array_slice($values, 0, count($headers))) ?: [];
                if (count(array_filter($row, static fn (mixed $value): bool => trim((string) $value) !== '')) === 0) {
                    continue;
                }
                $row['_sheet'] = $sheet->getTitle();
                $this->insertStagedRow($batchId, $fileId, $index + 2, $row, $row);
            }
        }
        $spreadsheet->disconnectWorksheets();
    }

    private function loadFatturaPaMetadata(string $path): void
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);
        try {
            foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
                $columnCount = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
                $headers = [];
                for ($column = 1; $column <= $columnCount; $column++) {
                    $headers[$this->normalizeHeader($sheet->getCell([$column, 1])->getFormattedValue())] = $column;
                }
                if (!isset($headers['nome_file'], $headers['id_sdi'], $headers['data_ricezione'])) continue;
                for ($row = 2; $row <= $sheet->getHighestDataRow(); $row++) {
                    $filename = trim((string) $sheet->getCell([$headers['nome_file'], $row])->getFormattedValue());
                    if ($filename === '') continue;
                    $this->fatturaPaMetadata[$this->invoiceMetadataKey($filename)] = [
                        'sdi_id' => $this->nullableString($sheet->getCell([$headers['id_sdi'], $row])->getFormattedValue()),
                        'sdi_received_at' => $this->dateTimeValue($sheet->getCell([$headers['data_ricezione'], $row])->getValue()),
                    ];
                }
            }
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    }

    private function loadFatturaPaMetadataFromZip(ZipArchive $zip, string $directory): void
    {
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            $name = (string) ($stat['name'] ?? '');
            $extension = mb_strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (!in_array($extension, ['xls', 'xlsx'], true)) continue;
            $content = $zip->getFromIndex($index);
            if ($content === false) continue;
            $path = $directory . '/metadata-' . bin2hex(random_bytes(6)) . '.' . $extension;
            if (file_put_contents($path, $content, LOCK_EX) === false) {
                throw new RuntimeException('Impossibile leggere il report delle fatture ricevute.');
            }
            try {
                $this->loadFatturaPaMetadata($path);
            } finally {
                @unlink($path);
            }
        }
    }

    private function invoiceMetadataKey(string $filename): string
    {
        $filename = mb_strtolower(basename(trim($filename)));
        if (str_ends_with($filename, '.p7m')) $filename = substr($filename, 0, -4);
        return $filename;
    }

    private function italianVatKey(mixed $value): string
    {
        return preg_replace('/^IT|\s+/i', '', trim((string) $value)) ?? '';
    }

    private function nullableString(mixed $value): ?string
    {
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }

    private function dateTimeValue(mixed $value): ?string
    {
        if ($value === null || $value === '') return null;
        if (is_numeric($value) && (float) $value > 1000) {
            return ExcelDate::excelToDateTimeObject((float) $value)->format('Y-m-d H:i:s');
        }
        $timestamp = strtotime(trim((string) $value));
        return $timestamp === false ? null : date('Y-m-d H:i:s', $timestamp);
    }

    private function stageFatturaPa(int $batchId, int $fileId, string $path, bool $history = false, ?string $sourceName = null): void
    {
        libxml_use_internal_errors(true);
        $payload = (string) file_get_contents($path);
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $payload)) throw new InvalidArgumentException('Dichiarazioni DTD o entità XML non ammesse.');
        $xml = simplexml_load_file($path, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOBLANKS);
        if (!$xml) {
            throw new InvalidArgumentException('XML non valido: ' . basename($path));
        }
        $header = $this->xpathOne($xml, '//*[local-name()="FatturaElettronicaHeader"]');
        if (!$header) {
            throw new InvalidArgumentException('Il file XML non è una FatturaPA riconosciuta.');
        }
        $issuerVat = $this->xpathText($header, './/*[local-name()="CedentePrestatore"]//*[local-name()="IdFiscaleIVA"]/*[local-name()="IdCodice"]');
        $issuerName = $this->xpathText($header, './/*[local-name()="CedentePrestatore"]//*[local-name()="Anagrafica"]/*[local-name()="Denominazione"]');
        if ($issuerName === '') {
            $issuerName = trim($this->xpathText($header, './/*[local-name()="CedentePrestatore"]//*[local-name()="Anagrafica"]/*[local-name()="Nome"]') . ' ' . $this->xpathText($header, './/*[local-name()="CedentePrestatore"]//*[local-name()="Anagrafica"]/*[local-name()="Cognome"]'));
        }
        $issuerTaxCode = $this->xpathText($header, './/*[local-name()="CedentePrestatore"]//*[local-name()="DatiAnagrafici"]/*[local-name()="CodiceFiscale"]');
        $issuerAddress = $this->xpathText($header, './/*[local-name()="CedentePrestatore"]/*[local-name()="Sede"]/*[local-name()="Indirizzo"]');
        $issuerPostalCode = $this->xpathText($header, './/*[local-name()="CedentePrestatore"]/*[local-name()="Sede"]/*[local-name()="CAP"]');
        $issuerCity = $this->xpathText($header, './/*[local-name()="CedentePrestatore"]/*[local-name()="Sede"]/*[local-name()="Comune"]');
        $issuerProvince = $this->xpathText($header, './/*[local-name()="CedentePrestatore"]/*[local-name()="Sede"]/*[local-name()="Provincia"]');
        $issuerCountry = $this->xpathText($header, './/*[local-name()="CedentePrestatore"]/*[local-name()="Sede"]/*[local-name()="Nazione"]') ?: 'IT';
        $recipientVat = $this->xpathText($header, './/*[local-name()="CessionarioCommittente"]//*[local-name()="IdFiscaleIVA"]/*[local-name()="IdCodice"]');
        $recipientName = $this->xpathText($header, './/*[local-name()="CessionarioCommittente"]//*[local-name()="Anagrafica"]/*[local-name()="Denominazione"]');
        $organizationVat = (string) $this->db->query('SELECT vat_number FROM organizations WHERE id = ' . (int) $this->organizationId)->fetchColumn();
        if ($history && ($organizationVat === '' || !in_array(preg_replace('/\D/','',$organizationVat),[preg_replace('/\D/','',$issuerVat),preg_replace('/\D/','',$recipientVat)],true))) {
            throw new InvalidArgumentException('La partita IVA dell’azienda selezionata non corrisponde al cedente o al destinatario della fattura.');
        }
        $direction = preg_replace('/\D/', '', $issuerVat) === preg_replace('/\D/', '', $organizationVat) ? 'SALES_INVOICE' : 'PURCHASE_INVOICE';
        $bodies = $xml->xpath('//*[local-name()="FatturaElettronicaBody"]') ?: [];
        foreach ($bodies as $index => $body) {
            $general = $this->xpathOne($body, './/*[local-name()="DatiGeneraliDocumento"]');
            $number = $this->xpathText($general, './*[local-name()="Numero"]');
            $date = $this->xpathText($general, './*[local-name()="Data"]');
            $type = $this->xpathText($general, './*[local-name()="TipoDocumento"]');
            $total = $this->decimal($this->xpathText($general, './*[local-name()="ImportoTotaleDocumento"]'));
            $withholdingNode = $this->xpathOne($general, './*[local-name()="DatiRitenuta"]');
            $paymentNodes = $body->xpath('.//*[local-name()="DatiPagamento"]/*[local-name()="DettaglioPagamento"]') ?: [];
            $paymentNode = $paymentNodes[0] ?? null;
            $paymentSchedules = [];
            foreach ($paymentNodes as $installment => $node) {
                $paymentSchedules[] = [
                    'installment_number' => $installment + 1,
                    'due_date' => $this->xpathText($node, './*[local-name()="DataScadenzaPagamento"]') ?: $date,
                    'amount' => $this->decimal($this->xpathText($node, './*[local-name()="ImportoPagamento"]')),
                    'payment_method_code' => $this->xpathText($node, './*[local-name()="ModalitaPagamento"]') ?: null,
                    'bank_name' => $this->xpathText($node, './*[local-name()="IstitutoFinanziario"]') ?: null,
                    'iban' => $this->xpathText($node, './*[local-name()="IBAN"]') ?: null,
                ];
            }
            $lines = [];
            foreach (($body->xpath('.//*[local-name()="DettaglioLinee"]') ?: []) as $line) {
                $quantity = $this->decimal($this->xpathText($line, './*[local-name()="Quantita"]') ?: '1');
                $unitPrice = $this->decimal($this->xpathText($line, './*[local-name()="PrezzoUnitario"]'));
                $taxable = $this->decimal($this->xpathText($line, './*[local-name()="PrezzoTotale"]'));
                $vatRate = $this->decimal($this->xpathText($line, './*[local-name()="AliquotaIVA"]'));
                $lines[] = [
                    'description' => $this->xpathText($line, './*[local-name()="Descrizione"]'),
                    'quantity' => $quantity, 'unit' => $this->xpathText($line, './*[local-name()="UnitaMisura"]') ?: 'NR',
                    'unit_price' => $unitPrice, 'taxable_amount' => $taxable, 'vat_rate' => $vatRate,
                    'vat_nature' => $this->xpathText($line, './*[local-name()="Natura"]') ?: null,
                    'vat_amount' => round($taxable * $vatRate / 100, 2),
                ];
            }
            $summaries = [];
            foreach (($body->xpath('.//*[local-name()="DatiRiepilogo"]') ?: []) as $summary) {
                $summaries[] = [
                    'rate' => $this->decimal($this->xpathText($summary, './*[local-name()="AliquotaIVA"]')),
                    'nature' => $this->xpathText($summary, './*[local-name()="Natura"]') ?: null,
                    'taxable' => $this->decimal($this->xpathText($summary, './*[local-name()="ImponibileImporto"]')),
                    'vat' => $this->decimal($this->xpathText($summary, './*[local-name()="Imposta"]')),
                    'collectability' => $this->xpathText($summary, './*[local-name()="EsigibilitaIVA"]') ?: null,
                    'legal_reference' => $this->xpathText($summary, './*[local-name()="RiferimentoNormativo"]') ?: null,
                ];
            }
            // DatiRiepilogo is fiscally authoritative. Detail lines may omit pension-fund
            // contributions and may round VAT differently on each row. Add only the
            // residuals so documents, accounting entries and VAT registers stay aligned.
            $summaryGroups = [];
            foreach ($summaries as $summary) {
                $groupKey = number_format((float) $summary['rate'], 4, '.', '') . '|' . (string) ($summary['nature'] ?? '');
                if (!isset($summaryGroups[$groupKey])) {
                    $summaryGroups[$groupKey] = $summary;
                    continue;
                }
                $summaryGroups[$groupKey]['taxable'] += (float) $summary['taxable'];
                $summaryGroups[$groupKey]['vat'] += (float) $summary['vat'];
            }
            foreach ($summaryGroups as $summary) {
                $lineTaxable = 0.0;
                $lineVat = 0.0;
                foreach ($lines as $line) {
                    if (abs((float) $line['vat_rate'] - (float) $summary['rate']) < .0001
                        && (string) ($line['vat_nature'] ?? '') === (string) ($summary['nature'] ?? '')) {
                        $lineTaxable += (float) $line['taxable_amount'];
                        $lineVat += (float) $line['vat_amount'];
                    }
                }
                $taxableResidual = round((float) $summary['taxable'] - $lineTaxable, 2);
                $vatResidual = round((float) $summary['vat'] - $lineVat, 2);
                if (abs($taxableResidual) > .005 || abs($vatResidual) > .005) {
                    $lines[] = [
                        'description' => 'Rettifica riepilogo FatturaPA (cassa previdenziale/arrotondamenti)',
                        'quantity' => 1, 'unit' => 'NR', 'unit_price' => $taxableResidual,
                        'taxable_amount' => $taxableResidual, 'vat_rate' => (float) $summary['rate'],
                        'vat_nature' => $summary['nature'], 'vat_amount' => $vatResidual,
                    ];
                }
            }
            $withholdingAmount = $withholdingNode ? $this->decimal($this->xpathText($withholdingNode, './*[local-name()="ImportoRitenuta"]')) : 0;
            $paymentBase = abs($total);
            if ($paymentBase <= .005) {
                $paymentBase = abs(array_sum(array_map(
                    static fn (array $summary): float => (float) $summary['taxable'] + (float) $summary['vat'],
                    $summaries
                )));
            }
            $expectedPayment = round(max(0, $paymentBase - abs($withholdingAmount)), 2);
            $scheduledPayment = round(array_sum(array_map(static fn (array $schedule): float => abs((float) $schedule['amount']), $paymentSchedules)), 2);
            $metadata = $this->fatturaPaMetadata[$this->invoiceMetadataKey($sourceName ?: basename($path))] ?? [];
            $normalized = [
                'document_type' => in_array($type, ['TD04', 'TD08'], true) && $direction === 'SALES_INVOICE' ? 'CREDIT_NOTE' : $direction,
                'fatturapa_type' => $type, 'number' => $number, 'document_date' => $date,
                'currency' => $this->xpathText($general, './*[local-name()="Divisa"]') ?: 'EUR', 'total' => $total,
                'issuer_vat' => $issuerVat, 'issuer_name' => $issuerName, 'recipient_vat' => $recipientVat, 'recipient_name' => $recipientName,
                'counterparty_vat' => $direction === 'SALES_INVOICE' ? $recipientVat : $issuerVat,
                'counterparty_name' => $direction === 'SALES_INVOICE' ? $recipientName : $issuerName,
                'counterparty_tax_code' => $direction === 'PURCHASE_INVOICE' ? $issuerTaxCode : null,
                'counterparty_address' => $direction === 'PURCHASE_INVOICE' ? $issuerAddress : null,
                'counterparty_postal_code' => $direction === 'PURCHASE_INVOICE' ? $issuerPostalCode : null,
                'counterparty_city' => $direction === 'PURCHASE_INVOICE' ? $issuerCity : null,
                'counterparty_province' => $direction === 'PURCHASE_INVOICE' ? $issuerProvince : null,
                'counterparty_country' => $direction === 'PURCHASE_INVOICE' ? $issuerCountry : 'IT',
                'due_date' => $paymentNode ? ($this->xpathText($paymentNode, './*[local-name()="DataScadenzaPagamento"]') ?: null) : null,
                'payment_method_code' => $paymentNode ? ($this->xpathText($paymentNode, './*[local-name()="ModalitaPagamento"]') ?: null) : null,
                'bank_name' => $paymentNode ? ($this->xpathText($paymentNode, './*[local-name()="IstitutoFinanziario"]') ?: null) : null,
                'bank_iban' => $paymentNode ? ($this->xpathText($paymentNode, './*[local-name()="IBAN"]') ?: null) : null,
                'bank_abi' => $paymentNode ? ($this->xpathText($paymentNode, './*[local-name()="ABI"]') ?: null) : null,
                'bank_cab' => $paymentNode ? ($this->xpathText($paymentNode, './*[local-name()="CAB"]') ?: null) : null,
                'withholding_type' => $withholdingNode ? ($this->xpathText($withholdingNode, './*[local-name()="TipoRitenuta"]') ?: null) : null,
                'withholding_amount' => $withholdingAmount,
                'withholding_rate' => $withholdingNode ? $this->decimal($this->xpathText($withholdingNode, './*[local-name()="AliquotaRitenuta"]')) : 0,
                'withholding_cause' => $withholdingNode ? ($this->xpathText($withholdingNode, './*[local-name()="CausalePagamento"]') ?: null) : null,
                'payment_schedule_total' => $scheduledPayment,
                'payment_schedule_expected' => $expectedPayment,
                'payment_schedule_recalculated' => $paymentSchedules === [] || abs($scheduledPayment - $expectedPayment) > .02,
                'sdi_id' => $metadata['sdi_id'] ?? null,
                'sdi_received_at' => $metadata['sdi_received_at'] ?? null,
                'lines' => $lines, 'vat_summaries' => $summaries, 'payment_schedules' => $paymentSchedules,
            ];
            if ($history) {
                $key = hash('sha256', implode('|', [$issuerVat,$recipientVat,$date,$number,$type]));
                $normalized = ['kind'=>'invoice_history','key'=>$key,'line'=>$index+1,'data'=>$normalized,'issue'=>'Fattura storica acquisita senza generare prima nota, movimenti IVA o partite aperte. Stato dei pagamenti da riconciliare con la contabilità originaria.'];
            }
            $this->insertStagedRow($batchId, $fileId, $index + 1, ['xml_file' => basename($path)], $normalized);
        }
    }

    private function commitParties(int $batchId, array $rows, string $table): array
    {
        $imported = 0; $errors = 0;
        foreach ($rows as $staged) {
            $row = json_decode((string) $staged['normalized_data_json'], true, 512, JSON_THROW_ON_ERROR);
            $data = [
                'code' => $this->pick($row, ['code', 'codice', 'codice_cliente', 'codice_fornitore']),
                'business_name' => $this->pick($row, ['business_name', 'ragione_sociale', 'denominazione', 'nominativo', 'nome']),
                'vat_number' => $this->pick($row, ['vat_number', 'partita_iva', 'piva', 'partitaiva']),
                'tax_code' => $this->pick($row, ['tax_code', 'codice_fiscale', 'cf']),
                'sdi_code' => $this->pick($row, ['sdi_code', 'codice_sdi', 'codice_destinatario']),
                'pec' => $this->pick($row, ['pec']), 'email' => $this->pick($row, ['email', 'mail']),
                'phone' => $this->pick($row, ['phone', 'telefono', 'tel']), 'address' => $this->pick($row, ['address', 'indirizzo']),
                'postal_code' => $this->pick($row, ['postal_code', 'cap']), 'city' => $this->pick($row, ['city', 'citta', 'comune']),
                'province' => $this->pick($row, ['province', 'provincia', 'prov']), 'country_code' => $this->pick($row, ['country_code', 'paese', 'nazione']) ?: 'IT',
                'iban' => $this->pick($row, ['iban']), 'payment_terms' => $this->pick($row, ['payment_terms', 'condizioni_pagamento']),
            ];
            $data['country_code'] = strtoupper((string) ($data['country_code'] ?: 'IT'));
            $data['vat_number'] = PartyAutomationService::normalizeVat($data['vat_number'], $data['country_code']);
            if (!$data['business_name']) {
                $this->markRow($staged['id'], 'ERROR', 'Ragione sociale mancante.'); $errors++; continue;
            }
            $existing = null;
            if ($data['vat_number']) {
                $find = $this->db->prepare("SELECT * FROM {$table} WHERE organization_id = ? AND vat_number = ? LIMIT 1");
                $find->execute([$this->organizationId, $data['vat_number']]);
                $existing = $find->fetch();
            }
            if (!$existing && $data['code']) {
                $find = $this->db->prepare("SELECT * FROM {$table} WHERE organization_id = ? AND code = ? LIMIT 1");
                $find->execute([$this->organizationId, $data['code']]);
                $existing = $find->fetch();
            }
            if ($existing) {
                $columns = array_keys($data);
                $sets = implode(', ', array_map(static fn (string $column): string => "`{$column}` = ?", $columns));
                $update = $this->db->prepare("UPDATE {$table} SET {$sets}, active = 1, updated_by = ?, updated_at = NOW() WHERE id = ? AND organization_id = ?");
                $update->execute(array_merge(array_values($data), [$this->userId, $existing['id'], $this->organizationId]));
                $entityId = (int) $existing['id'];
                $this->recordImport($batchId, $table, $entityId, 'UPDATE', $existing);
            } else {
                $columns = array_keys($data);
                $insert = $this->db->prepare("INSERT INTO {$table} (organization_id, " . implode(',', array_map(static fn ($c) => "`{$c}`", $columns)) . ', active, source_import_batch_id, created_by, updated_by, created_at, updated_at) VALUES (?, ' . implode(',', array_fill(0, count($columns), '?')) . ', 1, ?, ?, ?, NOW(), NOW())');
                $insert->execute(array_merge([$this->organizationId], array_values($data), [$batchId, $this->userId, $this->userId]));
                $entityId = (int) $this->db->lastInsertId();
                $this->recordImport($batchId, $table, $entityId, 'CREATE', null);
            }
            $prefix = $table === 'suppliers' ? 'FOR-' : 'CLI-';
            $this->db->prepare(
                "UPDATE {$table} SET code = CONCAT(?, LPAD(id, 8, '0')), updated_at = NOW()"
                . " WHERE id = ? AND organization_id = ? AND (code IS NULL OR TRIM(code) = '')"
            )->execute([$prefix, $entityId, $this->organizationId]);
            $this->markRow($staged['id'], 'IMPORTED', null, $entityId); $imported++;
        }
        return compact('imported', 'errors');
    }

    private function commitAccounts(int $batchId, array $rows): array
    {
        $imported = 0; $errors = 0;
        $parents = [];
        foreach ($rows as $staged) {
            $row = json_decode((string) $staged['normalized_data_json'], true, 512, JSON_THROW_ON_ERROR);
            $code = $this->pick($row, ['code', 'codice', 'codice_conto', 'conto']);
            $name = $this->pick($row, ['name', 'descrizione', 'descrizione_conto', 'denominazione']);
            if (!$code || !$name) {
                $this->markRow($staged['id'], 'ERROR', 'Codice o descrizione conto mancanti.'); $errors++; continue;
            }
            $typeRaw = mb_strtoupper($this->pick($row, ['account_type', 'tipo', 'natura']) ?: 'EXPENSE');
            $type = match (true) {
                str_contains($typeRaw, 'ATTIV') || str_contains($typeRaw, 'ASSET') => 'ASSET',
                str_contains($typeRaw, 'PASSIV') || str_contains($typeRaw, 'LIABIL') => 'LIABILITY',
                str_contains($typeRaw, 'PATRIM') || str_contains($typeRaw, 'EQUIT') => 'EQUITY',
                str_contains($typeRaw, 'RICAV') || str_contains($typeRaw, 'REVEN') => 'REVENUE',
                default => 'EXPENSE',
            };
            $normalRaw = mb_strtoupper($this->pick($row, ['normal_balance', 'saldo_naturale', 'segno']) ?: '');
            $normal = str_contains($normalRaw, 'AVER') || str_contains($normalRaw, 'CREDIT')
                ? 'CREDIT'
                : (str_contains($normalRaw, 'DAR') || str_contains($normalRaw, 'DEBIT')
                    ? 'DEBIT' : (in_array($type, ['LIABILITY','EQUITY','REVENUE'], true) ? 'CREDIT' : 'DEBIT'));
            $classification = $this->pick($row, ['classification_code', 'classificazione', 'codice_classificazione']);
            $section = $this->pick($row, ['statement_section', 'sezione_bilancio', 'bilancio']);
            $taxMapping = $this->pick($row, ['tax_mapping_code', 'codice_fiscale', 'rigo_dichiarazione']);
            $postableRaw = mb_strtoupper($this->pick($row, ['is_postable', 'movimentabile', 'dettaglio']) ?: '1');
            $postable = in_array($postableRaw, ['0','NO','N','FALSE','RAGGRUPPAMENTO'], true) ? 0 : 1;
            $find = $this->db->prepare('SELECT * FROM chart_of_accounts WHERE organization_id = ? AND code = ?');
            $find->execute([$this->organizationId, $code]);
            $existing = $find->fetch();
            if ($existing && !empty($existing['locked'])) {
                $this->markRow($staged['id'], 'SKIPPED', 'Conto di sistema protetto.', (int) $existing['id']);
                continue;
            }
            if ($existing) {
                $this->db->prepare('UPDATE chart_of_accounts SET name = ?, account_type = ?, normal_balance = ?, classification_code = ?, statement_section = ?, tax_mapping_code = ?, is_postable = ?, updated_by = ?, updated_at = NOW() WHERE id = ? AND organization_id = ?')
                    ->execute([$name, $type, $normal, $classification, $section, $taxMapping, $postable, $this->userId, $existing['id'], $this->organizationId]);
                $entityId = (int) $existing['id'];
                $this->recordImport($batchId, 'chart_of_accounts', $entityId, 'UPDATE', $existing);
            } else {
                $this->db->prepare('INSERT INTO chart_of_accounts (organization_id, code, name, account_type, normal_balance, classification_code, statement_section, tax_mapping_code, is_postable, active, source_import_batch_id, created_by, updated_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, NOW(), NOW())')
                    ->execute([$this->organizationId, $code, $name, $type, $normal, $classification, $section, $taxMapping, $postable, $batchId, $this->userId, $this->userId]);
                $entityId = (int) $this->db->lastInsertId();
                $this->recordImport($batchId, 'chart_of_accounts', $entityId, 'CREATE', null);
            }
            $parentCode = $this->pick($row, ['parent_code', 'codice_padre', 'conto_padre', 'raggruppamento']);
            if ($parentCode) {
                $parents[$entityId] = $parentCode;
            }
            $this->markRow($staged['id'], 'IMPORTED', null, $entityId); $imported++;
        }
        foreach ($parents as $accountId => $parentCode) {
            $find = $this->db->prepare('SELECT id FROM chart_of_accounts WHERE organization_id = ? AND code = ?');
            $find->execute([$this->organizationId, $parentCode]);
            $parentId = (int) $find->fetchColumn();
            if ($parentId > 0 && $parentId !== $accountId) {
                $this->db->prepare('UPDATE chart_of_accounts SET parent_id = ?, updated_at = NOW() WHERE id = ? AND organization_id = ?')
                    ->execute([$parentId, $accountId, $this->organizationId]);
            }
        }
        return compact('imported', 'errors');
    }

    private function commitJournal(int $batchId, array $rows): array
    {
        $groups = [];
        foreach ($rows as $staged) {
            $row = json_decode((string) $staged['normalized_data_json'], true, 512, JSON_THROW_ON_ERROR);
            $protocol = $this->pick($row, ['protocol', 'protocollo', 'numero_registrazione', 'registrazione']);
            if (!$protocol) {
                $this->markRow($staged['id'], 'ERROR', 'Protocollo registrazione mancante.');
                continue;
            }
            $groups[$protocol][] = [$staged, $row];
        }
        $imported = 0; $skipped = 0; $errors = count($rows) - array_sum(array_map('count', $groups));
        $service = new AccountingService($this->db, $this->organizationId, $this->userId);
        foreach ($groups as $protocol => $items) {
            $this->db->exec('SAVEPOINT import_journal_group');
            $originNote = 'Protocollo origine: ' . $protocol;
            $originNotePrefix = $originNote . ' ·';
            $existingEntry = $this->db->prepare(
                'SELECT id FROM journal_entries
                 WHERE organization_id = ?
                   AND (source_protocol = ? OR notes = ? OR LEFT(notes, CHAR_LENGTH(?)) = ?)
                 ORDER BY id LIMIT 1'
            );
            $existingEntry->execute([$this->organizationId, $protocol, $originNote, $originNotePrefix, $originNotePrefix]);
            if ($existingEntryId = (int) $existingEntry->fetchColumn()) {
                foreach ($items as [$staged]) {
                    $this->markRow($staged['id'], 'SKIPPED', 'Protocollo già importato: nessuna duplicazione.', $existingEntryId);
                    $skipped++;
                }
                continue;
            }
            $lines = [];
            $groupError = null;
            foreach ($items as [$staged, $row]) {
                $accountCode = $this->pick($row, ['account_code', 'codice_conto', 'conto']);
                $accountName = $this->pick($row, ['account_name', 'nome_conto', 'descrizione_conto']);
                $accountId = $this->journalAccountId((string) $accountCode, (string) $accountName, $batchId);
                if (!$accountId) {
                    $groupError = 'Conto non trovato: ' . $accountCode;
                    break;
                }
                $lines[] = [
                    'account_id' => $accountId,
                    'debit' => $this->decimal($this->pick($row, ['debit', 'dare', 'importo_dare']) ?: 0),
                    'credit' => $this->decimal($this->pick($row, ['credit', 'avere', 'importo_avere']) ?: 0),
                    'description' => $this->pick($row, ['line_description', 'descrizione_riga', 'descrizione']),
                ];
            }
            if ($groupError !== null) {
                $this->db->exec('ROLLBACK TO SAVEPOINT import_journal_group');
                foreach ($items as [$staged]) {
                    $this->markRow($staged['id'], 'ERROR', $groupError);
                    $errors++;
                }
                continue;
            }
            $first = $items[0][1];
            $causeCode = mb_strtoupper($this->pick($first, ['cause_code', 'codice_causale']) ?: '');
            $entryType = match ($causeCode) {
                'C80' => 'OPENING',
                'C82', 'C84', 'C86' => 'CLOSING',
                default => 'DATEV_IMPORT',
            };
            try {
                $entryId = $service->postManual([
                    'entry_date' => $this->dateValue($this->pick($first, ['entry_date', 'data', 'data_registrazione'])),
                    'competence_date' => $this->dateValue($this->pick($first, ['competence_date', 'data_competenza'])),
                    'entry_type' => $entryType,
                    'description' => $this->pick($first, ['entry_description', 'causale', 'descrizione']) ?: 'Import DATEV ' . $protocol,
                    'document_number' => $this->pick($first, ['document_number', 'numero_documento']),
                    'source_protocol' => $protocol,
                    'source_type' => 'DATEV_IMPORT', 'source_id' => null,
                    'counterparty' => $this->pick($first, ['counterparty', 'controparte', 'nominativo']),
                    'notes' => 'Protocollo origine: ' . $protocol . ($causeCode !== '' ? ' · Causale DATEV: ' . $causeCode : ''),
                ], $lines);
                $this->recordImport($batchId, 'journal_entries', $entryId, 'CREATE', null);
                foreach ($items as [$staged]) {
                    $this->markRow($staged['id'], 'IMPORTED', null, $entryId); $imported++;
                }
            } catch (Throwable $exception) {
                $this->db->exec('ROLLBACK TO SAVEPOINT import_journal_group');
                foreach ($items as [$staged]) {
                    $this->markRow($staged['id'], 'ERROR', $exception->getMessage()); $errors++;
                }
            }
        }
        if ($imported > 0) {
            // Collega in un solo passaggio le righe dei conti collettivi al
            // sottoconto indicato nel tracciato DATEV conservato.
            (new PartyLedgerService($this->db, $this->organizationId))->synchronize();
        }
        return compact('imported', 'errors', 'skipped');
    }

    /**
     * DATEV may expose bank and loan subaccounts in the journal that are omitted
     * from the printed chart of accounts. Create only a leaf whose closest
     * existing prefix provides an unambiguous accounting classification.
     */
    private function journalAccountId(string $code, string $name, int $batchId): int
    {
        $code = trim($code);
        $name = trim($name);
        if ($code === '' || mb_strlen($code) > 50) {
            return 0;
        }
        $find = $this->db->prepare('SELECT id FROM chart_of_accounts WHERE organization_id = ? AND code = ?');
        $find->execute([$this->organizationId, $code]);
        if ($accountId = (int) $find->fetchColumn()) {
            return $accountId;
        }
        if ($name === '') {
            return 0;
        }
        $parent = $this->db->prepare(
            "SELECT id, account_type, normal_balance, classification_code, statement_section
             FROM chart_of_accounts
             WHERE organization_id = ? AND active = 1 AND code <> ? AND ? LIKE CONCAT(code, '%')
             ORDER BY CHAR_LENGTH(code) DESC LIMIT 1"
        );
        $parent->execute([$this->organizationId, $code, $code]);
        $parentAccount = $parent->fetch();
        if (!$parentAccount) {
            return 0;
        }
        $insert = $this->db->prepare(
            'INSERT INTO chart_of_accounts
             (organization_id, code, name, account_type, normal_balance, parent_id, classification_code,
              statement_section, is_postable, active, source_import_batch_id, created_by, updated_by, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, 1, ?, ?, ?, NOW(), NOW())'
        );
        $insert->execute([
            $this->organizationId, $code, $name, $parentAccount['account_type'], $parentAccount['normal_balance'],
            $parentAccount['id'], $parentAccount['classification_code'], $parentAccount['statement_section'],
            $batchId, $this->userId, $this->userId,
        ]);
        $accountId = (int) $this->db->lastInsertId();
        $this->db->prepare('UPDATE chart_of_accounts SET is_postable = 0, updated_at = NOW() WHERE id = ? AND organization_id = ?')
            ->execute([$parentAccount['id'], $this->organizationId]);
        $this->recordImport($batchId, 'chart_of_accounts', $accountId, 'CREATE', null);
        return $accountId;
    }

    private function commitPayments(int $batchId, array $rows): array
    {
        $imported = 0; $errors = 0;
        foreach ($rows as $staged) {
            $row = json_decode((string) $staged['normalized_data_json'], true, 512, JSON_THROW_ON_ERROR);
            $documentNumber = $this->pick($row, ['document_number', 'numero_documento', 'fattura']);
            $amount = $this->decimal($this->pick($row, ['amount', 'importo']) ?: 0);
            $date = $this->dateValue($this->pick($row, ['payment_date', 'data_pagamento', 'data']));
            if ($amount <= 0 || !$date) {
                $this->markRow($staged['id'], 'ERROR', 'Data o importo del pagamento non validi.'); $errors++; continue;
            }
            $documentId = null;
            if ($documentNumber) {
                $find = $this->db->prepare('SELECT id FROM documents WHERE organization_id = ? AND number = ? ORDER BY id DESC LIMIT 1');
                $find->execute([$this->organizationId, $documentNumber]);
                $documentId = $find->fetchColumn() ?: null;
            }
            $direction = mb_strtoupper($this->pick($row, ['payment_type', 'tipo', 'direzione']) ?: 'RECEIPT');
            $paymentType = str_contains($direction, 'PAG') || str_contains($direction, 'OUT') ? 'PAYMENT' : 'RECEIPT';
            $this->db->prepare('INSERT INTO payments (organization_id, document_id, payment_type, payment_date, amount, currency, bank_amount, method, status, reference_number, bank_name, description, reconciled, source_import_batch_id, created_by, updated_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, \'POSTED\', ?, ?, ?, 0, ?, ?, ?, NOW(), NOW())')
                ->execute([$this->organizationId, $documentId, $paymentType, $date, $amount, mb_strtoupper($this->pick($row, ['currency', 'valuta']) ?: 'EUR'), $amount, $this->pick($row, ['method', 'metodo', 'modalita']) ?: 'OTHER', $this->pick($row, ['reference', 'riferimento', 'cro']) ?: $documentNumber, $this->pick($row, ['bank', 'banca']), $this->pick($row, ['description', 'descrizione', 'causale']), $batchId, $this->userId, $this->userId]);
            $entityId = (int) $this->db->lastInsertId();
            $this->recordImport($batchId, 'payments', $entityId, 'CREATE', null);
            $this->markRow($staged['id'], 'IMPORTED', null, $entityId); $imported++;
        }
        return compact('imported', 'errors');
    }

    private function commitOpenItems(int $batchId, array $rows): array
    {
        $imported = 0; $errors = 0;
        foreach ($rows as $staged) {
            $row = json_decode((string) $staged['normalized_data_json'], true, 512, JSON_THROW_ON_ERROR);
            $directionRaw = mb_strtoupper($this->pick($row, ['direction', 'tipo', 'segno', 'partita_tipo']) ?: 'RECEIVABLE');
            $direction = str_contains($directionRaw, 'DEB') || str_contains($directionRaw, 'PAY') || str_contains($directionRaw, 'FORN') ? 'PAYABLE' : 'RECEIVABLE';
            $partyName = $this->pick($row, ['party_name', 'controparte', 'nominativo', 'ragione_sociale', 'cliente_fornitore']);
            $issueDate = $this->dateValue($this->pick($row, ['issue_date', 'data_documento', 'data']));
            $dueDate = $this->dateValue($this->pick($row, ['due_date', 'scadenza', 'data_scadenza'])) ?: $issueDate;
            $original = abs($this->decimal($this->pick($row, ['original_amount', 'importo_originario', 'importo']) ?: 0));
            $settled = min($original, abs($this->decimal($this->pick($row, ['settled_amount', 'pagato', 'incassato']) ?: 0)));
            $accountCode = $this->pick($row, ['account_code', 'codice_conto', 'conto']);
            $account = $this->db->prepare('SELECT id FROM chart_of_accounts WHERE organization_id = ? AND (code = ? OR system_key = ?) ORDER BY system_key IS NOT NULL DESC LIMIT 1');
            $account->execute([$this->organizationId, $accountCode, $direction === 'RECEIVABLE' ? 'TRADE_RECEIVABLES' : 'TRADE_PAYABLES']);
            $accountId = (int) $account->fetchColumn();
            if (!$partyName || !$issueDate || !$dueDate || $original <= 0 || !$accountId) {
                $this->markRow($staged['id'], 'ERROR', 'Controparte, date, importo o conto della partita non validi.'); $errors++; continue;
            }
            $partyType = $direction === 'PAYABLE' ? 'SUPPLIER' : 'CUSTOMER';
            $partyTable = $partyType === 'SUPPLIER' ? 'suppliers' : 'customers';
            $party = $this->db->prepare(
                "SELECT id FROM {$partyTable} WHERE organization_id = ?"
                . ' AND LOWER(TRIM(business_name)) = LOWER(TRIM(?)) ORDER BY id LIMIT 2'
            );
            $party->execute([$this->organizationId, $partyName]);
            $partyMatches = $party->fetchAll(PDO::FETCH_COLUMN);
            $partyId = count($partyMatches) === 1 ? (int) $partyMatches[0] : null;
            if (!$partyId) {
                $partyType = 'OTHER';
            }
            $status = $settled >= $original - .005 ? 'SETTLED' : ($settled > .005 ? 'PARTIAL' : ($dueDate < date('Y-m-d') ? 'OVERDUE' : 'OPEN'));
            $statement = $this->db->prepare(
                'INSERT INTO accounting_open_items
                 (organization_id, direction, party_type, party_id, party_name, account_id, reference, issue_date, due_date,
                  original_amount, settled_amount, currency, status, source_import_batch_id, created_by, updated_by, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())'
            );
            $statement->execute([$this->organizationId, $direction, $partyType, $partyId, $partyName, $accountId, $this->pick($row, ['reference', 'riferimento', 'numero_documento', 'fattura']), $issueDate, $dueDate, $original, $settled, mb_strtoupper($this->pick($row, ['currency', 'valuta']) ?: 'EUR'), $status, $batchId, $this->userId, $this->userId]);
            $id = (int) $this->db->lastInsertId();
            $this->recordImport($batchId, 'accounting_open_items', $id, 'CREATE', null);
            $this->markRow($staged['id'], 'IMPORTED', null, $id); $imported++;
        }
        return compact('imported', 'errors');
    }

    private function commitVatCodes(int $batchId, array $rows): array
    {
        $imported = 0; $errors = 0;
        $find = $this->db->prepare('SELECT * FROM vat_codes WHERE organization_id = ? AND code = ? LIMIT 1');
        $insert = $this->db->prepare(
            'INSERT INTO vat_codes
             (organization_id, code, description, rate, nature, legal_reference, deductible_percent,
              operation_scope, nature_description, taxability, vat_regime, margin_scheme, territoriality, reverse_charge,
              split_payment, fatturapa_type, source_system, source_status, active, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
             ON DUPLICATE KEY UPDATE description = VALUES(description),
                 rate = IF(VALUES(rate) > 0, VALUES(rate), vat_codes.rate), nature = VALUES(nature),
                 legal_reference = COALESCE(VALUES(legal_reference), vat_codes.legal_reference),
                 deductible_percent = VALUES(deductible_percent), operation_scope = VALUES(operation_scope),
                 nature_description = VALUES(nature_description),
                 taxability = VALUES(taxability), vat_regime = VALUES(vat_regime), margin_scheme = VALUES(margin_scheme),
                 territoriality = VALUES(territoriality), reverse_charge = VALUES(reverse_charge),
                 split_payment = VALUES(split_payment), fatturapa_type = VALUES(fatturapa_type),
                 source_system = VALUES(source_system), source_status = VALUES(source_status), active = VALUES(active),
                 updated_at = NOW()'
        );
        foreach ($rows as $staged) {
            try {
                $row = json_decode((string) $staged['normalized_data_json'], true, 512, JSON_THROW_ON_ERROR);
                $code = mb_strtoupper(trim((string) ($this->pick($row, ['cod', 'codice', 'code']) ?? '')));
                $description = trim((string) ($this->pick($row, ['descrizione', 'description']) ?? ''));
                if ($code === '' || $description === '') {
                    throw new InvalidArgumentException('Codice o descrizione articolo IVA mancanti.');
                }
                if (mb_strlen($code) > 20) throw new InvalidArgumentException('Codice articolo IVA troppo lungo.');
                $status = mb_strtoupper((string) ($this->pick($row, ['sa', 'stato', 'status']) ?? 'ATTIVO'));
                $operation = mb_strtoupper((string) ($this->pick($row, ['tipo_operazione', 'operation_scope']) ?? 'ENTRAMBE'));
                $scope = match (true) {
                    str_contains($operation, 'PASSIV'), str_contains($operation, 'ACQUIST') => 'PURCHASES',
                    str_contains($operation, 'ATTIV'), str_contains($operation, 'VENDIT') => 'SALES',
                    default => 'BOTH',
                };
                $inductibility = min(100, max(0, $this->decimal($this->pick($row, ['indetr', 'indetraibile_percent', 'indeducibilita']) ?? 0)));
                $deductible = round(100 - $inductibility, 2);
                $nature = mb_strtoupper(trim((string) ($this->pick($row, ['natura', 'nature']) ?? '')));
                $nature = $nature === '' ? null : preg_replace('/\s+/', '', $nature);
                $natureDescription = $this->pick($row, ['descrizione_natura', 'nature_description']);
                $rate = max(0, $this->decimal($this->pick($row, ['aliquota', 'rate', 'vat_rate']) ?? 0));
                $find->execute([$this->organizationId, $code]);
                $before = $find->fetch() ?: null;
                $insert->execute([
                    $this->organizationId, $code, $description, $rate, $nature,
                    null, $deductible, $scope, $natureDescription,
                    $this->pick($row, ['assoggett', 'assoggettamento', 'taxability']),
                    $this->pick($row, ['tipo_regime', 'regime', 'vat_regime']),
                    $this->pick($row, ['tipo_margine', 'margin_scheme']),
                    $this->pick($row, ['territorialita', 'territoriality']),
                    $this->booleanValue($this->pick($row, ['autoft_art_17', 'autofattura_art_17', 'reverse_charge'])),
                    $this->booleanValue($this->pick($row, ['split_p', 'split_payment'])),
                    mb_strtoupper((string) ($this->pick($row, ['fe', 'fatturapa_type', 'tipo_documento_fe']) ?? '')) ?: null,
                    'DATEV_KOINOS', $status, str_contains($status, 'OBSOLET') ? 0 : 1,
                ]);
                $find->execute([$this->organizationId, $code]);
                $saved = $find->fetch();
                if (!$saved) throw new RuntimeException('Articolo IVA non salvato.');
                $this->recordImport($batchId, 'vat_codes', (int) $saved['id'], $before ? 'UPDATE' : 'CREATE', $before);
                $this->markRow((int) $staged['id'], 'IMPORTED', null, (int) $saved['id']);
                $imported++;
            } catch (Throwable $exception) {
                $this->markRow((int) $staged['id'], 'ERROR', $exception->getMessage());
                $errors++;
            }
        }
        return compact('imported', 'errors') + ['skipped' => 0];
    }

    private function commitVatMovements(int $batchId, array $rows): array
    {
        if (!$this->schemaColumnExists('vat_movements', 'source_key')) {
            throw new RuntimeException('Database da aggiornare: esegui prima “php bin/luna migrate” per applicare 017_datev_vat_pdf_import.sql, poi carica nuovamente il CSV IVA.');
        }
        $imported = 0; $errors = 0; $skipped = 0;
        $service = new VatService($this->db, $this->organizationId, $this->userId);
        foreach ($rows as $staged) {
            $row = json_decode((string) $staged['normalized_data_json'], true, 512, JSON_THROW_ON_ERROR);
            $registerRaw = mb_strtoupper($this->pick($row, ['register_type', 'registro', 'tipo_registro']) ?: 'SALES');
            $register = str_contains($registerRaw, 'ACQ') || str_contains($registerRaw, 'PUR') ? 'PURCHASES' : (str_contains($registerRaw, 'CORR') ? 'CORRISPETTIVI' : 'SALES');
            $data = [
                'register_type' => $register,
                'document_fiscal_type' => mb_strtoupper($this->pick($row, ['document_fiscal_type', 'fatturapa_type', 'tipo_documento']) ?: ''),
                'movement_date' => $this->dateValue($this->pick($row, ['movement_date', 'data_registrazione', 'data'])),
                'protocol_number' => $this->pick($row, ['protocol_number', 'protocollo', 'numero_registrazione']),
                'document_reference' => $this->pick($row, ['document_reference', 'numero_documento', 'documento']),
                'document_reference_date' => $this->dateValue($this->pick($row, ['document_reference_date', 'data_documento'])),
                'counterparty_name' => $this->pick($row, ['counterparty_name', 'controparte', 'nominativo']),
                'description' => $this->pick($row, ['description', 'descrizione', 'causale']),
                'vat_code' => $this->pick($row, ['vat_code', 'codice_iva', 'aliquota']) ?: 'N/D',
                'vat_rate' => $this->pick($row, ['vat_rate', 'percentuale_iva', 'aliquota_percentuale', 'aliquota']),
                'vat_nature' => $this->pick($row, ['vat_nature', 'natura_iva', 'natura']),
                'taxable_amount' => $this->pick($row, ['taxable_amount', 'imponibile']) ?: 0,
                'vat_amount' => $this->pick($row, ['vat_amount', 'imposta', 'iva']) ?: 0,
                'vat_due_amount' => $this->pick($row, ['vat_due_amount', 'iva_dovuta']),
                'deductible_vat' => $this->pick($row, ['deductible_vat', 'iva_detraibile']),
                'deductibility_percent' => $this->pick($row, ['deductibility_percent', 'percentuale_detraibilita']) ?: 100,
                'operation_type' => mb_strtoupper($this->pick($row, ['operation_type', 'tipo_operazione']) ?: 'DOMESTIC'),
                'collectability' => mb_strtoupper($this->pick($row, ['collectability', 'esigibilita']) ?: 'IMMEDIATE'),
            ];
            $this->db->exec('SAVEPOINT import_vat_row');
            try {
                $data['vat_register_id'] = $this->datevVatRegister($row, $register);
                $sourceKey = mb_strtolower($this->pick($row, ['source_key', 'chiave_origine']) ?: '');
                if ($sourceKey !== '' && !preg_match('/^[a-f0-9]{64}$/', $sourceKey)) {
                    throw new InvalidArgumentException('Chiave origine IVA non valida.');
                }
                if ($sourceKey !== '') {
                    $duplicate = $this->db->prepare("SELECT id FROM vat_movements WHERE organization_id=? AND source_type='DATEV_PDF' AND source_key=? LIMIT 1");
                    $duplicate->execute([$this->organizationId, $sourceKey]);
                    if ($existingId = $duplicate->fetchColumn()) {
                        $this->markRow($staged['id'], 'SKIPPED', 'Riga IVA DATEV già importata.', (int) $existingId);
                        $skipped++;
                        continue;
                    }
                }
                $id = $sourceKey !== '' ? $this->recoverLegacyDatevVatMovement($data) : null;
                if (!$id) $id = $service->saveImported($data);
                $sourceType = $sourceKey !== '' ? 'DATEV_PDF' : 'IMPORT';
                $vatDescription = $this->pick($row, ['vat_description', 'descrizione_iva']);
                $vatLegalReference = $this->pick($row, ['vat_legal_reference', 'riferimento_normativo']);
                $this->db->prepare('UPDATE vat_movements SET source_type=?, source_import_batch_id=?, source_key=?, vat_description=COALESCE(?,vat_description), vat_legal_reference=COALESCE(?,vat_legal_reference) WHERE id=? AND organization_id=?')
                    ->execute([$sourceType, $batchId, $sourceKey ?: null, $vatDescription, $vatLegalReference, $id, $this->organizationId]);
                $this->recordImport($batchId, 'vat_movements', $id, 'CREATE', null);
                $this->markRow($staged['id'], 'IMPORTED', null, $id); $imported++;
            } catch (Throwable $exception) {
                $this->db->exec('ROLLBACK TO SAVEPOINT import_vat_row');
                $this->markRow($staged['id'], 'ERROR', $exception->getMessage()); $errors++;
            }
        }
        return compact('imported', 'errors', 'skipped');
    }

    /** Reconciles rows leaked by the pre-017 importer after its metadata update failed. */
    private function recoverLegacyDatevVatMovement(array $data): ?int
    {
        $description = trim((string)($data['description'] ?? ''));
        if (!str_starts_with($description, 'Storico DATEV')) return null;
        $statement = $this->db->prepare(
            "SELECT id FROM vat_movements
             WHERE organization_id=? AND document_id IS NULL AND source_type='MANUAL' AND source_import_batch_id IS NULL
               AND register_type=? AND movement_date=? AND COALESCE(protocol_number,'')=COALESCE(?,'')
               AND COALESCE(document_reference,'')=COALESCE(?,'') AND COALESCE(counterparty_name,'')=COALESCE(?,'')
               AND COALESCE(description,'')=? AND vat_code=?
               AND ABS(taxable_amount-?)<0.005 AND ABS(vat_amount-?)<0.005
             ORDER BY id LIMIT 1"
        );
        $statement->execute([
            $this->organizationId,$data['register_type'],$data['movement_date'],$data['protocol_number'] ?: null,
            $data['document_reference'] ?: null,$data['counterparty_name'] ?: null,$description,$data['vat_code'],
            $this->decimal($data['taxable_amount'] ?? 0),$this->decimal($data['vat_amount'] ?? 0),
        ]);
        $id = $statement->fetchColumn();
        return $id ? (int)$id : null;
    }

    private function schemaColumnExists(string $table, string $column): bool
    {
        $statement = $this->db->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
        $statement->execute([$table,$column]);
        return (bool)$statement->fetchColumn();
    }

    private function datevVatRegister(array $row, string $registerType): ?int
    {
        $code = mb_strtoupper($this->pick($row, ['register_code', 'codice_sezionale']) ?: '');
        $name = $this->pick($row, ['register_name', 'nome_sezionale']);
        if ($code === '' || $name === '') return null;
        if (!preg_match('/^[A-Z0-9._-]{1,20}$/', $code)) throw new InvalidArgumentException('Codice sezionale DATEV non valido.');
        $find = $this->db->prepare('SELECT id,register_type FROM vat_registers WHERE organization_id=? AND code=?');
        $find->execute([$this->organizationId, $code]);
        if ($existing = $find->fetch()) {
            if ($existing['register_type'] !== $registerType) throw new InvalidArgumentException('Il sezionale DATEV esiste con un tipo registro differente.');
            return (int) $existing['id'];
        }
        $insert = $this->db->prepare('INSERT INTO vat_registers (organization_id,code,name,register_type,prefix,suffix,next_protocol,padding,is_default,active,created_by,updated_by) VALUES (?,?,?,?,\'\',\'\',1,6,0,1,?,?)');
        $insert->execute([$this->organizationId, $code, mb_substr($name, 0, 190), $registerType, $this->userId, $this->userId]);
        return (int) $this->db->lastInsertId();
    }

    private function commitFixedAssets(int $batchId, array $rows): array
    {
        $imported = 0; $errors = 0;
        $service = new AssetService($this->db, $this->organizationId, $this->userId);
        foreach ($rows as $staged) {
            $row = json_decode((string) $staged['normalized_data_json'], true, 512, JSON_THROW_ON_ERROR);
            $this->db->exec('SAVEPOINT import_fixed_asset_row');
            try {
                $cost = $this->importAssetAmount($this->pick($row, ['purchase_cost', 'costo_storico', 'costo'])) ?? 0;
                $civilFund = $this->importAssetAmount($this->pick($row, ['accumulated_depreciation', 'fondo_ammortamento', 'fondo_civile'])) ?? 0;
                $taxFund = $this->importAssetAmount($this->pick($row, ['tax_accumulated_depreciation', 'fondo_ammortamento_fiscale', 'fondo_fiscale'])) ?? $civilFund;
                $civilNet = $this->importAssetAmount($this->pick($row, ['net_book_value', 'valore_netto_contabile', 'residuo_civile'])) ?? ($cost - $civilFund);
                $taxNet = $this->importAssetAmount($this->pick($row, ['tax_net_value', 'valore_netto_fiscale', 'residuo_fiscale'])) ?? ($cost - $taxFund);
                if ($civilFund < 0 || $taxFund < 0 || $civilFund > $cost + .005 || $taxFund > $cost + .005
                    || $civilNet < -.005 || $taxNet < -.005 || abs(($civilFund + $civilNet) - $cost) > .02 || abs(($taxFund + $taxNet) - $cost) > .02) {
                    throw new InvalidArgumentException('Fondi ammortamento e valori netti del cespite non sono coerenti con il costo storico.');
                }
                $id = $service->saveAsset([
                    'asset_code' => $this->pick($row, ['asset_code', 'codice_cespite', 'codice']),
                    'description' => $this->pick($row, ['description', 'descrizione']),
                    'category_id' => $this->importAssetCategoryId($row),
                    'purchase_date' => $this->dateValue($this->pick($row, ['purchase_date', 'data_acquisto', 'data'])),
                    'in_service_date' => $this->dateValue($this->pick($row, ['in_service_date', 'entrata_in_funzione'])),
                    'purchase_cost' => $cost,
                    'residual_value' => $this->pick($row, ['residual_value', 'valore_residuo']) ?: 0,
                    'civil_depreciation_rate' => $this->pick($row, ['civil_depreciation_rate', 'aliquota_civile', 'aliquota']),
                    'tax_depreciation_rate' => $this->pick($row, ['tax_depreciation_rate', 'aliquota_fiscale', 'aliquota']),
                    'first_year_percent' => $this->pick($row, ['first_year_percent', 'percentuale_primo_anno']) ?: 50,
                    'status' => 'ACTIVE',
                ]);
                $this->db->prepare(
                    'UPDATE fixed_assets SET accumulated_depreciation = ?, net_book_value = ?,
                     tax_accumulated_depreciation = ?, tax_net_value = ?, source_import_batch_id = ?, updated_at = NOW()
                     WHERE id = ? AND organization_id = ?'
                )->execute([$civilFund, $civilNet, $taxFund, $taxNet, $batchId, $id, $this->organizationId]);
                $this->recordImport($batchId, 'fixed_assets', $id, 'CREATE', null);
                $this->markRow($staged['id'], 'IMPORTED', null, $id); $imported++;
            } catch (Throwable $exception) {
                $this->db->exec('ROLLBACK TO SAVEPOINT import_fixed_asset_row');
                $this->markRow($staged['id'], 'ERROR', $exception->getMessage()); $errors++;
            }
        }
        return compact('imported', 'errors');
    }

    private function importAssetAmount(?string $value): ?float
    {
        if ($value === null) {
            return null;
        }
        // Accept normalized decimal notation and Italian decimal commas, but
        // reject malformed input instead of silently turning it into zero.
        if (!preg_match('/^[+-]?(?:[0-9]+(?:[.,][0-9]+)?|[0-9]{1,3}(?:\.[0-9]{3})+,[0-9]+)$/D', $value)) {
            throw new InvalidArgumentException('Importo del cespite non valido: controllare costo, fondi e valori netti.');
        }
        return $this->decimal($value);
    }

    private function importAssetCategoryId(array $row): int
    {
        $code = $this->pick($row, ['category_code', 'codice_categoria']);
        $label = $this->pick($row, ['category', 'categoria']);
        if ($code === null && $label === null) {
            throw new InvalidArgumentException('Indicare il codice di una categoria cespite attiva in questa azienda (codice_categoria).');
        }

        // The legacy category column may contain either a code or a label. Do not
        // guess when a label matches more than one category. Explicit codes win.
        $query = $code !== null ? 'code = ?' : '(code = ? OR name = ?)';
        $statement = $this->db->prepare(
            "SELECT id FROM fixed_asset_categories WHERE organization_id = ? AND active = 1 AND {$query} LIMIT 2"
        );
        $statement->execute($code !== null ? [$this->organizationId, $code] : [$this->organizationId, $label, $label]);
        $matches = $statement->fetchAll(PDO::FETCH_COLUMN);
        if (count($matches) > 1) {
            throw new InvalidArgumentException('Categoria cespite ambigua: usare la colonna codice_categoria.');
        }
        if ($matches === []) {
            throw new InvalidArgumentException('Categoria cespite non trovata o non attiva in questa azienda.');
        }
        return (int) $matches[0];
    }

    private function commitBankTransactions(int $batchId, array $rows): array
    {
        $imported = 0; $errors = 0;
        $service = new BankingService($this->db, $this->organizationId, $this->userId);
        foreach ($rows as $staged) {
            $row = json_decode((string) $staged['normalized_data_json'], true, 512, JSON_THROW_ON_ERROR);
            $bankName = trim((string) ($this->pick($row, ['bank_account', 'conto_bancario', 'banca']) ?: ''));
            $bankKey = strtoupper(str_replace(' ', '', (string) ($this->pick($row, ['iban']) ?: $bankName)));
            $find = $this->db->prepare('SELECT id FROM bank_accounts WHERE organization_id = ? AND (REPLACE(iban, \' \', \'\') = ? OR UPPER(name) = ?) LIMIT 1');
            $find->execute([$this->organizationId, $bankKey, mb_strtoupper($bankName)]);
            $bankId = (int) $find->fetchColumn();
            try {
                if (!$bankId) {
                    throw new InvalidArgumentException('Conto bancario non trovato: crearlo prima dell’import.');
                }
                $id = $service->saveTransaction([
                    'bank_account_id' => $bankId,
                    'booking_date' => $this->dateValue($this->pick($row, ['booking_date', 'data_contabile', 'data'])),
                    'value_date' => $this->dateValue($this->pick($row, ['value_date', 'data_valuta'])),
                    'amount' => $this->pick($row, ['amount', 'importo']),
                    'description' => $this->pick($row, ['description', 'descrizione', 'causale']),
                    'counterparty' => $this->pick($row, ['counterparty', 'controparte', 'nominativo']),
                    'reference' => $this->pick($row, ['reference', 'riferimento', 'cro']),
                    'external_id' => $this->pick($row, ['external_id', 'id_movimento']),
                ]);
                $this->db->prepare('UPDATE bank_transactions SET source_import_batch_id = ? WHERE id = ? AND organization_id = ?')->execute([$batchId, $id, $this->organizationId]);
                $this->recordImport($batchId, 'bank_transactions', $id, 'CREATE', null);
                $this->markRow($staged['id'], 'IMPORTED', null, $id); $imported++;
            } catch (Throwable $exception) {
                $this->markRow($staged['id'], 'ERROR', $exception->getMessage()); $errors++;
            }
        }
        return compact('imported', 'errors');
    }

    private function commitFatturaPa(int $batchId, array $rows, string $registrationDate, bool $automaticSdi): array
    {
        $imported = 0; $errors = 0; $skipped = 0;
        $organizationVat = $automaticSdi
            ? $this->italianVatKey($this->db->query('SELECT vat_number FROM organizations WHERE id = ' . $this->organizationId)->fetchColumn())
            : '';
        foreach ($rows as $staged) {
            $savepoint = 'fatturapa_row_' . (int) $staged['id'];
            $this->db->exec('SAVEPOINT ' . $savepoint);
            try {
                $data = json_decode((string) $staged['normalized_data_json'], true, 512, JSON_THROW_ON_ERROR);
                if ($automaticSdi && (($data['document_type'] ?? '') !== 'PURCHASE_INVOICE' || $organizationVat === ''
                    || $this->italianVatKey($data['recipient_vat'] ?? '') !== $organizationVat)) {
                    throw new InvalidArgumentException('La fattura non risulta passiva per la partita IVA di questa azienda. Verifica il destinatario.');
                }
                if (empty($data['number']) || empty($data['document_date']) || empty($data['counterparty_name'])) {
                    throw new InvalidArgumentException('Dati minimi FatturaPA mancanti.');
                }
                if ($registrationDate < (string) $data['document_date']) {
                    throw new InvalidArgumentException(sprintf(
                        'La data di registrazione %s non può precedere la data documento %s.',
                        $registrationDate,
                        $data['document_date'],
                    ));
                }
            $data['counterparty_vat'] = PartyAutomationService::normalizeVat($data['counterparty_vat'] ?? null, (string) ($data['counterparty_country'] ?? 'IT'));
            $partyTable = $data['document_type'] === 'PURCHASE_INVOICE' ? 'suppliers' : 'customers';
            $find = $this->db->prepare("SELECT id FROM {$partyTable} WHERE organization_id = ? AND vat_number = ? LIMIT 1");
            $find->execute([$this->organizationId, $data['counterparty_vat']]);
            $partyId = (int) $find->fetchColumn();
            $newParty = !$partyId;
            if ($newParty) {
                $this->db->prepare("INSERT INTO {$partyTable} (organization_id, business_name, vat_number, tax_code, address, postal_code, city, province, country_code, iban, bank_name, bank_abi, bank_cab, payment_method_code, active, source_import_batch_id, created_by, updated_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, NOW(), NOW())")
                    ->execute([$this->organizationId, $data['counterparty_name'], $data['counterparty_vat'] ?: null,
                        $data['counterparty_tax_code'] ?: null, $data['counterparty_address'] ?: null, $data['counterparty_postal_code'] ?: null,
                        $data['counterparty_city'] ?: null, $data['counterparty_province'] ?: null, $data['counterparty_country'] ?: 'IT',
                        $data['bank_iban'] ?: null, $data['bank_name'] ?: null, $data['bank_abi'] ?: null, $data['bank_cab'] ?: null,
                        $data['payment_method_code'] ?: null, $batchId, $this->userId, $this->userId]);
                $partyId = (int) $this->db->lastInsertId();
                $this->recordImport($batchId, $partyTable, $partyId, 'CREATE', null);
            }
            $partyPrefix = $partyTable === 'suppliers' ? 'FOR-' : 'CLI-';
            if (!$automaticSdi || $newParty) $this->db->prepare(
                "UPDATE {$partyTable} SET code = CONCAT(?, LPAD(id, 8, '0')), updated_at = NOW()"
                . " WHERE id = ? AND organization_id = ? AND (code IS NULL OR TRIM(code) = '')"
            )->execute([$partyPrefix, $partyId, $this->organizationId]);
            $externalKey = hash('sha256', implode('|', [$data['issuer_vat'], $data['recipient_vat'], $data['document_date'], $data['number'], $data['fatturapa_type'], $data['total']]));
            $summaries = is_array($data['vat_summaries'] ?? null) ? $data['vat_summaries'] : [];
            $taxable = $summaries !== []
                ? round(array_sum(array_map(static fn (array $row): float => (float) ($row['taxable'] ?? 0), $summaries)), 2)
                : round(array_sum(array_column($data['lines'], 'taxable_amount')), 2);
            $vat = $summaries !== []
                ? round(array_sum(array_map(static fn (array $row): float => (float) ($row['vat'] ?? 0), $summaries)), 2)
                : round(array_sum(array_column($data['lines'], 'vat_amount')), 2);
            $sourceTotal = round((float) ($data['total'] ?? 0), 2);
            $reverseAmounts = $taxable < 0 || (abs($taxable) < 0.005 && ($vat < 0 || $sourceTotal < 0));
            if ($reverseAmounts) {
                foreach ($data['lines'] as &$line) {
                    foreach (['unit_price', 'taxable_amount', 'vat_amount'] as $field) {
                        $line[$field] = -(float) ($line[$field] ?? 0);
                    }
                }
                unset($line);
            }
            $taxable = abs($taxable);
            $vat = abs($vat);
            $total = abs($sourceTotal !== 0.0 ? $sourceTotal : round($taxable + $vat, 2));

            $find = $this->db->prepare('SELECT * FROM documents WHERE organization_id = ? AND external_key = ? LIMIT 1');
            $find->execute([$this->organizationId, $externalKey]);
            $existing = $find->fetch();
            if (!$existing) {
                $find = $this->db->prepare(
                    'SELECT * FROM documents
                     WHERE organization_id = ? AND document_type = ? AND fiscal_year = ?
                       AND number = ? AND counterparty_id = ? LIMIT 1'
                );
                $find->execute([
                    $this->organizationId, $data['document_type'], (int) substr($data['document_date'], 0, 4),
                    $data['number'], $partyId,
                ]);
                $existing = $find->fetch();
            }
            $status = $data['document_type'] === 'PURCHASE_INVOICE' ? 'RECEIVED' : 'ISSUED';
            if ($existing) {
                if ((string) $existing['document_date'] !== (string) $data['document_date']
                    || abs(abs((float) $existing['total']) - $total) > 0.02) {
                    throw new InvalidArgumentException(sprintf(
                        'Il documento %s esiste già per la stessa controparte, ma data o totale non coincidono. Verifica il documento #%d.',
                        $data['number'],
                        (int) $existing['id'],
                    ));
                }
                $entry = $this->db->prepare(
                    "SELECT id FROM journal_entries
                     WHERE organization_id = ? AND source_type = 'DOCUMENT' AND source_id = ? LIMIT 1"
                );
                $entry->execute([$this->organizationId, (int) $existing['id']]);
                $hasJournal = (bool) $entry->fetchColumn();
                if ($automaticSdi) {
                    if (!$hasJournal) {
                        throw new InvalidArgumentException('Documento già presente ma non contabilizzato: verifica il lotto prima di completarlo.');
                    }
                    $this->markRow($staged['id'], 'SKIPPED', 'Documento già contabilizzato: nessuna modifica automatica.', (int) $existing['id']);
                    $this->db->exec('RELEASE SAVEPOINT ' . $savepoint);
                    $skipped++;
                    continue;
                }
                if ($hasJournal) {
                    $existingRegistrationDate = (string) ($existing['registration_date'] ?: $existing['document_date']);
                    if ($existingRegistrationDate !== $registrationDate) {
                        $this->recordImport($batchId, 'documents', (int) $existing['id'], 'UPDATE', $existing);
                        $this->db->prepare(
                            'UPDATE documents SET external_key = ?, source_import_batch_id = ?,
                                sdi_id = COALESCE(?, sdi_id), sdi_received_at = COALESCE(?, sdi_received_at),
                                updated_by = ?, updated_at = NOW()
                             WHERE id = ? AND organization_id = ?'
                        )->execute([$externalKey, $batchId, $data['sdi_id'] ?: null, $data['sdi_received_at'] ?: null,
                            $this->userId, (int) $existing['id'], $this->organizationId]);
                        (new AccountingService($this->db, $this->organizationId, $this->userId))
                            ->changeDocumentRegistrationDate((int) $existing['id'], $registrationDate);
                        (new ReceivablesService($this->db, $this->organizationId, $this->userId))
                            ->syncDocumentById((int) $existing['id']);
                        $this->markRow($staged['id'], 'IMPORTED', 'Documento già presente: data, prima nota e IVA riallineate.', (int) $existing['id']);
                        $this->db->exec('RELEASE SAVEPOINT ' . $savepoint);
                        $imported++;
                        continue;
                    }
                    $this->db->prepare(
                        'UPDATE documents SET external_key = ?, source_import_batch_id = ?,
                            sdi_id = COALESCE(?, sdi_id), sdi_received_at = COALESCE(?, sdi_received_at),
                            updated_by = ?, updated_at = NOW()
                         WHERE id = ? AND organization_id = ?'
                    )->execute([$externalKey, $batchId, $data['sdi_id'] ?: null, $data['sdi_received_at'] ?: null,
                        $this->userId, (int) $existing['id'], $this->organizationId]);
                    $this->markRow($staged['id'], 'SKIPPED', 'Documento già importato e presente in prima nota.', (int) $existing['id']);
                    $this->db->exec('RELEASE SAVEPOINT ' . $savepoint);
                    $skipped++;
                    continue;
                }

                $this->recordImport($batchId, 'documents', (int) $existing['id'], 'UPDATE', $existing);
                $this->db->prepare(
                    'UPDATE documents SET registration_date = ?, due_date = ?, counterparty_name = ?, currency = ?,
                        taxable_total = ?, vat_total = ?, withholding_total = ?, withholding_type = ?, withholding_rate = ?,
                        withholding_taxable_percent = 100, withholding_cause = ?, total = ?, balance_due = ?, status = ?,
                        fatturapa_type = ?, payment_method_code = ?, bank_name = ?, bank_abi = ?, bank_cab = ?, bank_iban = ?,
                        sdi_id = COALESCE(?, sdi_id), sdi_received_at = COALESCE(?, sdi_received_at),
                        external_key = ?, source_import_batch_id = ?, updated_by = ?, updated_at = NOW()
                     WHERE id = ? AND organization_id = ?'
                )->execute([
                    $registrationDate, $data['due_date'] ?: null, $data['counterparty_name'], $data['currency'],
                    $taxable, $vat, $data['withholding_amount'] ?: 0, $data['withholding_type'] ?: null,
                    $data['withholding_rate'] ?: 0, $data['withholding_cause'] ?: null, $total,
                    round($total - (float) ($data['withholding_amount'] ?? 0), 2), $status,
                    $data['fatturapa_type'], $data['payment_method_code'] ?: null, $data['bank_name'] ?: null,
                    $data['bank_abi'] ?: null, $data['bank_cab'] ?: null, $data['bank_iban'] ?: null,
                    $data['sdi_id'] ?: null, $data['sdi_received_at'] ?: null,
                    $externalKey, $batchId, $this->userId, (int) $existing['id'], $this->organizationId,
                ]);
                $documentId = (int) $existing['id'];
                $this->replaceFatturaPaLines($documentId, $data['lines']);
                $this->replaceFatturaPaSchedules(
                    $documentId,
                    is_array($data['payment_schedules'] ?? null) ? $data['payment_schedules'] : [],
                    round(max(0, $total - (float) ($data['withholding_amount'] ?? 0)), 2),
                    (string) $data['document_date'],
                    $data['payment_method_code'] ?? null,
                    $data['bank_iban'] ?? null,
                );
                (new AccountingService($this->db, $this->organizationId, $this->userId))->postDocument($documentId);
                (new ReceivablesService($this->db, $this->organizationId, $this->userId))->syncDocumentById($documentId);
                $this->markRow($staged['id'], 'IMPORTED', 'Documento esistente completato con prima nota, IVA e scadenza.', $documentId);
                $imported++;
                $this->db->exec('RELEASE SAVEPOINT ' . $savepoint);
                continue;
            }
            $this->db->prepare(
                'INSERT INTO documents (organization_id, document_type, number, fiscal_year, document_date, registration_date, sdi_id, sdi_received_at, due_date, counterparty_type, counterparty_id, counterparty_name, currency, taxable_total, vat_total, withholding_total, withholding_type, withholding_rate, withholding_taxable_percent, withholding_cause, total, balance_due, status, fatturapa_type, payment_method_code, bank_name, bank_abi, bank_cab, bank_iban, external_key, source_import_batch_id, created_by, updated_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 100, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())'
            )->execute([$this->organizationId, $data['document_type'], $data['number'], (int) substr($data['document_date'], 0, 4), $data['document_date'], $registrationDate,
                $data['sdi_id'] ?: null, $data['sdi_received_at'] ?: null, $data['due_date'] ?: null,
                $partyTable === 'suppliers' ? 'SUPPLIER' : 'CUSTOMER', $partyId, $data['counterparty_name'], $data['currency'], $taxable, $vat,
                $data['withholding_amount'] ?: 0, $data['withholding_type'] ?: null, $data['withholding_rate'] ?: 0, $data['withholding_cause'] ?: null,
                $total, round($total - (float) ($data['withholding_amount'] ?? 0), 2), $status, $data['fatturapa_type'], $data['payment_method_code'] ?: null,
                $data['bank_name'] ?: null, $data['bank_abi'] ?: null, $data['bank_cab'] ?: null, $data['bank_iban'] ?: null,
                $externalKey, $batchId, $this->userId, $this->userId]);
            $documentId = (int) $this->db->lastInsertId();
            $this->replaceFatturaPaLines($documentId, $data['lines']);
            $this->replaceFatturaPaSchedules(
                $documentId,
                is_array($data['payment_schedules'] ?? null) ? $data['payment_schedules'] : [],
                round(max(0, $total - (float) ($data['withholding_amount'] ?? 0)), 2),
                (string) $data['document_date'],
                $data['payment_method_code'] ?? null,
                $data['bank_iban'] ?? null,
            );
            (new AccountingService($this->db, $this->organizationId, $this->userId))->postDocument($documentId);
            (new ReceivablesService($this->db, $this->organizationId, $this->userId))->syncDocumentById($documentId);
            $this->recordImport($batchId, 'documents', $documentId, 'CREATE', null);
            $this->markRow($staged['id'], 'IMPORTED', null, $documentId); $imported++;
                $this->db->exec('RELEASE SAVEPOINT ' . $savepoint);
            } catch (Throwable $exception) {
                $this->db->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $this->db->exec('RELEASE SAVEPOINT ' . $savepoint);
                $this->markRow((int) $staged['id'], 'ERROR', $exception->getMessage());
                $errors++;
            }
        }
        return compact('imported', 'skipped', 'errors');
    }

    private function replaceFatturaPaLines(int $documentId, array $lines): void
    {
        $document = $this->db->prepare('SELECT document_type FROM documents WHERE id = ? AND organization_id = ?');
        $document->execute([$documentId, $this->organizationId]);
        $documentType = (string) $document->fetchColumn();
        $this->db->prepare('DELETE FROM document_lines WHERE organization_id = ? AND document_id = ?')
            ->execute([$this->organizationId, $documentId]);
        $insert = $this->db->prepare(
            'INSERT INTO document_lines
             (organization_id, document_id, line_number, description, quantity, unit, unit_price, discount_percent,
              taxable_amount, vat_code, vat_rate, vat_nature, vat_description, vat_legal_reference,
              vat_reverse_charge, vat_split_payment, vat_fatturapa_type, deductible_percent,
              purchase_classification, vat_article_review_required, vat_amount, total_amount, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())'
        );
        foreach ($lines as $index => $line) {
            $article = $this->resolveImportedVatArticle($documentType, (float) $line['vat_rate'], (string) ($line['vat_nature'] ?? ''));
            $insert->execute([
                $this->organizationId, $documentId, $index + 1, $line['description'], $line['quantity'], $line['unit'],
                $line['unit_price'], $line['taxable_amount'], $article['code'] ?? null, $line['vat_rate'], $line['vat_nature'],
                $article['description'] ?? null, $article['legal_reference'] ?? null,
                (int) ($article['reverse_charge'] ?? 0), (int) ($article['split_payment'] ?? 0), $article['fatturapa_type'] ?? null,
                (float) ($article['deductible_percent'] ?? 100), $this->purchaseClassificationForVatRegime((string) ($article['vat_regime'] ?? '')),
                $article ? 0 : 1, $line['vat_amount'],
                round((float) $line['taxable_amount'] + (float) $line['vat_amount'], 2),
            ]);
        }
    }

    private function resolveImportedVatArticle(string $documentType, float $rate, string $nature): ?array
    {
        $scope = $documentType === 'PURCHASE_INVOICE' ? 'PURCHASES' : 'SALES';
        $nature = mb_strtoupper(trim($nature));
        $statement = $this->db->prepare(
            'SELECT * FROM vat_codes WHERE organization_id = ? AND active = 1 AND operation_scope IN (\'BOTH\', ?)
             AND rate = ? AND COALESCE(nature, \'\') = ? ORDER BY code LIMIT 2'
        );
        $statement->execute([$this->organizationId, $scope, round($rate, 2), $nature]);
        $matches = $statement->fetchAll();
        return count($matches) === 1 ? $matches[0] : null;
    }

    private function purchaseClassificationForVatRegime(string $regime): string
    {
        $value = mb_strtoupper($regime);
        return match (true) {
            str_contains($value, 'AMMORTIZZ') => 'DEPRECIABLE_ASSET',
            str_contains($value, 'LEASING') => 'LEASING',
            str_contains($value, 'RIVENDIT') => 'RESALE',
            str_contains($value, 'STRUMENTAL') => 'NON_DEPRECIABLE_ASSET',
            default => 'ORDINARY',
        };
    }

    private function replaceFatturaPaSchedules(
        int $documentId,
        array $schedules,
        float $netPayable,
        string $documentDate,
        ?string $defaultMethod,
        ?string $defaultIban,
    ): void {
        $normalized = [];
        foreach ($schedules as $schedule) {
            $amount = round(abs((float) ($schedule['amount'] ?? 0)), 2);
            $dueDate = $this->dateValue((string) ($schedule['due_date'] ?? '')) ?: $documentDate;
            if ($amount <= .005) {
                continue;
            }
            $normalized[] = [
                'due_date' => $dueDate,
                'amount' => $amount,
                'payment_method_code' => trim((string) ($schedule['payment_method_code'] ?? '')) ?: $defaultMethod,
                'iban' => trim((string) ($schedule['iban'] ?? '')) ?: $defaultIban,
            ];
        }
        $scheduled = round(array_sum(array_column($normalized, 'amount')), 2);
        if ($normalized === [] || abs($scheduled - $netPayable) > .02) {
            $normalized = $netPayable > .005 ? [[
                'due_date' => $normalized[0]['due_date'] ?? $documentDate,
                'amount' => $netPayable,
                'payment_method_code' => $normalized[0]['payment_method_code'] ?? $defaultMethod,
                'iban' => $normalized[0]['iban'] ?? $defaultIban,
            ]] : [];
        }

        $this->db->prepare('DELETE FROM payment_schedules WHERE organization_id = ? AND document_id = ?')
            ->execute([$this->organizationId, $documentId]);
        $insert = $this->db->prepare(
            'INSERT INTO payment_schedules
             (organization_id, document_id, installment_number, due_date, amount, paid_amount, status, payment_method_code, iban, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?, NOW(), NOW())'
        );
        foreach ($normalized as $index => $schedule) {
            $insert->execute([
                $this->organizationId, $documentId, $index + 1, $schedule['due_date'], $schedule['amount'],
                $schedule['due_date'] < date('Y-m-d') ? 'OVERDUE' : 'OPEN',
                $schedule['payment_method_code'], $schedule['iban'],
            ]);
        }
        $firstDueDate = $normalized === [] ? null : min(array_column($normalized, 'due_date'));
        $this->db->prepare('UPDATE documents SET due_date = ?, balance_due = ?, updated_at = NOW() WHERE id = ? AND organization_id = ?')
            ->execute([$firstDueDate, $netPayable, $documentId, $this->organizationId]);
    }

    private function insertStagedRow(int $batchId, int $fileId, int $rowNumber, array $raw, array $normalized): void
    {
        $statement = $this->db->prepare('INSERT INTO import_rows (organization_id, batch_id, source_file_id, source_row_number, raw_data_json, normalized_data_json, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, \'STAGED\', NOW(), NOW())');
        $statement->execute([$this->organizationId, $batchId, $fileId, $rowNumber, json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }

    private function registrationDate(string $value): string
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', trim($value));
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new InvalidArgumentException('La data di registrazione delle fatture non è valida.');
        }
        return $date->format('Y-m-d');
    }

    private function refreshCounters(int $batchId, string $status): void
    {
        $statement = $this->db->prepare('SELECT COUNT(*) FROM import_rows WHERE batch_id = ? AND organization_id = ?');
        $statement->execute([$batchId, $this->organizationId]);
        $count = (int) $statement->fetchColumn();
        $this->db->prepare('UPDATE import_batches SET status = ?, total_rows = ?, valid_rows = ?, updated_at = NOW() WHERE id = ? AND organization_id = ?')
            ->execute([$status, $count, $count, $batchId, $this->organizationId]);
    }

    private function batch(int $batchId, bool $forUpdate): array
    {
        $statement = $this->db->prepare('SELECT * FROM import_batches WHERE id = ? AND organization_id = ?' . ($forUpdate ? ' FOR UPDATE' : ''));
        $statement->execute([$batchId, $this->organizationId]);
        $batch = $statement->fetch();
        return $batch ?: throw new InvalidArgumentException('Lotto di importazione non trovato.');
    }

    private function markRow(int $rowId, string $status, ?string $error = null, ?int $entityId = null): void
    {
        $this->db->prepare('UPDATE import_rows SET status = ?, error_message = ?, imported_entity_id = ?, updated_at = NOW() WHERE id = ? AND organization_id = ?')
            ->execute([$status, $error ? mb_substr($error, 0, 2000) : null, $entityId, $rowId, $this->organizationId]);
    }

    private function recordImport(int $batchId, string $table, int $entityId, string $operation, ?array $before): void
    {
        $this->db->prepare('INSERT INTO import_records (organization_id, batch_id, entity_type, entity_id, operation, before_data_json, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())')
            ->execute([$this->organizationId, $batchId, $table, $entityId, $operation, $before ? json_encode($before, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null]);
    }

    private function pick(array $row, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $row) && trim((string) $row[$key]) !== '') {
                return trim((string) $row[$key]);
            }
        }
        return null;
    }

    private function restorableColumns(string $table): array
    {
        return match ($table) {
            'customers', 'suppliers' => ['code', 'business_name', 'vat_number', 'tax_code', 'sdi_code', 'pec', 'email', 'phone', 'address', 'postal_code', 'city', 'province', 'country_code', 'iban', 'bank_name', 'bank_abi', 'bank_cab', 'payment_terms', 'payment_days', 'payment_month_end', 'payment_method_code', 'active'],
            'chart_of_accounts' => ['code', 'name', 'account_type', 'normal_balance', 'parent_id', 'classification_code', 'statement_section', 'tax_mapping_code', 'is_postable', 'active'],
            'vat_codes' => ['code', 'description', 'rate', 'nature', 'legal_reference', 'deductible_percent', 'operation_scope', 'nature_description', 'taxability', 'vat_regime', 'margin_scheme', 'territoriality', 'reverse_charge', 'split_payment', 'fatturapa_type', 'source_system', 'source_status', 'active'],
            'documents' => ['registration_date', 'sdi_id', 'sdi_received_at', 'due_date', 'counterparty_name', 'currency', 'taxable_total', 'vat_total', 'withholding_total', 'withholding_type', 'withholding_rate', 'withholding_taxable_percent', 'withholding_cause', 'total', 'balance_due', 'status', 'fatturapa_type', 'payment_method_code', 'bank_name', 'bank_abi', 'bank_cab', 'bank_iban', 'external_key', 'source_import_batch_id'],
            default => [],
        };
    }

    private function detectDelimiter(string $sample): string
    {
        $counts = [';' => substr_count($sample, ';'), ',' => substr_count($sample, ','), "\t" => substr_count($sample, "\t"), '|' => substr_count($sample, '|')];
        arsort($counts);
        return (string) array_key_first($counts);
    }

    private function normalizeHeader(mixed $header): string
    {
        $header = mb_strtolower(trim((string) $header));
        $header = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $header) ?: $header;
        $header = preg_replace('/[^a-z0-9]+/', '_', $header) ?: '';
        return trim($header, '_') ?: 'colonna';
    }

    private function xpathOne(SimpleXMLElement $xml, string $path): ?SimpleXMLElement
    {
        $result = $xml->xpath($path) ?: [];
        return $result[0] ?? null;
    }

    private function xpathText(?SimpleXMLElement $xml, string $path): string
    {
        if (!$xml) {
            return '';
        }
        $result = $xml->xpath($path) ?: [];
        return isset($result[0]) ? trim((string) $result[0]) : '';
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

    private function booleanValue(mixed $value): int
    {
        return in_array(mb_strtoupper(trim((string) $value)), ['1', 'TRUE', 'VERO', 'SI', 'SÌ', 'YES', 'Y'], true) ? 1 : 0;
    }

    private function dateValue(?string $value): ?string
    {
        if (!$value) {
            return null;
        }
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'Ymd'] as $format) {
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $value);
            if ($date) {
                return $date->format('Y-m-d');
            }
        }
        return null;
    }

    private function uuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
