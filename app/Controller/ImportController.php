<?php

declare(strict_types=1);

namespace Luna\Controller;

use Luna\Core\Auth;
use Luna\Core\Env;
use Luna\Service\ImportService;
use Luna\Service\InboundInvoiceService;
use Throwable;

final class ImportController extends BaseController
{
    public function index(): never
    {
        $this->guard();
        $this->requireRoles(['OWNER', 'ADMIN', 'ACCOUNTANT']);
        $statement = $this->db->prepare('SELECT * FROM import_batches WHERE organization_id = ? ORDER BY id DESC LIMIT 100');
        $statement->execute([Auth::organizationId()]);
        $batches = $statement->fetchAll();
        $this->view->render('imports/index', compact('batches') + ['title' => 'Importazioni e fatture passive']);
    }

    public function upload(): never
    {
        $this->guard();
        $this->requireRoles(['OWNER', 'ADMIN', 'ACCOUNTANT']);
        $service = $this->service();
        $id = $service->upload($_FILES['import_file'] ?? [], (string) ($_POST['import_type'] ?? ''), Env::int('IMPORT_MAX_BYTES', 52428800));
        $this->audit('UPLOAD', 'import_batches', $id, ['type' => $_POST['import_type'] ?? null]);
        $this->redirect('/imports/' . $id, 'File caricato e analizzato. Verifica l’anteprima prima di confermare.');
    }

    public function pullInvoices(): never
    {
        $this->guard();$this->requireRoles(['OWNER','ADMIN','ACCOUNTANT']);
        try {
            $remote=new InboundInvoiceService($this->db,Auth::organizationId());
            $files=$remote->receive();
            $id=$this->service()->ingestRemoteInvoices($files,Env::int('IMPORT_MAX_BYTES',52428800));
            $remote->acknowledge($files);
            $this->audit('RECEIVE','import_batches',$id,['source'=>'EINVOICE','files'=>count($files)]);
            $this->redirect('/imports/'.$id,'Fatture ricevute dall’endpoint. Verifica l’anteprima e conferma l’importazione.');
        } catch (Throwable $exception) {
            if ($exception instanceof \InvalidArgumentException && $exception->getMessage() === 'L’endpoint non ha restituito nuove fatture XML.') {
                $this->redirect('/imports', 'Nessuna nuova fattura da ricevere. I lotti già acquisiti restano disponibili qui sotto.', 'info');
            }
            $this->redirect('/imports', 'Ricezione non completata: ' . $exception->getMessage(), 'error');
        }
    }

    public function preview(string $id): never
    {
        $this->guard();
        $this->requireRoles(['OWNER', 'ADMIN', 'ACCOUNTANT']);
        $statement = $this->db->prepare('SELECT * FROM import_batches WHERE id = ? AND organization_id = ?');
        $statement->execute([(int) $id, Auth::organizationId()]);
        $batch = $statement->fetch();
        if (!$batch) {
            $this->redirect('/imports', 'Lotto non trovato.', 'error');
        }
        if ($batch['import_type'] === 'datev_koinos') $this->datevPreview($batch);
        $statement = $this->db->prepare('SELECT source_row_number, normalized_data_json, status, error_message, imported_entity_id FROM import_rows WHERE batch_id = ? AND organization_id = ? ORDER BY source_file_id, source_row_number LIMIT 100');
        $statement->execute([(int) $id, Auth::organizationId()]);
        $rows = $statement->fetchAll();
        foreach ($rows as &$row) {
            $row['data'] = json_decode((string) $row['normalized_data_json'], true) ?: [];
        }
        unset($row);
        $proposedRegistrationDate = substr((string) ($batch['created_at'] ?? ''), 0, 10) ?: date('Y-m-d');
        if ($batch['import_type'] === 'fatturapa' && in_array($batch['status'], ['COMPLETED', 'COMPLETED_WITH_ERRORS'], true)) {
            $dates = $this->db->prepare(
                'SELECT MIN(registration_date) AS first_date, MAX(registration_date) AS last_date
                 FROM documents WHERE organization_id = ? AND source_import_batch_id = ?'
            );
            $dates->execute([Auth::organizationId(), (int) $id]);
            $range = $dates->fetch() ?: [];
            if (!empty($range['first_date']) && $range['first_date'] === $range['last_date']) {
                $proposedRegistrationDate = (string) $range['first_date'];
            }
        }
        $this->view->render('imports/preview', compact('batch', 'rows', 'proposedRegistrationDate') + ['title' => 'Anteprima import #' . $id]);
    }

    public function commit(string $id): never
    {
        $this->guard();
        $this->requireRoles(['OWNER', 'ADMIN', 'ACCOUNTANT']);
        $check = $this->db->prepare('SELECT import_type FROM import_batches WHERE id=? AND organization_id=?');
        $check->execute([(int)$id, Auth::organizationId()]);
        if ($check->fetchColumn() === 'datev_koinos' && ($_POST['confirm_destination'] ?? '') !== '1') {
            $this->redirect('/imports/' . (int)$id, 'Conferma l’azienda destinataria e il backup prima di acquisire i dati.', 'error');
        }
        $result = $this->service()->commit(
            (int) $id,
            isset($_POST['registration_date']) ? (string) $_POST['registration_date'] : null,
        );
        $this->audit('COMMIT', 'import_batches', (int) $id, $result);
        if (array_key_exists('references', $result)) {
            $this->redirect('/imports/' . (int)$id, sprintf('Acquisizione: %d applicati, %d di riferimento, %d da completare o riconciliare, %d già presenti, %d errori. Non equivale al completamento della migrazione contabile.', $result['applied'], $result['references'], $result['pending'], $result['skipped'], $result['errors']), ($result['errors'] || $result['pending']) ? 'warning' : 'success');
        }
        $skipped = (int) ($result['skipped'] ?? 0);
        $this->redirect('/imports/' . $id, sprintf(
            'Importazione conclusa: %d righe importate, %d già presenti, %d errori.',
            $result['imported'], $skipped, $result['errors'],
        ), $result['errors'] ? 'warning' : 'success');
    }

    public function rollback(string $id): never
    {
        $this->guard();
        $this->requireRoles(['OWNER', 'ADMIN']);
        $count = $this->service()->rollback((int) $id);
        $this->audit('ROLLBACK', 'import_batches', (int) $id, ['records' => $count]);
        $this->redirect('/imports/' . $id, sprintf('Rollback completato: %d record ripristinati o rimossi.', $count));
    }

    public function registrationDate(string $id): never
    {
        $this->guard();
        $this->requireRoles(['OWNER', 'ADMIN', 'ACCOUNTANT']);
        try {
            $result = $this->service()->changeFatturaPaRegistrationDate(
                (int) $id,
                (string) ($_POST['registration_date'] ?? ''),
            );
            $this->audit('REGISTRATION_DATE_CHANGE', 'import_batches', (int) $id, $result);
            $this->redirect('/imports/' . (int) $id, sprintf(
                'Data di registrazione aggiornata su %d documenti del lotto. Prima nota e IVA sono state riallineate.',
                $result['updated'],
            ));
        } catch (Throwable $exception) {
            $this->redirect('/imports/' . (int) $id, 'Date non modificate: ' . $exception->getMessage(), 'error');
        }
    }

    public function sdiMetadata(string $id): never
    {
        $this->guard();
        $this->requireRoles(['OWNER', 'ADMIN', 'ACCOUNTANT']);
        try {
            $result = $this->service()->backfillFatturaPaSdiMetadata((int) $id);
            $this->audit('SDI_METADATA_BACKFILL', 'import_batches', (int) $id, $result);
            $this->redirect('/imports/' . (int) $id, sprintf(
                'Metadati SdI recuperati: %d fatture abbinate, %d documenti aggiornati.',
                $result['matched'],
                $result['updated'],
            ));
        } catch (Throwable $exception) {
            $this->redirect('/imports/' . (int) $id, 'Metadati SdI non aggiornati: ' . $exception->getMessage(), 'error');
        }
    }

    private function service(): ImportService
    {
        return new ImportService($this->db, Auth::organizationId(), Auth::id(), $this->config['app']['storage_path']);
    }

    private function datevPreview(array $batch): never
    {
        $org = Auth::organizationId();
        $kind = (string)($_GET['kind'] ?? '');
        $search = trim((string)($_GET['q'] ?? ''));
        $page = max(1, (int)($_GET['page'] ?? 1));
        $where = 'r.batch_id=? AND r.organization_id=?'; $params = [$batch['id'], $org];
        if (isset(\Luna\Service\DatevKoinosReader::LABELS[$kind])) {
            $where .= " AND JSON_UNQUOTE(JSON_EXTRACT(r.normalized_data_json,'$.kind'))=?"; $params[] = $kind;
        }
        if ($search !== '') { $where .= ' AND r.normalized_data_json LIKE ?'; $params[] = '%' . $search . '%'; }
        $q = $this->db->prepare('SELECT COUNT(*) FROM import_rows r WHERE ' . $where);
        $q->execute($params); $total = (int)$q->fetchColumn();
        $pages = max(1, (int)ceil($total / 50)); $page = min($page, $pages); $offset = ($page - 1) * 50;
        $q = $this->db->prepare('SELECT r.*,f.filename FROM import_rows r JOIN import_files f ON f.id=r.source_file_id AND f.organization_id=r.organization_id WHERE ' . $where . ' ORDER BY r.source_file_id,r.source_row_number,r.id LIMIT 50 OFFSET ' . $offset);
        $q->execute($params); $rows = $q->fetchAll();
        foreach ($rows as &$row) $row['data'] = json_decode($row['normalized_data_json'],true) ?: [];
        unset($row);
        $q=$this->db->prepare('SELECT id,filename,file_size,stored_relative_path FROM import_files WHERE batch_id=? AND organization_id=? ORDER BY id');
        $q->execute([$batch['id'],$org]); $files=$q->fetchAll();
        $q=$this->db->prepare('SELECT record_kind,application_status,COUNT(*) AS total FROM datev_reference_records WHERE batch_id=? AND organization_id=? GROUP BY record_kind,application_status ORDER BY record_kind,application_status');
        $q->execute([$batch['id'],$org]); $summary=$q->fetchAll();
        $q=$this->db->prepare('SELECT business_name,vat_number FROM organizations WHERE id=?'); $q->execute([$org]); $destination=$q->fetch();
        $this->view->render('imports/datev-preview',compact('batch','rows','files','summary','destination','kind','search','page','pages','total')+['title'=>'Acquisizione Koinos #'.$batch['id']]);
    }

    public function download(string $id): never
    {
        $this->guard(); $this->requireRoles(['OWNER','ADMIN','ACCOUNTANT']);
        $q=$this->db->prepare('SELECT * FROM import_files WHERE id=? AND organization_id=?');
        $q->execute([(int)$id,Auth::organizationId()]); $file=$q->fetch();
        $root=realpath($this->config['app']['storage_path'].'/imports');
        $path=$file && $root && !empty($file['stored_relative_path']) ? realpath($root.'/'.$file['stored_relative_path']) : false;
        $stream = $path && str_starts_with($path,$root.DIRECTORY_SEPARATOR) && is_file($path)
            ? $this->verifiedDownload($path, (int) $file['file_size'], (string) $file['checksum_sha256'])
            : null;
        if ($stream === null) {
            $this->redirect('/imports','Originale non disponibile o integrità non verificata.','error');
        }
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="originale.'.preg_replace('/[^a-z0-9]/i','',pathinfo($file['filename'],PATHINFO_EXTENSION)).'"; filename*=UTF-8\'\''.rawurlencode($file['filename']));
        header('X-Content-Type-Options: nosniff'); header('Cache-Control: private, no-store');
        header('Content-Length: '.$file['file_size']);
        fpassthru($stream);
        fclose($stream);
        exit;
    }

    /** @return resource|null A private stream containing exactly the verified bytes. */
    private function verifiedDownload(string $path, int $size, string $checksum)
    {
        if ($size < 0 || !preg_match('/^[a-f0-9]{64}$/D', $checksum)) {
            return null;
        }
        $source = @fopen($path, 'rb');
        if ($source === false) {
            return null;
        }
        $copy = @fopen('php://temp/maxmemory:1048576', 'w+b');
        if ($copy === false) {
            fclose($source);
            return null;
        }
        $valid = false;
        try {
            $digest = hash_init('sha256');
            $remaining = $size;
            while ($remaining > 0) {
                $chunk = @fread($source, min(65536, $remaining));
                if ($chunk === false || $chunk === '' || @fwrite($copy, $chunk) !== strlen($chunk)) {
                    return null;
                }
                hash_update($digest, $chunk);
                $remaining -= strlen($chunk);
            }
            // Validate and serve the same bytes; do not reopen the path after hashing.
            if (@fread($source, 1) !== '' || !feof($source) || !hash_equals($checksum, hash_final($digest)) || !rewind($copy)) {
                return null;
            }
            $valid = true;
            return $copy;
        } finally {
            fclose($source);
            if (!$valid) {
                fclose($copy);
            }
        }
    }

    private function guard(): void
    {
        $this->requireFeature('imports');
    }
}
