<?php

declare(strict_types=1);

namespace Luna\Controller;

use Luna\Service\CommercialPdf;
use Luna\Service\OrganizationLogo;
use InvalidArgumentException;
use Luna\Core\Auth;
use Luna\Core\Env;
use Luna\Core\PermissionGate;
use Luna\Core\SystemHealth;
use Luna\Core\View;
use Luna\Service\AccountingService;
use Luna\Service\EinvoiceService;
use Luna\Service\FatturaPaService;
use Luna\Service\FleetService;
use Luna\Service\PartyAutomationService;
use Luna\Service\ReceivablesService;
use Luna\Service\DocumentNumberService;
use Luna\Service\DocumentWorkflowService;
use Luna\Service\TabularExportService;
use Throwable;

final class DocumentController extends BaseController
{
    private const SDI_ROLES = ['OWNER', 'ADMIN', 'ACCOUNTANT'];
    private const CONVERSION_ROLES = ['OWNER', 'ADMIN', 'ACCOUNTANT', 'SALES'];
    private const TYPES = [
        'quotes' => ['feature' => 'sales', 'code' => 'QUOTE', 'title' => 'Preventivi', 'singular' => 'Preventivo', 'prefix' => 'PREV', 'counterparty' => 'customer'],
        'orders' => ['feature' => 'sales', 'code' => 'SALES_ORDER', 'title' => 'Ordini clienti', 'singular' => 'Ordine', 'prefix' => 'ORD', 'counterparty' => 'customer'],
        'ddt' => ['feature' => 'sales', 'code' => 'DDT', 'title' => 'Documenti di trasporto', 'singular' => 'DDT', 'prefix' => 'DDT', 'counterparty' => 'customer'],
        'invoices' => ['feature' => 'sales', 'code' => 'SALES_INVOICE', 'title' => 'Fatture attive', 'singular' => 'Fattura', 'prefix' => 'FT', 'counterparty' => 'customer'],
        'credit-notes' => ['feature' => 'sales', 'code' => 'CREDIT_NOTE', 'title' => 'Note di credito', 'singular' => 'Nota di credito', 'prefix' => 'NC', 'counterparty' => 'customer'],
        'proformas' => ['feature' => 'sales', 'code' => 'PROFORMA', 'title' => 'Proforma', 'singular' => 'Proforma', 'prefix' => 'PF', 'counterparty' => 'customer'],
        'purchase-orders' => ['feature' => 'purchases', 'code' => 'PURCHASE_ORDER', 'title' => 'Ordini fornitori', 'singular' => 'Ordine fornitore', 'prefix' => 'ORDF', 'counterparty' => 'supplier'],
        'purchase-invoices' => ['feature' => 'purchases', 'code' => 'PURCHASE_INVOICE', 'title' => 'Fatture passive', 'singular' => 'Fattura passiva', 'prefix' => 'FP', 'counterparty' => 'supplier'],
    ];

    public function index(string $type): never
    {
        $this->requireRoles(['OWNER', 'ADMIN', 'ACCOUNTANT', 'SALES', 'WAREHOUSE', 'VIEWER']);
        $definition = $this->type($type);
        [
            $documents, $search, $from, $to, $counterpartyId, $documentStatus,
            $sort, $direction, $perPage, $page, $pages, $total,
        ] = $this->documentList($definition, true);
        $showSdi = in_array($definition['code'], ['SALES_INVOICE', 'CREDIT_NOTE'], true);
        $canManageSdi = in_array(Auth::user()['role'] ?? '', self::SDI_ROLES, true);
        $sdiTransmissions = $showSdi ? $this->latestSdiTransmissions(array_column($documents, 'id')) : [];
        $table = $definition['counterparty'] === 'customer' ? 'customers' : 'suppliers';
        $statement = $this->db->prepare("SELECT id, code, business_name FROM {$table} WHERE organization_id = ? ORDER BY business_name");
        $statement->execute([Auth::organizationId()]);
        $counterparties = $statement->fetchAll();
        $this->view->render('documents/index', compact(
            'type', 'definition', 'documents', 'search', 'from', 'to', 'counterpartyId', 'documentStatus', 'counterparties',
            'sort', 'direction', 'perPage', 'page', 'pages', 'total', 'showSdi', 'canManageSdi', 'sdiTransmissions'
        ) + ['title' => $definition['title']]);
    }

    public function export(string $type, string $format): never
    {
        $this->requireRoles(['OWNER', 'ADMIN', 'ACCOUNTANT', 'SALES', 'WAREHOUSE', 'VIEWER']);
        $definition = $this->type($type);
        [$documents, $search, $from, $to, $counterpartyId, $status] = $this->documentList($definition, false);
        $isInvoiceExport = in_array($definition['code'], ['SALES_INVOICE', 'PURCHASE_INVOICE', 'CREDIT_NOTE'], true);
        $exportRows = $documents;
        $columns = [
            ['key' => 'number', 'label' => 'Documento'],
            ['key' => 'document_date', 'label' => 'Data', 'type' => 'date'],
            ['key' => 'due_date', 'label' => 'Scadenza', 'type' => 'date'],
            ['key' => 'counterparty_name', 'label' => $definition['counterparty'] === 'customer' ? 'Cliente' : 'Fornitore'],
            ['key' => 'subject', 'label' => 'Oggetto'],
            ['key' => 'taxable_total', 'label' => 'Imponibile', 'type' => 'money'],
            ['key' => 'vat_total', 'label' => 'IVA', 'type' => 'money'],
            ['key' => 'total', 'label' => 'Totale', 'type' => 'money'],
            ['key' => 'balance_due', 'label' => 'Residuo', 'type' => 'money'],
            ['key' => 'status', 'label' => 'Stato'],
        ];
        if ($isInvoiceExport) {
            $exportRows = [];
            $lineStatement = $this->db->prepare('SELECT line_number, description, quantity, unit, unit_price, taxable_amount, vat_code, vat_rate, vat_nature, vat_amount, total_amount FROM document_lines WHERE document_id = ? AND organization_id = ? ORDER BY line_number');
            foreach ($documents as $document) {
                $lineStatement->execute([(int) $document['id'], Auth::organizationId()]);
                $lines = $lineStatement->fetchAll() ?: [[
                    'line_number' => null, 'description' => $document['subject'] ?: 'Documento senza righe analitiche', 'quantity' => null,
                    'unit' => null, 'unit_price' => null, 'taxable_amount' => $document['taxable_total'], 'vat_code' => null,
                    'vat_rate' => null, 'vat_nature' => null, 'vat_amount' => $document['vat_total'], 'total_amount' => $document['total'],
                ]];
                $creditNote = (string) $document['document_type'] === 'CREDIT_NOTE' || in_array(strtoupper((string) ($document['fatturapa_type'] ?? '')), ['TD04','TD08'], true);
                foreach ($lines as $line) {
                    $exportRows[] = array_merge($document, $line, [
                        'document_kind' => $creditNote ? 'NOTA DI CREDITO' : 'FATTURA',
                        'vat_treatment' => trim((string) ($line['vat_code'] ?: $line['vat_nature'] ?: (($line['vat_rate'] ?? '') !== '' ? $line['vat_rate'] . '%' : ''))),
                    ]);
                }
            }
            $columns = [
                ['key' => 'document_kind', 'label' => 'Tipo'], ['key' => 'number', 'label' => 'Numero documento'],
                ['key' => 'document_date', 'label' => 'Data documento', 'type' => 'date'],
                ['key' => 'registration_date', 'label' => 'Data registrazione', 'type' => 'date'],
                ['key' => 'sdi_received_at', 'label' => 'Data ricezione SdI', 'type' => 'datetime'],
                ['key' => 'sdi_id', 'label' => 'Identificativo SdI'],
                ['key' => 'counterparty_name', 'label' => $definition['counterparty'] === 'customer' ? 'Cliente' : 'Fornitore'],
                ['key' => 'line_number', 'label' => 'Riga'], ['key' => 'description', 'label' => 'Articolo / descrizione'],
                ['key' => 'quantity', 'label' => 'Quantità'], ['key' => 'unit', 'label' => 'UM'],
                ['key' => 'unit_price', 'label' => 'Prezzo', 'type' => 'money'], ['key' => 'taxable_amount', 'label' => 'Imponibile riga', 'type' => 'money'],
                ['key' => 'vat_treatment', 'label' => 'IVA'], ['key' => 'vat_amount', 'label' => 'Imposta', 'type' => 'money'],
                ['key' => 'total_amount', 'label' => 'Totale riga', 'type' => 'money'], ['key' => 'status', 'label' => 'Stato'],
            ];
        }
        (new TabularExportService())->stream(
            $format,
            $definition['title'],
            $columns,
            $exportRows,
            array_filter([
                'Ricerca' => $search,
                'Dal' => $from,
                'Al' => $to,
                $definition['counterparty'] === 'customer' ? 'Cliente ID' : 'Fornitore ID' => $counterpartyId ? (string) $counterpartyId : '',
                'Stato' => $status,
            ]),
            Auth::organizationName(),
            $type,
        );
    }

    public function create(string $type): never
    {
        $this->requireRoles(['OWNER', 'ADMIN', 'ACCOUNTANT', 'SALES']);
        $definition = $this->type($type);
        $fleetContext = null;
        if (isset($_GET['fleet_slot'])) {
            $fleet = $this->authorizeFleetSales($definition);
            try { $fleetContext = $fleet->salesContext((int)$_GET['fleet_slot'],$definition['code']==='QUOTE'?'QUOTE':'INVOICE',$_GET); }
            catch (InvalidArgumentException $exception) {
                $this->redirect('/operations/rental/planning',$exception->getMessage(),'error');
            }
        }
        $this->renderForm($type, $definition, $fleetContext);
    }

    public function editQuote(string $type, string $id): never
    {
        $this->requireRoles(['OWNER', 'ADMIN', 'ACCOUNTANT', 'SALES']);
        $definition = $this->type($type);
        [$document, $lines] = $this->loadDocument((int) $id, $definition['code']);
        if ($definition['code'] !== 'QUOTE' || !$this->quoteEditable($document)) {
            $this->redirect("/documents/{$type}/" . (int) $id, 'Questo preventivo non è modificabile.', 'error');
        }
        $this->renderForm($type, $definition, null, $document, $lines);
    }

    private function renderForm(string $type, array $definition, ?array $fleetContext, ?array $document = null, array $initialLines = []): never
    {
        $editing = $document !== null;
        $revision = $editing ? $this->quoteRevision($document, $initialLines) : null;
        $table = $definition['counterparty'] === 'customer' ? 'customers' : 'suppliers';
        $statement = $this->db->prepare("SELECT id, code, business_name, vat_number, payment_terms, payment_days, payment_month_end,
            payment_method_code, iban, bank_name, bank_abi, bank_cab" . ($table === 'suppliers' ? ", withholding_enabled, withholding_type, withholding_rate, withholding_taxable_percent, withholding_cause" : "") . "
            FROM {$table} WHERE organization_id = ? AND active = 1 ORDER BY business_name");
        $statement->execute([Auth::organizationId()]);
        $counterparties = $statement->fetchAll();
        $statement = $this->db->prepare('SELECT id, code, name, unit, sale_price, purchase_cost, vat_rate FROM products WHERE organization_id = ? AND active = 1 ORDER BY name');
        $statement->execute([Auth::organizationId()]);
        $products = $statement->fetchAll();
        $vatScope = $definition['code'] === 'PURCHASE_INVOICE' ? 'PURCHASES' : 'SALES';
        $statement = $this->db->prepare('SELECT code, description, rate, nature, nature_description, legal_reference, deductible_percent, operation_scope, vat_regime, territoriality, reverse_charge, split_payment, fatturapa_type FROM vat_codes WHERE organization_id = ? AND active = 1 AND operation_scope IN (\'BOTH\', ?) ORDER BY code');
        $statement->execute([Auth::organizationId(), $vatScope]);
        $vatCodes = $statement->fetchAll();
        $statement = $this->db->prepare('SELECT withholding_enabled, withholding_type, withholding_rate, withholding_taxable_percent, withholding_cause FROM organizations WHERE id = ?');
        $statement->execute([Auth::organizationId()]);
        $organizationFiscal = $statement->fetch() ?: [];

        $document ??= [
            'document_date' => date('Y-m-d'), 'due_date' => date('Y-m-d', strtotime('+30 days')),
            'currency' => 'EUR', 'fatturapa_type' => $definition['code'] === 'CREDIT_NOTE' ? 'TD04' : 'TD01',
            'vat_collectability' => 'I', 'payment_method_code' => 'MP05',
        ];
        $this->view->render('documents/form', compact('type', 'definition', 'document', 'counterparties', 'products', 'vatCodes', 'organizationFiscal', 'fleetContext', 'editing', 'initialLines', 'revision') + ['title' => ($editing ? 'Modifica ' : 'Nuovo ') . $definition['singular']]);
    }

    private function quoteEditable(array $document): bool
    {
        if (!in_array($document['status'], ['DRAFT', 'SENT'], true)
            || !empty($document['source_import_batch_id']) || !empty($document['source_document_id'])) {
            return false;
        }
        $id = (int) $document['id'];
        $organization = Auth::organizationId();
        $check = $this->db->prepare('SELECT EXISTS(
            SELECT 1 FROM documents WHERE organization_id = ? AND source_document_id = ?
            UNION ALL SELECT 1 FROM document_links WHERE organization_id = ? AND source_document_id = ?
            UNION ALL SELECT 1 FROM fleet_sales_links WHERE organization_id = ? AND document_id = ?
            UNION ALL SELECT 1 FROM document_lines WHERE organization_id = ? AND document_id = ?
                AND (converted_quantity > 0 OR warehouse_id IS NOT NULL OR project_id IS NOT NULL OR cost_center_id IS NOT NULL)
        )');
        $check->execute([$organization, $id, $organization, $id, $organization, $id, $organization, $id]);
        return !(bool) $check->fetchColumn();
    }

    private function quoteRevision(array $document, array $lines): string
    {
        return hash('sha256', serialize([$document, $lines]));
    }

    public function updateQuote(string $type, string $id): never
    {
        $this->requireRoles(['OWNER', 'ADMIN', 'ACCOUNTANT', 'SALES']);
        $definition = $this->type($type);
        $documentId = (int) $id;
        $path = "/documents/{$type}/{$documentId}";
        if ($definition['code'] !== 'QUOTE') {
            $this->redirect($path, 'Questo documento non è modificabile da questa pagina.', 'error');
        }
        $this->db->beginTransaction();
        try {
            [$document, $oldLines] = $this->loadDocument($documentId, 'QUOTE', true);
            if (!$this->quoteEditable($document) || $this->quoteRevision($document, $oldLines) !== ($_POST['revision'] ?? null)) {
                throw new InvalidArgumentException('Il preventivo è cambiato o non è più modificabile. Riapri il documento.');
            }
            $counterpartyId = (int) ($_POST['counterparty_id'] ?? 0);
            $counterparty = $this->counterparty('customer', $counterpartyId);
            if (!$counterparty) throw new InvalidArgumentException('Seleziona un cliente attivo.');
            $date = (string) ($_POST['document_date'] ?? '');
            $calendarDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if (!$calendarDate || $calendarDate->format('Y-m-d') !== $date || (int) $calendarDate->format('Y') !== (int) $document['fiscal_year']) {
                throw new InvalidArgumentException('La data deve appartenere all’anno del numero già assegnato al preventivo.');
            }
            $lines = $this->normalizeLines($_POST['lines'] ?? [], 'QUOTE');
            if (!$lines) throw new InvalidArgumentException('Inserisci almeno una riga valida.');
            $taxable = round(array_sum(array_column($lines, 'taxable_amount')), 2);
            $vat = round(array_sum(array_column($lines, 'vat_amount')), 2);
            $total = round($taxable + $vat, 2);
            $this->db->prepare("UPDATE documents SET counterparty_id=?, counterparty_name=?, document_date=?, due_date=?,
                subject=?, currency=?, taxable_total=?, vat_total=?, total=?, balance_due=?, payment_method_code=?,
                payment_terms_label=?, bank_name=?, bank_abi=?, bank_cab=?, bank_iban=?, notes=?, updated_by=?, updated_at=NOW()
                WHERE id=? AND organization_id=? AND document_type='QUOTE'")->execute([
                $counterpartyId, $counterparty['business_name'], $date, PartyAutomationService::dueDate($date, $counterparty),
                trim((string) ($_POST['subject'] ?? '')), ($_POST['currency'] ?? 'EUR') ?: 'EUR', $taxable, $vat, $total, $total,
                $counterparty['payment_method_code'] ?: 'MP05', PartyAutomationService::paymentLabel($counterparty),
                $counterparty['bank_name'] ?: null, $counterparty['bank_abi'] ?: null, $counterparty['bank_cab'] ?: null,
                $counterparty['iban'] ?: null, trim((string) ($_POST['notes'] ?? '')) ?: null, Auth::id(),
                $documentId, Auth::organizationId(),
            ]);
            $this->db->prepare('DELETE FROM document_lines WHERE document_id=? AND organization_id=?')->execute([$documentId, Auth::organizationId()]);
            $this->insertLines($documentId, $lines);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            if ($exception instanceof InvalidArgumentException) $this->redirect($path, $exception->getMessage(), 'error');
            throw $exception;
        }
        $this->audit('UPDATE', 'documents', $documentId, ['type' => 'QUOTE', 'total' => $total]);
        $this->redirect($path, 'Preventivo aggiornato.');
    }

    public function save(string $type): never
    {
        $this->requireRoles(['OWNER', 'ADMIN', 'ACCOUNTANT', 'SALES']);
        $definition = $this->type($type);
        $fleet = isset($_POST['fleet_slot']) ? $this->authorizeFleetSales($definition) : null;
        $fleetId = $fleet ? (int)$_POST['fleet_slot'] : 0;
        $context = null;
        $return = $fleet ? '/operations/rental/planning/'.max(0,$fleetId) : '/documents/'.$type.'/create';
        $counterpartyId = (int) ($_POST['counterparty_id'] ?? 0);
        $counterparty = $this->counterparty($definition['counterparty'], $counterpartyId);
        if (!$counterparty) {
            $this->redirect($return, 'Seleziona una controparte valida.', 'error');
        }

        try {
            $lines = $this->normalizeLines($_POST['lines'] ?? [], $definition['code']);
        } catch (InvalidArgumentException $exception) {
            $this->redirect($return, $exception->getMessage(), 'error');
        }
        if ($lines === []) {
            $this->redirect($return, 'Inserisci almeno una riga valida.', 'error');
        }
        $taxable = round(array_sum(array_column($lines, 'taxable_amount')), 2);
        $vat = round(array_sum(array_column($lines, 'vat_amount')), 2);
        $total = round($taxable + $vat, 2);
        $withholdingEnabled = !empty($_POST['withholding_enabled']) && in_array($definition['code'], ['SALES_INVOICE', 'PURCHASE_INVOICE'], true);
        $withholdingRate = $withholdingEnabled ? max(0, min(100, $this->decimal($_POST['withholding_rate'] ?? 0))) : 0;
        $withholdingTaxable = $withholdingEnabled ? max(0, min(100, $this->decimal($_POST['withholding_taxable_percent'] ?? 100))) : 100;
        $withholding = $withholdingEnabled ? round($taxable * $withholdingTaxable / 100 * $withholdingRate / 100, 2) : 0;

        $this->db->beginTransaction();
        try {
            if ($fleet) {
                $context=$fleet->salesContext($fleetId,$definition['code']==='QUOTE'?'QUOTE':'INVOICE',$_POST,true);
                if ($counterpartyId !== (int)$context['slot']['customer_id']) {
                    throw new InvalidArgumentException('Il cliente deve coincidere con quello della pratica di noleggio.');
                }
            }
            $date = (string) ($_POST['document_date'] ?? date('Y-m-d'));
            $dueDate = PartyAutomationService::dueDate($date, $counterparty);
            $requestedDueDate = trim((string) ($_POST['due_date'] ?? ''));
            if ($requestedDueDate !== '' && in_array($definition['code'], ['SALES_INVOICE', 'CREDIT_NOTE'], true)) {
                $calendarDueDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $requestedDueDate);
                if (!$calendarDueDate || $calendarDueDate->format('Y-m-d') !== $requestedDueDate) {
                    throw new InvalidArgumentException('La data di scadenza non è valida.');
                }
                $dueDate = $requestedDueDate;
            }
            $paymentMethod = trim((string) ($_POST['payment_method_code'] ?? '')) ?: ($counterparty['payment_method_code'] ?: 'MP05');
            $paymentLabel = PartyAutomationService::paymentLabel($counterparty);
            $number = $this->nextNumber($definition, $date);
            $statement = $this->db->prepare(
                "INSERT INTO documents
                 (organization_id, document_type, number, fiscal_year, document_date, due_date, counterparty_type,
                  counterparty_id, counterparty_name, subject, currency, taxable_total, vat_total, total, balance_due,
                  withholding_total, withholding_type, withholding_rate, withholding_taxable_percent, withholding_cause,
                  status, fatturapa_type, vat_collectability, payment_method_code, payment_terms_label, bank_name, bank_abi,
                  bank_cab, bank_iban, notes, created_by, updated_by, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'DRAFT', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())"
            );
            $statement->execute([
                Auth::organizationId(), $definition['code'], $number, (int) substr($date, 0, 4), $date,
                $dueDate, strtoupper($definition['counterparty']), $counterpartyId,
                $counterparty['business_name'], trim((string) ($_POST['subject'] ?? '')), ($_POST['currency'] ?? 'EUR') ?: 'EUR',
                $taxable, $vat, $total, round($total - $withholding, 2), $withholding,
                $withholdingEnabled ? (($_POST['withholding_type'] ?? '') ?: 'RT01') : null, $withholdingRate, $withholdingTaxable,
                $withholdingEnabled ? (($_POST['withholding_cause'] ?? '') ?: null) : null,
                ($_POST['fatturapa_type'] ?? '') ?: null,
                ($_POST['vat_collectability'] ?? '') ?: null, $paymentMethod, $paymentLabel,
                ($counterparty['bank_name'] ?? '') ?: null, ($counterparty['bank_abi'] ?? '') ?: null,
                ($counterparty['bank_cab'] ?? '') ?: null, ($counterparty['iban'] ?? '') ?: null,
                trim((string) ($_POST['notes'] ?? '')) ?: null, Auth::id(), Auth::id(),
            ]);
            $documentId = (int) $this->db->lastInsertId();
            $this->insertLines($documentId, $lines);
            if ($context) { $fleet->attachSales($context,$documentId); }
            $this->db->commit();
            $this->audit('CREATE', 'documents', $documentId, ['type' => $definition['code'], 'number' => $number, 'total' => $total]);
            $this->redirect("/documents/{$type}/{$documentId}", $definition['singular'] . ' creato correttamente.');
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ($exception instanceof InvalidArgumentException) {
                $this->redirect($return,$exception->getMessage(),'error');
            }
            throw $exception;
        }
    }

    private function insertLines(int $documentId, array $lines): void
    {
            $insertLine = $this->db->prepare(
                'INSERT INTO document_lines
                 (organization_id, document_id, line_number, product_id, product_code, description, quantity, unit,
                  unit_price, discount_percent, taxable_amount, vat_code, vat_rate, vat_nature, vat_description,
                  vat_legal_reference, vat_reverse_charge, vat_split_payment, vat_fatturapa_type,
                  deductible_percent, purchase_classification, vat_article_review_required, vat_amount, total_amount, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())'
            );
            foreach ($lines as $index => $line) {
                $insertLine->execute([
                    Auth::organizationId(), $documentId, $index + 1, $line['product_id'], $line['product_code'],
                    $line['description'], $line['quantity'], $line['unit'], $line['unit_price'], $line['discount_percent'],
                    $line['taxable_amount'], $line['vat_code'], $line['vat_rate'], $line['vat_nature'], $line['vat_description'],
                    $line['vat_legal_reference'], $line['vat_reverse_charge'], $line['vat_split_payment'], $line['vat_fatturapa_type'],
                    $line['deductible_percent'], $line['purchase_classification'], 0, $line['vat_amount'], $line['total_amount'],
                ]);
            }
    }

    private function authorizeFleetSales(array $definition): FleetService
    {
        $this->requireFeature('rental');
        $this->requirePermission('rental.write');
        $this->requirePermission('sales.write');
        if (!in_array($definition['code'],['QUOTE','SALES_INVOICE'],true) || !SystemHealth::tableExists($this->db,'fleet_sales_links')) {
            $this->redirect('/operations/rental/planning','Tipo documento o schema non disponibile per il noleggio.','error');
        }
        return new FleetService($this->db,Auth::organizationId(),Auth::id());
    }

    public function view(string $type, string $id): never
    {
        $this->requireRoles(['OWNER', 'ADMIN', 'ACCOUNTANT', 'SALES', 'WAREHOUSE', 'VIEWER']);
        $definition = $this->type($type);
        [$document, $lines] = $this->loadDocument((int) $id, $definition['code']);
        $workflow = new DocumentWorkflowService($this->db, Auth::organizationId(), Auth::id());
        $role = (string) (Auth::user()['role'] ?? '');
        $gate = new PermissionGate($this->config['permissions']);
        $hasWrite = $gate->allows($role, $definition['feature'] . '.write');
        $canConvert = (in_array($role, self::CONVERSION_ROLES, true) && ($hasWrite || $gate->enforcement() !== 'enforce'))
            || (in_array($role, ['MANAGER','OPERATOR'], true) && $hasWrite);
        $conversionTargets = $canConvert && !in_array($document['status'], ['CANCELLED', 'REJECTED'], true)
            ? $workflow->targets($definition['code']) : [];
        $conversionPreviewEnabled = $conversionTargets && $hasWrite && $this->conversionPreviewEnabled();
        $targetSlugs = [];
        $features = $this->view->features();
        foreach (self::TYPES as $slug => $config) {
            $targetSlugs[$config['code']] = ['slug' => $slug, 'label' => $config['singular'],
                'readable' => !empty($features[$config['feature']]['enabled']) && $gate->allows($role, $config['feature'] . '.read')];
        }
        $statement = $this->db->prepare('SELECT id, code, name FROM warehouses WHERE organization_id = ? AND active = 1 ORDER BY code');
        $statement->execute([Auth::organizationId()]);
        $warehouses = $statement->fetchAll();
        $statement = $this->db->prepare('SELECT dl.*, d.number, d.document_type, d.document_date FROM document_links dl INNER JOIN documents d
            ON d.id = dl.target_document_id AND d.organization_id = dl.organization_id
            WHERE dl.organization_id = ? AND dl.source_document_id = ? ORDER BY dl.id DESC');
        $statement->execute([Auth::organizationId(), (int) $id]);
        $outgoingLinks = $statement->fetchAll();
        $statement = $this->db->prepare('SELECT dl.*, d.number, d.document_type, d.document_date FROM document_links dl INNER JOIN documents d
            ON d.id = dl.source_document_id AND d.organization_id = dl.organization_id
            WHERE dl.organization_id = ? AND dl.target_document_id = ? ORDER BY dl.id DESC');
        $statement->execute([Auth::organizationId(), (int) $id]);
        $incomingLinks = $statement->fetchAll();
        $transmission = null;
        $canEditQuote = $definition['code'] === 'QUOTE' && in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT', 'SALES'], true)
            && ($hasWrite || $gate->enforcement() !== 'enforce') && $this->quoteEditable($document);
        if (in_array($definition['code'], ['SALES_INVOICE', 'CREDIT_NOTE'], true)) {
            $statement = $this->db->prepare('SELECT * FROM sdi_transmissions WHERE organization_id = ? AND document_id = ? ORDER BY id DESC LIMIT 1');
            $statement->execute([Auth::organizationId(), (int) $id]);
            $transmission = $statement->fetch() ?: null;
        }
        $this->view->render('documents/view', compact('type', 'definition', 'document', 'lines', 'conversionTargets', 'conversionPreviewEnabled',
            'targetSlugs', 'warehouses', 'outgoingLinks', 'incomingLinks', 'transmission', 'canEditQuote') + ['title' => $definition['singular'] . ' ' . $document['number']]);
    }

    public function convert(string $type, string $id): never
    {
        $definition = $this->conversionSource($type, (int) $id);
        $targetType = strtoupper((string) ($_POST['target_type'] ?? ''));
        $quantities = [];
        foreach ((array) ($_POST['quantities'] ?? []) as $lineId => $quantity) {
            $quantities[(string) (int) $lineId] = $this->decimal($quantity);
        }
        $targetId = (new DocumentWorkflowService($this->db, Auth::organizationId(), Auth::id()))->convert(
            (int) $id, $targetType, $quantities, ($_POST['document_date'] ?? '') ?: null,
            (int) ($_POST['warehouse_id'] ?? 0) ?: null,
        );
        $targetSlug = null;
        foreach (self::TYPES as $slug => $config) {
            if ($config['code'] === $targetType) { $targetSlug = $slug; break; }
        }
        if (!$targetSlug) { throw new InvalidArgumentException('Tipo documento di destinazione non valido.'); }
        $this->audit('CONVERT', 'documents', (int) $id, ['source_type' => $definition['code'], 'target_type' => $targetType, 'target_id' => $targetId]);
        $this->redirect('/documents/' . $targetSlug . '/' . $targetId, 'Documento convertito correttamente.');
    }

    public function conversionPreview(string $type, string $id): never
    {
        $this->conversionSource($type, (int) $id, true);
        $path = '/documents/' . $type . '/' . (int) $id;
        try {
            $target = is_string($_POST['target_type'] ?? null) ? $_POST['target_type'] : '';
            [$targetSlug, $targetDefinition] = $this->conversionTarget($target);
            $date = is_string($_POST['document_date'] ?? null) ? $_POST['document_date'] : '';
            $warehouseInput = $_POST['warehouse_id'] ?? '';
            if ($warehouseInput !== '' && (!is_string($warehouseInput) || !ctype_digit($warehouseInput) || (int) $warehouseInput < 1)) {
                throw new InvalidArgumentException('Magazzino non valido.');
            }
            $warehouseId = $warehouseInput === '' ? null : (int) $warehouseInput;
            $input = $_POST['quantities'] ?? null;
            if (!is_array($input) || !$input || count($input) > 999) {
                throw new InvalidArgumentException('Seleziona le righe da convertire.');
            }
            $quantities = [];
            foreach ($input as $lineId => $value) {
                if (!ctype_digit((string) $lineId) || !is_string($value) || ($value !== '' && !preg_match('/\A\d{1,12}(?:[.,]\d{1,4})?\z/D', $value))) {
                    throw new InvalidArgumentException('Quantità non valida: usa fino a quattro decimali.');
                }
                $quantities[(int) $lineId] = (float) str_replace(',', '.', $value);
            }
            $plan = (new DocumentWorkflowService($this->db, Auth::organizationId(), Auth::id()))->preview((int) $id, $target, $quantities, $date, $warehouseId);
        } catch (InvalidArgumentException $exception) {
            $this->redirect($path, $exception->getMessage(), 'error');
        }
        $requestKey = bin2hex(random_bytes(16));
        $previews = array_filter($_SESSION['conversion_previews'] ?? [], static fn (array $preview): bool => $preview['expires'] >= time());
        $previews = array_slice($previews, -7, null, true);
        $previews[$requestKey] = [
            'user' => Auth::id(), 'organization' => Auth::organizationId(), 'source' => (int) $id, 'type' => $type,
            'target' => $target, 'date' => $date, 'warehouse' => $warehouseId, 'quantities' => $quantities,
            'hash' => $plan['hash'], 'expires' => time() + 1200,
        ];
        $_SESSION['conversion_previews'] = $previews;
        header('Cache-Control: private, no-store');
        $this->view->render('documents/conversion-preview', compact('plan', 'targetDefinition', 'path', 'requestKey') + ['title' => 'Anteprima conversione']);
    }

    public function confirmConversion(string $type, string $id): never
    {
        $definition = $this->conversionSource($type, (int) $id, true);
        $path = '/documents/' . $type . '/' . (int) $id;
        $key = is_string($_POST['request_key'] ?? null) ? $_POST['request_key'] : '';
        $preview = $_SESSION['conversion_previews'][$key] ?? null;
        if (!is_array($preview) || $preview['expires'] < time() || $preview['user'] !== Auth::id()
            || $preview['organization'] !== Auth::organizationId() || $preview['source'] !== (int) $id || $preview['type'] !== $type) {
            $this->redirect($path, 'Anteprima scaduta o non disponibile. Riapri il documento e genera una nuova anteprima.', 'error');
        }
        try {
            [$targetSlug] = $this->conversionTarget($preview['target']);
            $targetId = (new DocumentWorkflowService($this->db, Auth::organizationId(), Auth::id()))->convert(
                (int) $id, $preview['target'], $preview['quantities'], $preview['date'], $preview['warehouse'], $key, $preview['hash'], $replayed,
            );
        } catch (InvalidArgumentException $exception) {
            unset($_SESSION['conversion_previews'][$key]);
            $this->redirect($path, $exception->getMessage(), 'error');
        }
        if (!$replayed) {
            $this->audit('CONVERT', 'documents', (int) $id, ['source_type'=>$definition['code'], 'target_type'=>$preview['target'], 'target_id'=>$targetId]);
        }
        $this->redirect('/documents/' . $targetSlug . '/' . $targetId, $replayed ? 'Bozza già creata: nessun duplicato.' : 'Bozza collegata creata.');
    }

    private function conversionPreviewEnabled(): bool
    {
        return Env::bool('LUNA_B5_CONVERSION_PREVIEW', true) && SystemHealth::tableExists($this->db, 'document_conversion_requests');
    }

    private function conversionSource(string $type, int $id, bool $requirePreview = false): array
    {
        $definition = $this->type($type);
        $this->requireRoles(self::CONVERSION_ROLES);
        if ($requirePreview) {
            $this->requirePermission($definition['feature'] . '.write');
            if (!$this->conversionPreviewEnabled()) {
                $this->view->render('error', ['title' => 'Anteprima non disponibile', 'message' => 'Riapri il documento per usare la conversione disponibile.'], 404);
            }
        }
        $query = $this->db->prepare('SELECT id FROM documents WHERE id = ? AND organization_id = ? AND document_type = ?');
        $query->execute([$id, Auth::organizationId(), $definition['code']]);
        if ($query->fetchColumn() === false) {
            $this->view->render('error', ['title' => 'Documento non trovato', 'message' => 'Il documento sorgente non è disponibile.'], 404);
        }
        return $definition;
    }

    private function conversionTarget(string $target): array
    {
        foreach (self::TYPES as $slug => $definition) {
            if ($definition['code'] === $target) {
                $this->requireFeature($definition['feature']);
                $this->requirePermission($definition['feature'] . '.write');
                return [$slug, $definition];
            }
        }
        throw new InvalidArgumentException('Tipo documento di destinazione non valido.');
    }

    public function renameDraftNumber(string $type, string $id): never
    {
        $this->requireRoles(self::SDI_ROLES);
        $definition = $this->type($type);
        $path = '/documents/invoices/' . (int) $id;
        if ($definition['code'] !== 'SALES_INVOICE') {
            $this->redirect('/documents/' . $type . '/' . (int) $id, 'La rinumerazione è riservata alle bozze delle fatture attive.', 'error');
        }
        try {
            [$document] = $this->loadDocument((int) $id, 'SALES_INVOICE');
            $result = (new DocumentNumberService($this->db, Auth::organizationId()))->renameSalesDraft(
                (int) $id, (int) $document['fiscal_year'], (string) ($_POST['number'] ?? ''),
                ($_POST['continue_fpr'] ?? '') === '1', Auth::id(),
            );
            $this->audit('RENUMBER', 'documents', (int) $id, $result);
        } catch (InvalidArgumentException $exception) {
            $this->redirect($path, $exception->getMessage(), 'error');
        }
        $this->redirect($path, 'Numero fattura aggiornato.' . ($result['continued_fpr'] ? ' Serie FPR attivata per il ' . $result['year'] . '.' : ''));
    }

    public function registrationDate(string $type, string $id): never
    {
        $this->requireRoles(['OWNER', 'ADMIN', 'ACCOUNTANT']);
        $definition = $this->type($type);
        if (!in_array($definition['code'], ['SALES_INVOICE', 'PURCHASE_INVOICE', 'CREDIT_NOTE'], true)) {
            $this->redirect('/documents/' . $type . '/' . (int) $id, 'La data di registrazione è disponibile solo per fatture e note di credito.', 'error');
        }

        try {
            $this->loadDocument((int) $id, $definition['code']);
            $result = (new AccountingService($this->db, Auth::organizationId(), Auth::id()))
                ->changeDocumentRegistrationDate((int) $id, (string) ($_POST['registration_date'] ?? ''));
            $this->audit('REGISTRATION_DATE_CHANGE', 'documents', (int) $id, $result);
            $this->redirect(
                '/documents/' . $type . '/' . (int) $id,
                sprintf('Data di registrazione aggiornata da %s a %s. Prima nota e IVA sono state riallineate.', $result['previous_date'], $result['registration_date']),
            );
        } catch (Throwable $exception) {
            $this->redirect('/documents/' . $type . '/' . (int) $id, 'Data non modificata: ' . $exception->getMessage(), 'error');
        }
    }

    public function pdf(string $type, string $id): never
    {
        $this->requireRoles(['OWNER', 'ADMIN', 'ACCOUNTANT', 'SALES', 'WAREHOUSE', 'VIEWER']);
        $definition = $this->type($type);
        [$document, $lines] = $this->loadDocument((int) $id, $definition['code']);
        $statement = $this->db->prepare('SELECT * FROM organizations WHERE id = ?');
        $statement->execute([Auth::organizationId()]);
        $organization = $statement->fetch();
        $partyTable = $document['counterparty_type'] === 'SUPPLIER' ? 'suppliers' : 'customers';
        $statement = $this->db->prepare("SELECT * FROM {$partyTable} WHERE id = ? AND organization_id = ?");
        $statement->execute([$document['counterparty_id'], Auth::organizationId()]);
        $counterparty = $statement->fetch() ?: [];
        $logo = (new OrganizationLogo($this->db, Auth::organizationId()))->preview();
        $pdf = CommercialPdf::render($document, $lines, $organization ?: [], $counterparty, $definition, $logo);
        $pdf->stream(preg_replace('/[^A-Za-z0-9._-]/', '-', $document['number']) . '.pdf', ['Attachment' => empty($_GET['inline'])]);
        exit;
    }

    public function xml(string $type, string $id): never
    {
        $this->requireRoles(['OWNER', 'ADMIN', 'ACCOUNTANT', 'SALES']);
        $definition = $this->type($type);
        if (!in_array($definition['code'], ['SALES_INVOICE', 'CREDIT_NOTE'], true)) {
            throw new InvalidArgumentException('Questo documento non prevede XML FatturaPA.');
        }
        $service = new FatturaPaService($this->db, Auth::organizationId());
        $xml = $service->generate((int) $id);
        header('Content-Type: application/xml; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $service->filename((int) $id) . '"');
        echo $xml;
        exit;
    }

    public function sendSdi(string $type, string $id): never
    {
        $this->requireRoles(self::SDI_ROLES);
        $definition = $this->type($type);
        $fromList = ($_POST['from_list'] ?? '') === '1';
        $returnPath = '/documents/' . $type . ($fromList ? '' : '/' . (int) $id);
        if (!in_array($definition['code'], ['SALES_INVOICE', 'CREDIT_NOTE'], true)) {
            $this->redirect($returnPath, 'Questo documento non può essere trasmesso allo SdI.', 'error');
        }
        $emitted = false;
        try {
            [$document] = $this->loadDocument((int) $id, $definition['code']);
            $service = new EinvoiceService($this->db, Auth::organizationId(), Auth::id());
            if ($fromList && ($_POST['emit_draft'] ?? '') === '1') {
                $service->assertDraftSendConfigured((int) $id);
                if (!$this->changeStatus((int) $id, $definition['code'], 'ISSUED', onlyDraft: true)) {
                    throw new InvalidArgumentException('La fattura non è più una bozza da emettere. Verifica lo stato nell’elenco.');
                }
                $emitted = true;
                $this->audit('STATUS_CHANGE', 'documents', (int) $id, ['status' => 'ISSUED']);
            }
            $result = $service->send((int) $id);
            $this->audit('SDI_SEND', 'documents', (int) $id, ['transmission_id' => $result['id'] ?? null, 'status' => $result['status'] ?? null]);
            $message = 'Trasmissione SdI ' . $document['number'] . ': ' . View::label($result['status'] ?? 'PROCESSING') . '.';
            $this->redirect($returnPath, $message, EinvoiceService::isRetryable($result['status'] ?? '') ? 'error' : 'success');
        } catch (Throwable $exception) {
            $this->redirect($returnPath, ($emitted ? 'Documento emesso in Luna, ma invio' : 'Invio') . ' SdI non completato: ' . $exception->getMessage(), 'error');
        }
    }

    public function syncSdi(string $type, string $id): never
    {
        $this->requireRoles(self::SDI_ROLES);
        $definition = $this->type($type);
        $returnPath = '/documents/' . $type . (($_POST['from_list'] ?? '') === '1' ? '' : '/' . (int) $id);
        if (!in_array($definition['code'], ['SALES_INVOICE', 'CREDIT_NOTE'], true)) {
            $this->redirect('/documents/' . $type . '/' . (int) $id, 'Questo documento non prevede stati SdI.', 'error');
        }
        try {
            $this->loadDocument((int) $id, $definition['code']);
            $service = new EinvoiceService($this->db, Auth::organizationId(), Auth::id());
            $result = $service->syncTransmission((int) $id);
            $notifications = $service->syncNotifications();
            $this->audit('SDI_SYNC', 'documents', (int) $id, ['status' => $result['status'] ?? null] + $notifications);
            $this->redirect($returnPath, 'Stato SdI aggiornato: ' . View::label($result['status'] ?? 'Sconosciuto') . '.');
        } catch (Throwable $exception) {
            $this->redirect($returnPath, 'Aggiornamento SdI non completato: ' . $exception->getMessage(), 'error');
        }
    }

    public function status(string $type, string $id): never
    {
        $this->requireRoles(['OWNER', 'ADMIN', 'ACCOUNTANT', 'SALES']);
        $definition = $this->type($type);
        $current = $this->db->prepare('SELECT status FROM documents WHERE id = ? AND organization_id = ? AND document_type = ?');
        $current->execute([(int)$id, Auth::organizationId(), $definition['code']]);
        if ($current->fetchColumn() === 'HISTORICAL') {
            $this->redirect('/documents/' . $type . '/' . (int)$id, 'Il documento storico è in sola consultazione e non può generare nuove registrazioni.', 'error');
        }
        $status = strtoupper((string) ($_POST['status'] ?? ''));
        $allowed = ['DRAFT', 'SENT', 'ACCEPTED', 'REJECTED', 'CONFIRMED', 'IN_PROGRESS', 'FULFILLED', 'ISSUED', 'RECEIVED', 'PARTIALLY_PAID', 'PAID', 'OVERDUE', 'CANCELLED'];
        if (!in_array($status, $allowed, true)) {
            throw new InvalidArgumentException('Stato non valido.');
        }
        if (!$this->changeStatus((int) $id, $definition['code'], $status)) {
            $this->redirect("/documents/{$type}/" . (int) $id, 'Una fattura emessa non può tornare in bozza.', 'error');
        }
        $this->audit('STATUS_CHANGE', 'documents', (int) $id, ['status' => $status]);
        $this->redirect("/documents/{$type}/{$id}", 'Stato aggiornato.');
    }

    private function changeStatus(int $id, string $code, string $status, bool $onlyDraft = false): bool
    {
        $this->db->beginTransaction();
        try {
            if ($status === 'DRAFT' && in_array($code, ['SALES_INVOICE', 'CREDIT_NOTE'], true)) {
                [$document] = $this->loadDocument($id, $code, true);
                $sent = $this->db->prepare('SELECT id FROM sdi_transmissions WHERE organization_id=? AND document_id=? LIMIT 1');
                $sent->execute([Auth::organizationId(), $id]);
                if ($document['status'] !== 'DRAFT' || $sent->fetchColumn()) {
                    $this->db->rollBack();
                    return false;
                }
            }
            $statement = $this->db->prepare("UPDATE documents SET status = ?, updated_by = ?, updated_at = NOW() WHERE id = ? AND organization_id = ? AND document_type = ?"
                . ($onlyDraft ? " AND status = 'DRAFT' AND NOT EXISTS (
                    SELECT 1 FROM sdi_transmissions st WHERE st.organization_id = documents.organization_id AND st.document_id = documents.id
                )" : ''));
            $statement->execute([$status, Auth::id(), $id, Auth::organizationId(), $code]);
            if ($onlyDraft && $statement->rowCount() === 0) {
                $this->db->rollBack();
                return false;
            }
            if (in_array($status, ['ISSUED', 'RECEIVED'], true)) {
                (new AccountingService($this->db, Auth::organizationId(), Auth::id()))->postDocument((int) $id);
                (new ReceivablesService($this->db, Auth::organizationId(), Auth::id()))->syncDocumentById((int) $id);
            }
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
        return true;
    }

    private function latestSdiTransmissions(array $documentIds): array
    {
        if ($documentIds === []) return [];
        $placeholders = implode(',', array_fill(0, count($documentIds), '?'));
        $statement = $this->db->prepare(
            "SELECT document_id, status, sdi_id, external_id
             FROM sdi_transmissions
             WHERE id IN (SELECT MAX(id) FROM sdi_transmissions
                          WHERE organization_id = ? AND document_id IN ({$placeholders}) GROUP BY document_id)"
        );
        $statement->execute([Auth::organizationId(), ...$documentIds]);
        return array_column($statement->fetchAll(), null, 'document_id');
    }

    private function type(string $type): array
    {
        $definition = self::TYPES[$type] ?? throw new InvalidArgumentException('Tipo documento non valido.');
        $this->requireFeature($definition['feature']);
        return $definition;
    }

    private function documentList(array $definition, bool $paginate): array
    {
        $search = trim((string) ($_GET['q'] ?? ''));
        $from = (string) ($_GET['from'] ?? date('Y-01-01'));
        $to = (string) ($_GET['to'] ?? date('Y-12-31'));
        $counterpartyId = max(0, (int) ($_GET['counterparty_id'] ?? 0));
        $status = strtoupper(trim((string) ($_GET['status'] ?? '')));
        $allowedSort = ['number', 'counterparty_name', 'subject', 'document_date', 'sdi_received_at', 'due_date', 'taxable_total', 'vat_total', 'total', 'balance_due', 'status'];
        $sort = in_array((string) ($_GET['sort'] ?? ''), $allowedSort, true) ? (string) $_GET['sort'] : 'document_date';
        $direction = strtoupper((string) ($_GET['direction'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';
        $perPage = (int) ($_GET['per_page'] ?? 50);
        $perPage = in_array($perPage, [25, 50, 100, 250], true) ? $perPage : 50;
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $where = ' FROM documents WHERE organization_id = :organization AND document_type = :type
                   AND document_date BETWEEN :date_from AND :date_to';
        $params = [
            'organization' => Auth::organizationId(), 'type' => $definition['code'],
            'date_from' => $from, 'date_to' => $to,
        ];
        if ($search !== '') {
            // Con PDO MySQL in modalita native ogni occorrenza deve avere un
            // segnaposto distinto. Riutilizzare :search produce HY093 e rende
            // indisponibili tutti gli elenchi documentali quando si ricerca.
            $where .= ' AND (number LIKE :search_number OR counterparty_name LIKE :search_counterparty OR subject LIKE :search_subject)';
            $searchValue = '%' . $search . '%';
            $params['search_number'] = $searchValue;
            $params['search_counterparty'] = $searchValue;
            $params['search_subject'] = $searchValue;
        }
        if ($counterpartyId > 0) {
            $where .= ' AND counterparty_id = :counterparty_id';
            $params['counterparty_id'] = $counterpartyId;
        }
        if ($status !== '') {
            $where .= ' AND status = :status';
            $params['status'] = $status;
        }
        try {
            $total = 0;
            $pages = 1;
            $offset = 0;
            if ($paginate) {
                $count = $this->db->prepare('SELECT COUNT(*)' . $where);
                $count->execute($params);
                $total = (int) $count->fetchColumn();
                $pages = max(1, (int) ceil($total / $perPage));
                $page = min($page, $pages);
                $offset = ($page - 1) * $perPage;
            }
            $sql = 'SELECT id, document_type, fatturapa_type, number, document_date, registration_date, sdi_id, sdi_received_at, due_date,
                           counterparty_id, counterparty_name, subject, taxable_total, vat_total, total, balance_due, status' . $where
                . ' ORDER BY `' . $sort . '` ' . $direction . ', id ' . $direction;
            if ($paginate) {
                $sql .= ' LIMIT ' . $perPage . ' OFFSET ' . $offset;
            }
            $statement = $this->db->prepare($sql);
            $statement->execute($params);
            $documents = $statement->fetchAll();
        } catch (Throwable $exception) {
            // Compatibilita con installazioni MariaDB/PDO gia operative: se il
            // percorso paginato non e supportato, manteniamo consultabili i
            // documenti usando la query posizionale precedente.
            error_log('[Luna2 documents compatibility fallback] ' . $exception->getMessage());
            $legacyWhere = ' FROM documents WHERE organization_id = ? AND document_type = ? AND document_date BETWEEN ? AND ?';
            $legacyParams = [Auth::organizationId(), $definition['code'], $from, $to];
            if ($search !== '') {
                $legacyWhere .= ' AND (number LIKE ? OR counterparty_name LIKE ? OR subject LIKE ?)';
                $legacySearch = '%' . $search . '%';
                array_push($legacyParams, $legacySearch, $legacySearch, $legacySearch);
            }
            if ($counterpartyId > 0) {
                $legacyWhere .= ' AND counterparty_id = ?';
                $legacyParams[] = $counterpartyId;
            }
            if ($status !== '') {
                $legacyWhere .= ' AND status = ?';
                $legacyParams[] = $status;
            }
            $legacySql = 'SELECT id, document_type, fatturapa_type, number, document_date, registration_date, due_date,
                                 counterparty_id, counterparty_name, subject, taxable_total, vat_total, total, balance_due, status' . $legacyWhere
                . ' ORDER BY document_date DESC, id DESC' . ($paginate ? ' LIMIT 1500' : '');
            $statement = $this->db->prepare($legacySql);
            $statement->execute($legacyParams);
            $documents = $statement->fetchAll();
            $total = count($documents);
            $pages = 1;
            $page = 1;
        }
        return [
            $documents, $search, $from, $to, $counterpartyId, $status,
            $sort, $direction, $perPage, $page, $pages, $total,
        ];
    }

    private function counterparty(string $type, int $id): array|false
    {
        $table = $type === 'customer' ? 'customers' : 'suppliers';
        $statement = $this->db->prepare("SELECT * FROM {$table} WHERE id = ? AND organization_id = ? AND active = 1");
        $statement->execute([$id, Auth::organizationId()]);
        return $statement->fetch();
    }

    private function normalizeLines(array $input, string $documentType): array
    {
        $lines = [];
        $articleRequired = in_array($documentType, ['SALES_INVOICE', 'PURCHASE_INVOICE', 'CREDIT_NOTE'], true);
        $expectedScope = $documentType === 'PURCHASE_INVOICE' ? 'PURCHASES' : 'SALES';
        $articleStatement = $this->db->prepare('SELECT * FROM vat_codes WHERE organization_id = ? AND code = ? AND active = 1 LIMIT 1');
        foreach ($input as $row) {
            $description = trim((string) ($row['description'] ?? ''));
            $quantity = $this->decimal($row['quantity'] ?? 0);
            $unitPrice = $this->decimal($row['unit_price'] ?? 0);
            $discount = max(0.0, min(100.0, $this->decimal($row['discount_percent'] ?? 0)));
            $vatRate = max(0.0, $this->decimal($row['vat_rate'] ?? 0));
            if ($description === '' || $quantity <= 0) {
                continue;
            }
            $vatCode = mb_strtoupper(trim((string) ($row['vat_code'] ?? '')));
            $article = null;
            if ($vatCode !== '') {
                $articleStatement->execute([Auth::organizationId(), $vatCode]);
                $article = $articleStatement->fetch() ?: null;
                if (!$article) throw new InvalidArgumentException('Articolo IVA ' . $vatCode . ' non trovato o non attivo.');
                if (!in_array((string) $article['operation_scope'], ['BOTH', $expectedScope], true)) {
                    throw new InvalidArgumentException('L’articolo IVA ' . $vatCode . ' non è utilizzabile per questo tipo di documento.');
                }
                if ((float) $article['rate'] > 0) $vatRate = (float) $article['rate'];
            } elseif ($articleRequired) {
                throw new InvalidArgumentException('Seleziona l’articolo IVA su ogni riga del documento.');
            }
            $taxable = round($quantity * $unitPrice * (1 - $discount / 100), 2);
            $vat = round($taxable * $vatRate / 100, 2);
            $lines[] = [
                'product_id' => !empty($row['product_id']) ? (int) $row['product_id'] : null,
                'product_code' => trim((string) ($row['product_code'] ?? '')) ?: null,
                'description' => $description,
                'quantity' => round($quantity, 4),
                'unit' => trim((string) ($row['unit'] ?? 'NR')) ?: 'NR',
                'unit_price' => round($unitPrice, 4),
                'discount_percent' => round($discount, 2),
                'taxable_amount' => $taxable,
                'vat_code' => $vatCode ?: null,
                'vat_rate' => round($vatRate, 2),
                'vat_nature' => $article ? ($article['nature'] ?: null) : (trim((string) ($row['vat_nature'] ?? '')) ?: null),
                'vat_description' => $article['description'] ?? null,
                'vat_legal_reference' => $article['legal_reference'] ?? null,
                'vat_reverse_charge' => (int) ($article['reverse_charge'] ?? 0),
                'vat_split_payment' => (int) ($article['split_payment'] ?? 0),
                'vat_fatturapa_type' => $article['fatturapa_type'] ?? null,
                'deductible_percent' => round((float) ($article['deductible_percent'] ?? 100), 2),
                'purchase_classification' => $this->purchaseClassificationForVatArticle((string) ($article['vat_regime'] ?? '')),
                'vat_amount' => $vat,
                'total_amount' => round($taxable + $vat, 2),
            ];
        }
        return $lines;
    }

    private function purchaseClassificationForVatArticle(string $regime): string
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

    private function nextNumber(array $definition, string $date): string
    {
        return (new DocumentNumberService($this->db, Auth::organizationId()))->next($definition['code'], $date);
    }

    private function loadDocument(int $id, string $code, bool $lock = false): array
    {
        $statement = $this->db->prepare('SELECT * FROM documents WHERE id = ? AND organization_id = ? AND document_type = ?' . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute([$id, Auth::organizationId(), $code]);
        $document = $statement->fetch();
        if (!$document) {
            throw new InvalidArgumentException('Documento non trovato.');
        }
        $statement = $this->db->prepare('SELECT * FROM document_lines WHERE document_id = ? AND organization_id = ? ORDER BY line_number');
        $statement->execute([$id, Auth::organizationId()]);
        return [$document, $statement->fetchAll()];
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
}
