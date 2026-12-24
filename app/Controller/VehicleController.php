<?php

declare(strict_types=1);

namespace Luna\Controller;

use InvalidArgumentException;
use Luna\Core\Auth;
use Luna\Core\Env;
use Luna\Core\ModuleManager;
use Luna\Core\PermissionGate;
use Luna\Service\VehicleService;
use Luna\Service\FleetService;
use Luna\Service\VehicleOcr;
use RuntimeException;

final class VehicleController extends BaseController
{
    public function index(): never
    {
        $this->authorize('read');
        $q = trim((string) ($_GET['q'] ?? ''));
        $archived = ($_GET['archived'] ?? '') === '1';
        $page = max(1, min(100000, (int) ($_GET['page'] ?? 1)));
        $vehicles = $this->service()->listing($q, $archived, $page);
        $hasNext = count($vehicles) > 50;
        $vehicles = array_slice($vehicles, 0, 50);
        $this->view->render('operations/vehicles', compact('vehicles', 'q', 'archived', 'page', 'hasNext') + [
            'title' => 'Veicoli', 'canWrite' => $this->allows('vehicles.write'), 'rental' => $this->rentalEnabled(),
        ]);
    }

    public function show(string $id): never
    {
        $this->authorize('read');
        $contract = trim((string) ($_GET['contract'] ?? ''));
        try {
            $detail = $this->service()->detail((int) $id);
            $rentals = $this->rentalEnabled() ? $this->service()->rentals((int) $id, $contract) : null;
            $fleet=new FleetService($this->db,Auth::organizationId(),Auth::id());
            $profile=$fleet->profile((int)$id);
            $fleetDeadlines=$fleet->deadlines((int)$id,true);
            $fleetHistory=$fleet->historyRows((int)$id);
        } catch (InvalidArgumentException $exception) {
            $this->view->render('error', ['title' => 'Veicolo non trovato', 'message' => $exception->getMessage()], 404);
        }
        $this->view->render('operations/vehicle', $detail + compact('rentals', 'contract','profile','fleetDeadlines','fleetHistory') + [
            'title' => $detail['vehicle']['plate'] . ' · Veicoli',
            'canWrite' => $this->allows('vehicles.write'),
            'canExport' => $this->allows('vehicles.export'),
            'canLinkRental' => $this->allows('rental.write'),
            'canLocalOcr' => VehicleOcr::available((string)Env::get('LUNA_VEHICLE_TESSERACT','')),
        ]);
    }

    public function create(): never
    {
        $this->authorize('write');
        try {
            $id = $this->service()->save(null, $_POST);
        } catch (InvalidArgumentException $exception) {
            $this->redirect('/operations/vehicles', $exception->getMessage(), 'error');
        }
        $this->redirect('/operations/vehicles/' . $id, 'Veicolo creato.');
    }

    public function update(string $id): never
    {
        $this->perform((int) $id, fn () => $this->service()->save((int) $id, $_POST), 'Scheda veicolo aggiornata.');
    }

    public function upload(string $id): never
    {
        $this->perform((int) $id, function () use ($id): void {
            $this->service()->addDocument((int) $id, (string) ($_POST['title'] ?? ''), self::uploadedAttachment());
        }, 'Documento archiviato.');
    }

    public static function uploadedAttachment(): string
    {
        $file = $_FILES['document'] ?? [];
        $path = $file['tmp_name'] ?? null;
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)) {
            throw new InvalidArgumentException('Caricamento non riuscito: scegli un PDF, JPG o PNG entro 5 MB.');
        }
        $bytes=file_get_contents($path,false,null,0,VehicleService::MAX_FILE_BYTES+1);
        if ($bytes===false || $bytes==='' || strlen($bytes)>VehicleService::MAX_FILE_BYTES) {
            throw new InvalidArgumentException('File vuoto o superiore a 5 MB.');
        }
        return $bytes;
    }

    public function download(string $id, string $document): never
    {
        $this->authorize('export');
        try {
            $file = $this->service()->document((int) $id, (int) $document);
        } catch (InvalidArgumentException) {
            $this->view->render('error', ['title' => 'Documento non trovato'], 404);
        } catch (RuntimeException) {
            $this->view->render('error', ['title' => 'Documento non disponibile', 'message' => 'Verifica di integrità non superata.'], 409);
        }
        self::sendAttachment($file);
    }

    public static function sendAttachment(array $file): never
    {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $file['file_name'] . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        header('Content-Length: ' . strlen($file['file_bytes']));
        echo $file['file_bytes'];
        exit;
    }

    public function stageOcr(string $id): never
    {
        $this->perform((int) $id, fn () => $this->service()->stageOcr((int) $id, (int) ($_POST['document_id'] ?? 0), (string) ($_POST['ocr_text'] ?? '')), 'Proposta OCR salvata. Controllala prima di applicarla.');
    }

    public function localOcr(string $id): never
    {
        $this->authorize('write');
        $vehicle=(int)$id; $document=(int)($_POST['document_id'] ?? 0);
        try {
            $file=$this->service()->document($vehicle,$document);
            $text=VehicleOcr::local($file,(string)Env::get('LUNA_VEHICLE_TESSERACT',''),(string)Env::get('LUNA_VEHICLE_PDFTOPPM',''),
                (string)Env::get('LUNA_VEHICLE_OCR_LANG','ita'));
            $this->service()->stageOcr($vehicle,$document,$text,true);
        } catch (RuntimeException|InvalidArgumentException $exception) {
            if ($exception instanceof \PDOException) { throw $exception; }
            $this->redirect('/operations/vehicles/'.$vehicle,$exception->getMessage(),'error');
        }
        $this->redirect('/operations/vehicles/'.$vehicle,'Bozza OCR locale pronta da controllare.');
    }

    public function reviewOcr(string $id, string $review): never
    {
        $this->perform((int) $id, function () use ($id, $review): void {
            $action = $_POST['decision'] ?? '';
            if (!in_array($action, ['apply', 'discard'], true)) {
                throw new InvalidArgumentException('Scegli se applicare o scartare la proposta.');
            }
            $this->service()->reviewOcr((int) $id, (int) $review, $action === 'apply', $_POST);
        }, 'Revisione OCR registrata.');
    }

    public function addTask(string $id): never
    {
        $this->perform((int) $id, fn () => $this->service()->addTask((int) $id, $_POST), 'Attività pianificata.');
    }

    public function finishTask(string $id, string $task): never
    {
        $this->perform((int) $id, fn () => $this->service()->finishTask((int) $id, (int) $task, $_POST), 'Completamento registrato.');
    }

    public function linkRental(string $id): never
    {
        $this->authorize('write');
        $this->requireFeature('rental');
        $this->requirePermission('rental.write');
        $this->perform((int) $id, fn () => $this->service()->linkRental((int) $id, (int) ($_POST['contract_id'] ?? 0)), 'Contratto collegato. Il documento originale non è stato modificato.');
    }

    private function perform(int $id, callable $action, string $message): never
    {
        $this->authorize('write');
        try {
            $action();
        } catch (InvalidArgumentException $exception) {
            $this->redirect('/operations/vehicles/' . $id, $exception->getMessage(), 'error');
        }
        $this->redirect('/operations/vehicles/' . $id, $message);
    }

    private function service(): VehicleService
    {
        return new VehicleService($this->db, Auth::organizationId(), Auth::id());
    }

    private function authorize(string $action): void
    {
        $this->requireFeature('vehicles');
        $this->requirePermission('vehicles.' . $action);
    }

    private function allows(string $permission): bool
    {
        return (new PermissionGate($this->config['permissions'] ?? []))->allows((string) (Auth::user()['role'] ?? ''), $permission);
    }

    private function rentalEnabled(): bool
    {
        return $this->allows('rental.read') && (new ModuleManager($this->db, $this->config['features'], Auth::organizationId()))->enabled('rental');
    }
}
