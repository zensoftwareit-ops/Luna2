<?php

declare(strict_types=1);

namespace Luna\Service;

use DateTimeImmutable;
use InvalidArgumentException;
use Luna\Core\SystemHealth;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class VehicleService
{
    public const MAX_FILE_BYTES = 5 * 1024 * 1024;
    private const FILE_TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    public function __construct(private readonly PDO $db, private readonly int $org, private readonly int $actor)
    {
    }

    public function listing(string $query, bool $archived, int $page): array
    {
        $search = '%' . mb_substr($query, 0, 100) . '%';
        $plate = '%' . preg_replace('/[^A-Z0-9]/', '', strtoupper($query)) . '%';
        $offset = (max(1, min(100000, $page)) - 1) * 50;
        return $this->rows(
            "SELECT v.*, (SELECT COUNT(*) FROM vehicle_tasks t WHERE t.organization_id = v.organization_id
                AND t.vehicle_id = v.id AND t.completed_date IS NULL AND (t.due_date <= ?
                    OR (t.due_km IS NOT NULL AND t.due_km <= v.odometer_km))) AS due_count
             FROM vehicles v WHERE v.organization_id = ? AND v.archived = ?
               AND (v.plate LIKE ? OR CONCAT_WS(' ', v.make, v.model, v.vin) LIKE ?)
             ORDER BY v.plate LIMIT 51 OFFSET {$offset}",
            [date('Y-m-d'), $this->org, (int) $archived, $plate === '%%' && $query !== '' ? $search : $plate, $search],
        );
    }

    public function detail(int $id): array
    {
        return [
            'vehicle' => $this->vehicle($id),
            'documents' => $this->rows('SELECT id,title,file_name,mime_type,OCTET_LENGTH(file_bytes) AS bytes,created_at
                FROM vehicle_documents WHERE organization_id=? AND vehicle_id=? ORDER BY id DESC', [$this->org, $id]),
            'tasks' => $this->rows('SELECT * FROM vehicle_tasks WHERE organization_id=? AND vehicle_id=?
                ORDER BY completed_date IS NOT NULL,due_date,id', [$this->org, $id]),
            'reviews' => $this->rows('SELECT r.*,d.title AS document_title FROM vehicle_ocr_reviews r
                JOIN vehicle_documents d ON d.organization_id=r.organization_id AND d.vehicle_id=r.vehicle_id AND d.id=r.document_id
                WHERE r.organization_id=? AND r.vehicle_id=? ORDER BY r.status <> \'PENDING\',r.id DESC LIMIT 100', [$this->org, $id]),
        ];
    }

    public function rentals(int $id, string $query = ''): array
    {
        $this->vehicle($id);
        $linked = $this->rows('SELECT c.contract_number,c.vehicle_plate,c.status,l.linked_at FROM vehicle_rental_links l
            JOIN rental_contracts c ON c.organization_id=l.organization_id AND c.id=l.rental_contract_id
            WHERE l.organization_id=? AND l.vehicle_id=? ORDER BY c.contract_number', [$this->org, $id]);
        $available = $this->rows('SELECT c.id,c.contract_number,c.vehicle_plate FROM rental_contracts c
            LEFT JOIN vehicle_rental_links l ON l.organization_id=c.organization_id AND l.rental_contract_id=c.id
            WHERE c.organization_id=? AND l.rental_contract_id IS NULL AND (c.contract_number LIKE ? OR c.vehicle_plate LIKE ?)
            ORDER BY c.contract_number LIMIT 50', [$this->org, '%' . mb_substr($query, 0, 100) . '%', '%' . mb_substr($query, 0, 100) . '%']);
        return compact('linked', 'available');
    }

    public function save(?int $id, array $data): int
    {
        return $this->transaction(function () use ($id, $data): int {
            $fields = $this->vehicleFields($data);
            if ($id === null) {
                $this->execute('INSERT INTO vehicles
                    (organization_id,plate,vin,make,model,registration_date,odometer_km,created_by,updated_by)
                    VALUES (?,?,?,?,?,?,?,?,?)', [$this->org, ...array_values($fields), $this->actor, $this->actor]);
                return (int) $this->db->lastInsertId();
            }
            $fleet = $this->fleet();
            $fleet?->lockOrganization();
            $vehicle = $this->vehicle($id, true);
            if ((int) ($data['revision'] ?? 0) !== (int) $vehicle['revision']) {
                throw new InvalidArgumentException('La scheda è stata modificata. Riaprila prima di salvare.');
            }
            $fleet?->assertVehicleChange($vehicle,$fields['plate'],!empty($data['archived']));
            $this->updateVehicle($id, $fields, !empty($data['archived']));
            $fleet?->noteVehicleUpdate($vehicle,$fields,!empty($data['archived']),'MANUAL');
            return $id;
        });
    }

    public function addDocument(int $id, string $title, string $contents): int
    {
        if ($contents === '' || strlen($contents) > self::MAX_FILE_BYTES) {
            throw new InvalidArgumentException('Seleziona un file non vuoto di massimo 5 MB.');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        if (!isset(self::FILE_TYPES[$mime])) {
            throw new InvalidArgumentException('Formati consentiti: PDF, JPG e PNG.');
        }
        $title = $this->text($title, 120, 'titolo documento');
        return $this->transaction(function () use ($id, $title, $contents, $mime): int {
            $this->activeVehicle($id);
            $count = $this->execute('SELECT COUNT(*) FROM vehicle_documents WHERE organization_id=? AND vehicle_id=?', [$this->org, $id]);
            if ((int) $count->fetchColumn() >= 25) {
                throw new InvalidArgumentException('Limite di 25 allegati per veicolo raggiunto.');
            }
            $statement = $this->db->prepare('INSERT INTO vehicle_documents
                (organization_id,vehicle_id,title,file_name,mime_type,file_bytes,sha256,created_by) VALUES (?,?,?,?,?,?,?,?)');
            $values = [$this->org, $id, $title, 'documento-veicolo.' . self::FILE_TYPES[$mime], $mime, $contents, hash('sha256', $contents), $this->actor];
            foreach ($values as $index => $value) {
                $statement->bindValue($index + 1, $value, $index === 5 ? PDO::PARAM_LOB : (is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR));
            }
            $statement->execute();
            return (int) $this->db->lastInsertId();
        });
    }

    public function document(int $id, int $document): array
    {
        $file = $this->execute('SELECT file_name,mime_type,file_bytes,sha256 FROM vehicle_documents
            WHERE organization_id=? AND vehicle_id=? AND id=?', [$this->org, $id, $document])->fetch(PDO::FETCH_ASSOC);
        if (!$file) {
            throw new InvalidArgumentException('Documento non trovato.');
        }
        if (!isset(self::FILE_TYPES[$file['mime_type']]) || !hash_equals($file['sha256'], hash('sha256', $file['file_bytes']))) {
            throw new RuntimeException('Il documento archiviato non supera la verifica di integrità.');
        }
        return $file;
    }

    public function stageOcr(int $id, int $document, string $text,bool $local = false): int
    {
        $proposal=VehicleOcr::proposal($text);
        $found=$proposal['fields']+['_warnings'=>$proposal['warnings'],'_source'=>$local?'LOCAL':'EXTERNAL_TEXT'];
        return $this->transaction(function () use ($id, $document, $found): int {
            $vehicle = $this->activeVehicle($id);
            $exists = $this->execute('SELECT id FROM vehicle_documents WHERE organization_id=? AND vehicle_id=? AND id=?', [$this->org, $id, $document]);
            if (!$exists->fetchColumn()) {
                throw new InvalidArgumentException('Scegli un documento di questo veicolo.');
            }
            $pending = $this->execute("SELECT COUNT(*) FROM vehicle_ocr_reviews WHERE organization_id=? AND vehicle_id=? AND status='PENDING'", [$this->org, $id]);
            if ((int) $pending->fetchColumn() >= 10) {
                throw new InvalidArgumentException('Completa o scarta una bozza OCR prima di crearne un’altra.');
            }
            $this->execute('INSERT INTO vehicle_ocr_reviews
                (organization_id,vehicle_id,document_id,base_revision,proposed_json,created_by) VALUES (?,?,?,?,?,?)',
                [$this->org, $id, $document, $vehicle['revision'], json_encode($found, JSON_THROW_ON_ERROR), $this->actor]);
            return (int) $this->db->lastInsertId();
        });
    }

    public function reviewOcr(int $id, int $review, bool $apply, array $data): void
    {
        $this->transaction(function () use ($id, $review, $apply, $data): void {
            $fleet=$this->fleet();
            $fleet?->lockOrganization();
            $vehicle = $apply ? $this->activeVehicle($id) : $this->vehicle($id, true);
            $row = $this->execute('SELECT base_revision,status FROM vehicle_ocr_reviews
                WHERE organization_id=? AND vehicle_id=? AND id=? FOR UPDATE', [$this->org, $id, $review])->fetch();
            if (!$row || $row['status'] !== 'PENDING') {
                throw new InvalidArgumentException('Bozza non trovata o già revisionata.');
            }
            $fields = null;
            if ($apply) {
                if ((int) $vehicle['revision'] !== (int) $row['base_revision']) {
                    throw new InvalidArgumentException('La scheda veicolo è cambiata. Scarta la bozza e ricrea la proposta sullo stato corrente.');
                }
                $fields = $this->vehicleFields($data);
                $fleet?->assertVehicleChange($vehicle,$fields['plate'],false);
                $this->updateVehicle($id, $fields, false);
                $fleet?->noteVehicleUpdate($vehicle,$fields,false,'OCR_REVIEW');
                if ($fleet && is_array($data['registry'] ?? null)) {
                    $fields['registry']=$fleet->mergeRegistryFromOcr($id,$data['registry']);
                }
            }
            $this->execute('UPDATE vehicle_ocr_reviews SET status=?,reviewed_json=?,reviewed_by=?,reviewed_at=NOW()
                WHERE organization_id=? AND vehicle_id=? AND id=?',
                [$apply ? 'APPLIED' : 'DISCARDED', $fields === null ? null : json_encode($fields, JSON_THROW_ON_ERROR), $this->actor, $this->org, $id, $review]);
        });
    }

    public function addTask(int $id, array $data): int
    {
        $kind = $data['kind'] ?? '';
        if (!in_array($kind, ['DEADLINE', 'MAINTENANCE'], true)) {
            throw new InvalidArgumentException('Tipo attività non valido.');
        }
        return $this->transaction(function () use ($id, $kind, $data): int {
            $this->activeVehicle($id);
            $this->execute('INSERT INTO vehicle_tasks
                (organization_id,vehicle_id,kind,title,due_date,due_km,notes,created_by) VALUES (?,?,?,?,?,?,?,?)',
                [$this->org, $id, $kind, $this->text($data['title'] ?? '', 120, 'titolo'),
                    $this->date($data['due_date'] ?? ''), $this->kilometers($data['due_km'] ?? ''),
                    $this->text($data['notes'] ?? '', 1000, 'note', false), $this->actor]);
            return (int) $this->db->lastInsertId();
        });
    }

    public function finishTask(int $id, int $task, array $data): void
    {
        $date = $this->date($data['completed_date'] ?? '');
        if ($date > date('Y-m-d')) {
            throw new InvalidArgumentException('La data di completamento non può essere futura.');
        }
        $this->transaction(function () use ($id, $task, $data, $date): void {
            $this->activeVehicle($id);
            $statement = $this->execute('UPDATE vehicle_tasks SET completed_date=?,completion_notes=?,completed_by=?
                WHERE organization_id=? AND vehicle_id=? AND id=? AND completed_date IS NULL',
                [$date, $this->text($data['completion_notes'] ?? '', 1000, 'esito', false), $this->actor, $this->org, $id, $task]);
            if ($statement->rowCount() !== 1) {
                throw new InvalidArgumentException('Attività non trovata o già completata.');
            }
        });
    }

    public function linkRental(int $id, int $contract): void
    {
        $this->transaction(function () use ($id, $contract): void {
            $this->fleet()?->checkLegacyLink($id,$contract);
            $this->activeVehicle($id);
            $result = $this->execute('INSERT INTO vehicle_rental_links (organization_id,vehicle_id,rental_contract_id,linked_by)
                SELECT organization_id,?,id,? FROM rental_contracts WHERE organization_id=? AND id=?',
                [$id, $this->actor, $this->org, $contract]);
            if ($result->rowCount() !== 1) {
                throw new InvalidArgumentException('Contratto non trovato in questa azienda.');
            }
        });
    }

    private function fleet(): ?FleetService
    {
        return SystemHealth::tableExists($this->db,'fleet_history') && SystemHealth::tableExists($this->db,'fleet_agenda')
            ? new FleetService($this->db,$this->org,$this->actor) : null;
    }

    private function vehicle(int $id, bool $lock = false): array
    {
        $row = $this->execute('SELECT * FROM vehicles WHERE organization_id=? AND id=?' . ($lock ? ' FOR UPDATE' : ''), [$this->org, $id])->fetch(PDO::FETCH_ASSOC);
        return $row ?: throw new InvalidArgumentException('Veicolo non trovato.');
    }

    private function activeVehicle(int $id): array
    {
        $vehicle = $this->vehicle($id, true);
        if ($vehicle['archived']) {
            throw new InvalidArgumentException('Veicolo archiviato: riattivalo prima di modificare i dati operativi.');
        }
        return $vehicle;
    }

    private function vehicleFields(array $data): array
    {
        $plate = preg_replace('/[ -]/', '', strtoupper(trim((string) ($data['plate'] ?? ''))));
        $vin = strtoupper(trim((string) ($data['vin'] ?? '')));
        if (!preg_match('/^[A-Z0-9]{2,20}$/D', $plate) || ($vin !== '' && !preg_match('/^[A-Z0-9]{3,32}$/D', $vin))) {
            throw new InvalidArgumentException('Targa o telaio non validi: verifica lettere e cifre.');
        }
        return [
            'plate' => $plate, 'vin' => $vin ?: null,
            'make' => $this->text($data['make'] ?? '', 80, 'marca'),
            'model' => $this->text($data['model'] ?? '', 100, 'modello'),
            'registration_date' => $this->date($data['registration_date'] ?? '', false),
            'odometer_km' => $this->kilometers($data['odometer_km'] ?? ''),
        ];
    }

    private function updateVehicle(int $id, array $fields, bool $archived): void
    {
        $this->execute('UPDATE vehicles SET plate=?,vin=?,make=?,model=?,registration_date=?,odometer_km=?,archived=?,
            revision=revision+1,updated_by=? WHERE organization_id=? AND id=?',
            [...array_values($fields), (int) $archived, $this->actor, $this->org, $id]);
    }

    private function text(mixed $value, int $max, string $label, bool $required = true): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';
        if (($required && $value === '') || mb_strlen($value) > $max) {
            throw new InvalidArgumentException("Campo {$label} obbligatorio o troppo lungo." );
        }
        return $value !== '' ? $value : null;
    }

    private function date(mixed $value, bool $required = true): ?string
    {
        $value = trim((string) $value);
        if (!$required && $value === '') { return null; }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date || $date->format('Y-m-d') !== $value || (int) substr($value, 0, 4) < 1900) {
            throw new InvalidArgumentException('Inserisci una data valida.');
        }
        return $value;
    }

    private function kilometers(mixed $value): ?int
    {
        $value = trim((string) $value);
        if ($value === '') { return null; }
        if (!preg_match('/^\d{1,8}$/D', $value)) {
            throw new InvalidArgumentException('Inserisci i chilometri come numero intero non negativo.');
        }
        return (int) $value;
    }

    private function execute(string $sql, array $params): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        return $statement;
    }

    private function rows(string $sql, array $params): array
    {
        return $this->execute($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
    }

    private function transaction(callable $action): mixed
    {
        $owns = !$this->db->inTransaction();
        if ($owns) { $this->db->beginTransaction(); }
        try {
            $result = $action();
            if ($owns) { $this->db->commit(); }
            return $result;
        } catch (Throwable $exception) {
            if ($owns && $this->db->inTransaction()) { $this->db->rollBack(); }
            if ($exception instanceof PDOException && (int) ($exception->errorInfo[1] ?? 0) === 1062) {
                throw new InvalidArgumentException('Targa, telaio o collegamento già presenti in questa azienda.', 0, $exception);
            }
            throw $exception;
        }
    }
}
