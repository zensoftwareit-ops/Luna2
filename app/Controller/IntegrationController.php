<?php

declare(strict_types=1);

namespace Luna\Controller;

use InvalidArgumentException;
use Luna\Core\Auth;
use Luna\Service\EinvoiceService;
use Luna\Service\EndpointConfigService;
use Throwable;

final class IntegrationController extends BaseController
{
    public function endpoints(): never
    {
        $this->authorize();
        $statement = $this->db->prepare('SELECT * FROM api_endpoint_configs WHERE organization_id = ? ORDER BY service_key, environment');
        $statement->execute([Auth::organizationId()]);
        $endpoints = $statement->fetchAll();
        $selectedEndpoint = [];
        try {
            $selectedId = $this->endpointId($_GET['endpoint_id'] ?? null);
        } catch (InvalidArgumentException $exception) {
            $this->redirect('/settings/endpoints', $exception->getMessage(), 'error');
        }
        foreach ($endpoints as $endpoint) {
            if ((int) $endpoint['id'] === $selectedId) {
                $selectedEndpoint = $endpoint;
                break;
            }
        }
        if ($selectedId !== null && $selectedEndpoint === []) {
            $this->redirect('/settings/endpoints', 'Configurazione endpoint non trovata.', 'error');
        }
        $this->view->render('settings/endpoints', compact('endpoints', 'selectedEndpoint') + ['title' => 'Endpoint fatturazione elettronica']);
    }

    public function saveEndpoint(): never
    {
        $this->authorize();
        $return = '/settings/endpoints';
        try {
            $endpointId = $this->endpointId($_POST['id'] ?? null);
            if ($endpointId !== null) {
                $return = $this->editUrl($endpointId);
            }
            $id = (new EndpointConfigService($this->db, Auth::organizationId(), Auth::id()))
                ->save($_POST, $endpointId);
            $this->audit('SAVE', 'api_endpoint_configs', $id, ['service_key' => $_POST['service_key'] ?? null]);
            $this->redirect($this->editUrl($id), 'Endpoint salvato. Nessuna chiamata esterna è stata eseguita.');
        } catch (InvalidArgumentException $exception) {
            $this->redirect($return, $exception->getMessage(), 'error');
        }
    }

    public function testEndpoint(): never
    {
        $this->authorize();
        $return = '/settings/endpoints';
        try {
            $id = $this->endpointId($_POST['id'] ?? null);
            if ($id === null) {
                throw new InvalidArgumentException('Seleziona un endpoint SdI salvato da verificare.');
            }
            $return = $this->editUrl($id);
            $result = (new EinvoiceService($this->db, Auth::organizationId(), Auth::id()))->readiness($id);
            $checks = (array) ($result['checks'] ?? []);
            if (empty($result['ready'])) {
                unset($checks['pa_outbound_enabled']);
                $failed = implode(', ', array_keys(array_filter($checks, static fn (mixed $value): bool => $value === false)));
                $this->redirect($return, 'Canale non pronto: ' . ($failed ?: 'verifica configurazione API e certificati.'), 'error');
            }
            $pa = !empty($checks['pa_outbound_enabled']) ? 'attivo' : 'disattivato come previsto';
            $this->audit('TEST', 'api_endpoint_configs', $id, ['ready' => true, 'pa_outbound' => $pa]);
            $this->redirect($return, 'Collegamento verificato: canale privati pronto; invio PA ' . $pa . '.');
        } catch (Throwable $exception) {
            $this->redirect($return, 'Verifica non riuscita: ' . $exception->getMessage(), 'error');
        }
    }

    private function endpointId(mixed $value): ?int
    {
        if ($value === null || $value === '' || $value === '0') {
            return null;
        }
        $id = is_string($value) ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        if ($id === false) {
            throw new InvalidArgumentException('Identificativo endpoint non valido.');
        }
        return $id;
    }

    private function editUrl(int $id): string
    {
        return '/settings/endpoints?endpoint_id=' . $id;
    }

    private function authorize(): void
    {
        $this->requireFeature('accounting');
        $this->requireRoles(['OWNER', 'ADMIN']);
    }
}
