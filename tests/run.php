<?php

declare(strict_types=1);

$base = dirname(__DIR__);
$failures = [];
$passes = 0;

$assert = static function (bool $condition, string $message) use (&$failures, &$passes): void {
    if ($condition) {
        $passes++;
    } else {
        $failures[] = $message;
    }
};

$phpFiles = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if ($file->isFile()
        && $file->getExtension() === 'php'
        && !str_contains($file->getPathname(), DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR)) {
        $phpFiles[] = $file->getPathname();
    }
}
foreach ($phpFiles as $file) {
    $command = escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file);
    exec($command, $output, $status);
    $assert($status === 0, 'Errore sintassi: ' . $file . ' (' . implode(' ', $output) . ')');
    $output = [];
}

$modules = require $base . '/config/modules.php';
$assert(count($modules) >= 15, 'Inventario moduli troppo ridotto.');
$schema = '';
foreach (glob($base . '/database/migrations/*.sql') ?: [] as $migration) {
    $schema .= "\n" . file_get_contents($migration);
}
$tableSchemas = [];
preg_match_all('/CREATE TABLE IF NOT EXISTS\s+([a-zA-Z0-9_]+)\s*\((.*?)\)\s*ENGINE/is', $schema, $tableMatches, PREG_SET_ORDER);
foreach ($tableMatches as $match) {
    $tableSchemas[$match[1]] = $match[2];
}
preg_match_all('/ALTER TABLE\s+([a-zA-Z0-9_]+)\s+(.*?);/is', $schema, $alterMatches, PREG_SET_ORDER);
foreach ($alterMatches as $match) {
    if (!isset($tableSchemas[$match[1]])) {
        continue;
    }
    preg_match_all('/(?:ADD|MODIFY)\s+COLUMN\s+`?([a-zA-Z0-9_]+)`?\s+/i', $match[2], $columnMatches);
    foreach ($columnMatches[1] ?? [] as $column) {
        $tableSchemas[$match[1]] .= "\n{$column} ALTERED";
    }
}
$features = require $base . '/config/features.php';
foreach ($modules as $slug => $module) {
    $table = $module['table'];
    $assert(isset($tableSchemas[$table]), "Tabella mancante per {$slug}: {$table}");
    $assert(isset($features[$module['feature'] ?? '']), "Funzionalità non configurata per {$slug}");
    $requiredColumns = array_unique(array_merge($module['columns'], $module['search'], array_keys($module['fields'])));
    foreach ($requiredColumns as $column) {
        $assert((bool) preg_match('/(?:^|\n)\s*`?' . preg_quote($column, '/') . '`?\s+/i', $tableSchemas[$table] ?? ''), "Colonna {$table}.{$column} non trovata nella tabella corretta");
    }
}
foreach ($features as $key => $feature) {
    $assert(isset($feature['label'], $feature['description'], $feature['icon'], $feature['required_tables']), "Configurazione incompleta per funzionalità {$key}");
    foreach ($feature['required_tables'] as $table) {
        $assert(isset($tableSchemas[$table]), "Tabella richiesta {$table} mancante per funzionalità {$key}");
    }
}

$composer = json_decode((string) file_get_contents($base . '/composer.json'), true);
$assert(is_array($composer) && isset($composer['require']['php']), 'composer.json non valido.');
$assert(is_file($base . '/public/index.php') && is_file($base . '/public/.htaccess'), 'Webroot incompleta.');
$assert(is_file($base . '/docs/DATEV_KOINOS_MIGRATION.md'), 'Piano migrazione Koinos mancante.');
$assert(is_file($base . '/docs/ACCOUNTING_PARITY.md'), 'Matrice parità contabile Koinos mancante.');
$documentationIndex = (string) file_get_contents($base . '/docs/README.md');
$customerGuide = (string) file_get_contents($base . '/docs/GUIDA_OPERATIVA_CLIENTE.md');
$monthlyProcedure = (string) file_get_contents($base . '/docs/PROCEDURA_OPERATIVA_MENSILE.md');
$subledgerProcedure = (string) file_get_contents($base . '/docs/PARTITARI_CLIENTI_FORNITORI.md');
$assert(
    str_contains($documentationIndex, 'PROCEDURA_IMPORT_DATEV_2025_2026.md')
    && str_contains($documentationIndex, 'PROCEDURA_OPERATIVA_MENSILE.md')
    && str_contains($documentationIndex, 'PARTITARI_CLIENTI_FORNITORI.md')
    && str_contains($documentationIndex, 'AUDIT_FUNZIONALE_DATEV_2026.md'),
    'Indice della documentazione operativa incompleto.'
);
$assert(
    str_contains($documentationIndex, 'GUIDA_OPERATIVA_CLIENTE.md')
    && str_contains($customerGuide, 'Primo accesso e sicurezza')
    && str_contains($customerGuide, 'Fatture XML FatturaPA')
    && str_contains($customerGuide, 'Mastrini clienti e fornitori')
    && str_contains($customerGuide, 'Checklist operative')
    && str_contains($customerGuide, 'Ambito funzionale e responsabilità'),
    'Guida operativa cliente mancante o incompleta.'
);
$assert(
    str_contains($monthlyProcedure, 'Fatture XML FatturaPA')
    && str_contains($monthlyProcedure, 'Registri IVA storici')
    && str_contains($monthlyProcedure, 'Cambia conto'),
    'Procedura mensile priva dei passaggi operativi essenziali.'
);
$assert(
    str_contains($subledgerProcedure, 'TRADE_RECEIVABLES')
    && str_contains($subledgerProcedure, 'TRADE_PAYABLES')
    && str_contains($subledgerProcedure, 'Riconciliazione dello storico DATEV'),
    'Procedura del partitario clienti/fornitori incompleta.'
);
$assert(is_file($base . '/views/settings/modules.php') && is_file($base . '/views/settings/system.php') && is_file($base . '/views/settings/company.php'), 'Pannello impostazioni incompleto.');
$application = (string) file_get_contents($base . '/app/Core/Application.php');
$assert(str_contains($application, "'/settings/modules'"), 'Rotta gestione moduli mancante.');
$assert(str_contains($application, "'/settings/system'"), 'Rotta stato sistema mancante.');
$assert(str_contains($application, "'/settings/company'"), 'Rotta setup azienda mancante.');
$assert(str_contains($application, "'/settings/users'"), 'Rotta gestione utenti mancante.');
$assert(str_contains($application, "'module' => 'ecommerce', 'permission' => 'public', 'operation' => 'WRITE'"), 'Webhook e-commerce non protetto dalla licenza.');
$assert(str_contains($application, "'/settings/license'"), 'Pannello tecnico licenza mancante.');
$assert(substr_count($application, "'permission' => 'settings.license', 'operation' => 'TECHNICAL'") === 4, 'Le operazioni licenza devono restare accessibili in modalità limitata.');
$assert(str_contains($application, "'/settings/domains'") && substr_count($application, "'permission' => 'settings.domains', 'operation' => 'TECHNICAL'") === 4, 'Pannello tecnico domini personalizzati incompleto.');
$assert(isset($tableSchemas['custom_domains'], $tableSchemas['custom_domain_events']), 'Schema domini personalizzati mancante.');
$assert(is_file($base . '/app/Service/PleskApiClient.php') && is_file($base . '/app/Service/CustomDomainService.php'), 'Automazione Plesk per domini personalizzati incompleta.');
$customDomainService = (string) file_get_contents($base . '/app/Service/CustomDomainService.php');
$pleskClient = (string) file_get_contents($base . '/app/Service/PleskApiClient.php');
$customDomainController = (string) file_get_contents($base . '/app/Controller/CustomDomainController.php');
$layoutView = (string) file_get_contents($base . '/views/layout.php');
$assert(str_contains($customDomainService, 'dns_get_record') && str_contains($customDomainService, 'verify_peer_name'), 'Verifica DNS/TLS dei domini personalizzati incompleta.');
$assert(str_contains($pleskClient, '<site-alias><create>') && str_contains($pleskClient, '<site-alias><get>') && str_contains($pleskClient, '<site-alias><delete>') && str_contains($pleskClient, "'KEY' => \$key"), 'Richieste XML API Plesk incomplete.');
$assert(str_contains($pleskClient, 'ensureAlias') && str_contains($pleskClient, "info/site-id") && str_contains($customDomainService, 'ensureAlias'), 'Riconciliazione effettiva degli alias Plesk incompleta.');
$assert(str_contains($pleskClient, 'issueCertificateWithAliases') && str_contains($pleskClient, "'-aliases'") && str_contains($pleskClient, "api/v2/cli/") && str_contains($customDomainService, 'SSL_ISSUE'), 'Emissione automatica SSL It! per gli alias incompleta.');
$assert(str_contains($pleskClient, "'-seo-redirect', 'false'") && str_contains($pleskClient, "'-status', 'enabled'"), 'L’alias personalizzato non deve reindirizzare al dominio tecnico.');
$assert(substr_count($customDomainController, "requireRoles(['OWNER', 'ADMIN'])") === 4 && !str_contains($customDomainController, 'requireSuperuser()'), 'I domini personalizzati devono essere gestiti dagli amministratori aziendali.');
$assert(str_contains($layoutView, "Auth::isAdmin()") && str_contains($layoutView, 'Dominio personalizzato'), 'Voce dominio personalizzato mancante dal menu amministratore.');
$aliasProvision = strpos($customDomainService, 'ensureAlias(');
$dnsVerification = strpos($customDomainService, 'dnsPointsTo(', $aliasProvision === false ? 0 : $aliasProvision);
$assert($aliasProvision !== false && $dnsVerification !== false && $aliasProvision < $dnsVerification, 'L’alias Plesk deve essere predisposto prima della verifica CNAME.');
$assert(!str_contains($schema, 'PLESK_API_KEY'), 'La chiave API Plesk non deve essere memorizzata nel database.');
$assert(str_contains($application, "'/accounting/vat-registers'"), 'Rotta registri IVA mancante.');
$assert(str_contains($application, "'/accounting/vat-settlements'"), 'Rotta liquidazioni IVA mancante.');
$assert(str_contains($application, "'/accounting/vat-settlements/{id}/export/{format}'"), 'Esportazione analitica liquidazione IVA mancante.');
$assert(str_contains($application, "'/accounting/setup'"), 'Rotta configurazione piano dei conti mancante.');
$assert(str_contains($application, "'/accounting/treasury'"), 'Rotta tesoreria e partite mancante.');
$assert(str_contains($application, "'/accounting/compliance'"), 'Rotta adempimenti e chiusure mancante.');
$assert(str_contains($application, "'/accounting/compliance/lipe/{id}/export/{format}'"), 'Esportazione completa del raccordo LIPE mancante.');
$assert(str_contains($application, "'/settings/endpoints'"), 'Rotta endpoint fatturazione elettronica mancante.');
$assert(str_contains($application, "'/r/{module}/vat-lookup'") && is_file($base . '/app/Service/VatLookupService.php'), 'Verifica assistita Partita IVA mancante.');
$assert(str_contains($application, "'/imports/einvoice/pull'") && is_file($base . '/app/Service/InboundInvoiceService.php'), 'Ricezione fatture passive da endpoint mancante.');
$assert(is_file($base . '/app/Service/PartyAutomationService.php'), 'Automatismi anagrafici e scadenze mancanti.');
$platformController = (string) file_get_contents($base . '/app/Controller/PlatformController.php');
$companySettingsView = (string) file_get_contents($base . '/views/settings/company.php');
$userEditView = (string) file_get_contents($base . '/views/settings/user-edit.php');
$credentialJs = (string) file_get_contents($base . '/public/assets/app.js');
$createUserStart = strpos($platformController, 'public function createUser');
$createUserEnd = strpos($platformController, 'public function toggleUser', $createUserStart ?: 0);
$createUserBlock = $createUserStart !== false && $createUserEnd !== false ? substr($platformController, $createUserStart, $createUserEnd - $createUserStart) : '';
$assert(str_contains($platformController, 'assertStoredPassword') && substr_count($platformController, 'password_verify($password, $storedHash)') === 1, 'Le password dei nuovi utenti devono essere verificate dopo il salvataggio.');
$assert(str_contains($createUserBlock, '$userId = (int) $this->db->lastInsertId();') && strpos($createUserBlock, '$userId = (int) $this->db->lastInsertId();') < strpos($createUserBlock, '$this->db->commit();'), 'L’ID utente deve essere acquisito prima del commit MySQL.');
$assert(substr_count($companySettingsView, 'data-copy-target=') === 2 && str_contains($credentialJs, 'navigator.clipboard'), 'Email e password temporanea devono poter essere copiate senza trascrizione manuale.');
$assert(
    str_contains($application, "'/settings/users/{id}/edit'")
    && str_contains($application, "'/settings/users/{id}/update'")
    && str_contains($platformController, 'public function updateUser')
    && str_contains($companySettingsView, '>Modifica</a>')
    && str_contains($userEditView, 'name="role"'),
    'Modifica utenti e ruoli incompleta.'
);
$assert(
    str_contains($platformController, 'assertOwnerContinuity')
    && str_contains($platformController, "role = 'OWNER' AND active = 1")
    && str_contains($platformController, 'ORDER BY id FOR UPDATE')
    && str_contains($platformController, 'Non puoi disattivare il tuo stesso account.'),
    'Vincoli di sicurezza per Titolare e auto-disattivazione mancanti.'
);
$assert(str_contains($schema, 'payment_month_end') && str_contains($schema, 'withholding_taxable_percent'), 'Schema automatismi pagamento/ritenuta incompleto.');
$assert(str_contains($application, "'/r/{module}/export/{format}'"), 'Esportazioni PDF/XLSX/CSV degli archivi mancanti.');
$assert(str_contains($application, "'/documents/{type}/export/{format}'"), 'Esportazioni documenti filtrati mancanti.');
$assert(str_contains($application, "'/accounting/ledger/{id}/export/{format}'"), 'Esportazioni mastrino mancanti.');
$assert(str_contains($application, "'/accounting/subledgers'") && str_contains($application, "'/accounting/subledgers/export/{format}'"), 'Rotte del partitario clienti/fornitori mancanti.');
$assert(is_file($base . '/app/Service/PartyLedgerService.php') && is_file($base . '/views/accounting/subledgers.php'), 'Partitario analitico clienti/fornitori incompleto.');
$subledgerView = (string) file_get_contents($base . '/views/accounting/subledgers.php');
$assert(
    str_contains($subledgerView, "['party_id' => \$party['id']]")
    && str_contains($subledgerView, "'#scheda'")
    && str_contains($subledgerView, '>Apri scheda</a>')
    && str_contains($subledgerView, 'Stampa scheda contabile PDF'),
    'L’apertura del dettaglio del sottoconto deve conservare il soggetto selezionato e portare alla scheda analitica.'
);
$assert(is_file($base . '/app/Service/TabularExportService.php'), 'Servizio esportazioni tabellari mancante.');
$tabularExport = (string) file_get_contents($base . '/app/Service/TabularExportService.php');
$assert(str_contains($tabularExport, "['pdf', 'xlsx', 'csv']") && str_contains($tabularExport, "setPaper('A4', 'landscape')"), 'Formati tabellari o PDF tecnico orizzontale incompleti.');
$assert(str_contains($tabularExport, 'lipePdfContent')
    && str_contains($tabularExport, 'Riepilogo mensile')
    && str_contains($tabularExport, 'Liquidazioni collegate')
    && str_contains($tabularExport, 'Controlli di riconciliazione')
    && str_contains($tabularExport, 'excluded_document_purchase_vat'),
    'Gli export LIPE devono includere riepilogo, liquidazioni e controlli di riconciliazione.');
$assert(str_contains($tabularExport, 'partyLedgerPdfContent')
    && str_contains($tabularExport, 'SCHEDA CONTABILE')
    && str_contains($tabularExport, "setPaper('A4', 'portrait')")
    && str_contains($tabularExport, 'Progressivi antecedenti'),
    'Manca la scheda contabile professionale PDF per cliente/fornitore.');
$appJs = (string) file_get_contents($base . '/public/assets/app.js');
$assert(str_contains($appJs, 'data-table-search') && str_contains($appJs, 'application/vnd.ms-excel'), 'Ricerca ed esportazione delle tabelle operative mancanti.');
$documentController = (string) file_get_contents($base . '/app/Controller/DocumentController.php');
$documentIndex = (string) file_get_contents($base . '/views/documents/index.php');
$assert(str_contains($documentController, "ceil(\$total / \$perPage)") && str_contains($documentController, '$allowedSort'), 'Paginazione o ordinamento server dei documenti mancanti.');
$assert(
    str_contains($documentController, ':search_number')
    && str_contains($documentController, ':search_counterparty')
    && str_contains($documentController, ':search_subject')
    && !str_contains($documentController, 'number LIKE :search OR'),
    'La ricerca documenti deve usare placeholder distinti con PDO MySQL nativo.'
);
$assert(str_contains($documentController, 'documents compatibility fallback') && str_contains($documentController, 'LIMIT 1500'), 'Fallback compatibile degli elenchi documentali mancante.');
$assert(str_contains($documentIndex, "function_exists('mb_strtolower')"), 'Il rendering documenti deve funzionare anche senza mbstring nel runtime web.');
$assert(str_contains($documentIndex, 'filter-toolbar-card') && str_contains($documentIndex, 'sort-link') && str_contains($documentIndex, 'Paginazione documenti'), 'Toolbar, intestazioni ordinabili o paginazione documenti incomplete.');
$assert(str_contains($appJs, 'client-sortable-header') && str_contains($appJs, 'client-pagination'), 'Ordinamento e paginazione delle tabelle operative mancanti.');
$assert(str_contains($appJs, "document.querySelectorAll('.table-wrap table')") && str_contains($appJs, 'data-table-date-from') && str_contains($appJs, 'data-table-party'), 'Il componente tabella universale non copre filtri data e controparte.');
$assert(str_contains($appJs, "!table.closest('form')") && str_contains($appJs, "!table.matches('.line-table')"), 'Le griglie di inserimento devono essere escluse da filtri e paginazione.');
$parityRoutes = ['/operations/logistics', '/operations/projects', '/operations/communications', '/operations/hr', '/operations/ecommerce', '/operations/rental', '/operations/calendar', '/reports/management'];
foreach ($parityRoutes as $route) {
    $assert(str_contains($application, "'{$route}"), "Rotta parità funzionale mancante: {$route}");
}
$workspaceRoutes = [
    '/workspace/search', '/workspace/notifications', '/workspace/onboarding', '/workspace/views',
    '/professional', '/professional/prints', '/professional/filings', '/professional/bank-statements',
    '/professional/reconciliation/suggest',
];
foreach ($workspaceRoutes as $route) {
    $assert(str_contains($application, "'{$route}"), "Rotta workspace professionale mancante: {$route}");
}
$parityServices = ['DocumentWorkflowService','InventoryService','ProjectService','MailService','LeaveService','EcommerceService','RentalService','CalendarService','PayrollService','ManagementReportService'];
foreach ($parityServices as $service) {
    $assert(is_file($base . '/app/Service/' . $service . '.php'), "Servizio parità mancante: {$service}");
}
$assert(str_contains($application, 'ErrorReporter::report'), 'Registrazione errori applicativi mancante.');
$platformController = (string) file_get_contents($base . '/app/Controller/PlatformController.php');
$settingsController = (string) file_get_contents($base . '/app/Controller/SettingsController.php');
$auth = (string) file_get_contents($base . '/app/Core/Auth.php');
$assert(str_contains($platformController, 'requireSuperuser()'), 'Setup piattaforma non protetto dal ruolo superuser.');
$systemResetService = (string) file_get_contents($base . '/app/Service/SystemResetService.php');
$systemView = (string) file_get_contents($base . '/views/settings/system.php');
$assert(str_contains($settingsController, 'function resetSystem()') && str_contains($settingsController, 'requireSuperuser()'), 'Ripristino sistema non protetto dal superuser.');
$assert(str_contains($settingsController, "password_verify(\$password, \$hash)") && str_contains($settingsController, "'RESET LUNA2'"), 'Conferme forti del ripristino sistema mancanti.');
$assert(str_contains($systemResetService, "'migrations'") && str_contains($systemResetService, "'instance_identity'") && str_contains($systemResetService, "'licenses'"), 'Dati tecnici protetti dal ripristino incompleti.');
$assert(str_contains($systemResetService, "DELETE FROM users WHERE id <> ?") && str_contains($systemResetService, "DELETE FROM organizations WHERE id <> ?"), 'Modalità solo superuser incompleta.');
$assert(str_contains($systemView, 'name="user_policy"') && str_contains($systemView, 'name="backup_confirmed"'), 'Scelta conservazione utenti o conferma backup mancanti.');
$assert(str_contains($application, "'/settings/system/reset'") && str_contains($application, "[SettingsController::class, 'resetSystem']"), 'Rotta protetta del ripristino sistema mancante.');
$assert(str_contains($settingsController, 'requireOrganizationAdministrator()'), 'Gestione moduli non disponibile agli amministratori aziendali.');
$assert(str_contains($platformController, "requireRoles(['OWNER', 'ADMIN'])"), 'Pannello azienda e utenti non disponibile agli amministratori aziendali.');
$assert(str_contains($auth, "=== 'SUPERUSER'"), 'Ruolo SUPERUSER non gestito dall’autenticazione.');
$assert(str_contains($auth, "'password_mismatch'") && str_contains($auth, 'password_needs_rehash'), 'Diagnostica sicura o aggiornamento hash del login mancanti.');
$assert(str_contains($schema, "ENUM('SUPERUSER','OWNER','ADMIN'"), 'Migrazione ruolo SUPERUSER mancante.');
$assert(str_contains($schema, "account_type ENUM('HUMAN','SYSTEM','TECHNICAL')"), 'Classificazione utenti licenziati mancante.');
$assert(is_file($base . '/app/Service/UserLimitService.php'), 'Servizio limite utenti mancante.');
$accountingController = (string) file_get_contents($base . '/app/Controller/AccountingController.php');
$accountingService = (string) file_get_contents($base . '/app/Service/AccountingService.php');
$vatService = (string) file_get_contents($base . '/app/Service/VatService.php');
$assert(str_contains($accountingController, 'saveVatMovement') && str_contains($accountingController, 'calculateVatSettlement'), 'Workflow IVA controller incompleto.');
$assert(str_contains($accountingService, 'saveManual') && str_contains($accountingService, 'postDraft'), 'Workflow prima nota con bozze incompleto.');
$assert(str_contains($accountingService, 'assertAccountsBelongToOrganization'), 'Validazione tenant dei conti mancante.');
$assert(str_contains($vatService, 'syncDocument') && str_contains($vatService, 'assertPeriodOpen'), 'Sincronizzazione IVA o blocco periodo mancante.');
$assert(isset($tableSchemas['vat_settlement_details']), 'Dettaglio liquidazioni IVA mancante.');
$assert(str_contains($schema, 'vat_settlement_details'), 'Storico di dettaglio delle liquidazioni IVA mancante.');
$assert(str_contains($schema, 'ADD COLUMN vat_rate DECIMAL(5,2)') && str_contains($schema, 'vat_legal_reference'), 'Snapshot fiscali per stampe IVA mancanti.');
$advancedAccountingTables = [
    'accounting_settings', 'vat_registers', 'accounting_causes', 'accounting_account_mappings',
    'accounting_open_items', 'payment_allocations', 'vat_cash_events', 'vat_adjustments',
    'lipe_communications', 'vat_annual_summaries', 'accounting_period_locks', 'accounting_closing_runs',
    'accounting_adjustment_schedules', 'fixed_asset_categories', 'withholding_records', 'api_endpoint_configs',
];
foreach ($advancedAccountingTables as $table) {
    $assert(isset($tableSchemas[$table]), "Tabella contabile avanzata mancante: {$table}");
}
$professionalTables = [
    'user_preferences', 'saved_views', 'workspace_notifications', 'onboarding_progress', 'bulk_operations',
    'official_print_runs', 'compliance_filing_runs', 'bank_statement_imports', 'bank_reconciliation_suggestions',
];
foreach ($professionalTables as $table) {
    $assert(isset($tableSchemas[$table]), "Tabella workspace professionale mancante: {$table}");
}
$assert(str_contains($tableSchemas['bank_transactions'] ?? '', 'bank_statement_import_id ALTERED'), 'Collegamento tra movimenti ed estratti conto mancante.');
$assert(str_contains($schema, "normal_balance ENUM('DEBIT','CREDIT')") && str_contains($schema, 'statement_section'), 'Classificazione avanzata del piano dei conti mancante.');
$assert(str_contains($schema, 'secret_reference') && !str_contains($schema, 'secret_value'), 'Gli endpoint devono memorizzare riferimenti e non segreti.');
$assert(is_file($base . '/views/accounting/vat-registers.php') && is_file($base . '/views/accounting/vat-settlements.php') && is_file($base . '/views/accounting/vat-settlement.php'), 'Interfaccia IVA incompleta.');
$renderAccountingView = static function (string $file, array $variables) use ($base): string {
    extract($variables, EXTR_SKIP);
    ob_start();
    require $base . '/views/accounting/' . $file . '.php';
    return (string) ob_get_clean();
};
require_once $base . '/vendor/autoload.php';
// La fondazione autorizzativa deve restare verificabile senza connessione al database.
$permissionConfig = require $base . '/config/permissions.php';
$permissionGate = new \Luna\Core\PermissionGate($permissionConfig);
$assert($permissionGate->family('OWNER') === 'ROLE_COMPANY_ADMIN', 'OWNER non mappato ad amministratore aziendale.');
$assert($permissionGate->family('ACCOUNTANT') === 'ROLE_OPERATOR', 'Profilo contabile non mappato alla famiglia operatore.');
$assert($permissionGate->allows('VIEWER', 'accounting.read'), 'Il profilo sola lettura deve poter consultare.');
$assert($permissionGate->allows('VIEWER', 'accounting.export'), 'Il profilo sola lettura deve poter esportare.');
$assert(!$permissionGate->allows('VIEWER', 'accounting.write'), 'Il profilo sola lettura non deve poter modificare.');
$assert($permissionGate->allows('ACCOUNTANT', 'accounting.write'), 'Il profilo contabile deve poter operare in contabilità.');
$assert($permissionGate->allows('MANAGER', 'projects.approve') && !$permissionGate->allows('MANAGER', 'projects.write'), 'Permessi del responsabile non coerenti.');
$assert($permissionGate->enforcement() === 'shadow', 'Il rollout iniziale delle autorizzazioni deve essere shadow.');

$routeSamples = [
    ['POST', '/accounting/journal/save', true, 'accounting', 'WRITE'],
    ['GET', '/accounting/ledger/{id}/export/{format}', true, 'accounting', 'EXPORT'],
    ['POST', '/operations/logistics/transfers/{id}/confirm', true, 'inventory', 'APPROVE'],
    ['GET', '/operations/communications', true, 'communications', 'READ'],
    ['GET', '/documents/{type}', true, null, 'READ'],
    ['GET', '/health', false, null, 'PUBLIC'],
];
foreach ($routeSamples as [$method, $pattern, $authRequired, $expectedModule, $expectedOperation]) {
    $policy = \Luna\Core\RoutePolicyCatalog::classify($method, $pattern, $authRequired);
    $assert($policy['module'] === $expectedModule, "Modulo policy errato per {$method} {$pattern}");
    $assert($policy['operation'] === $expectedOperation, "Operazione policy errata per {$method} {$pattern}");
    $assert($policy['permission'] !== '', "Permesso policy mancante per {$method} {$pattern}");
}
$documentPolicy = \Luna\Core\RoutePolicyCatalog::classify('GET', '/documents/{type}', true);
$assert(($documentPolicy['dynamic'] ?? null) === 'document_type', 'Policy dinamica vendite/acquisti mancante.');

$licenseSource = (string) file_get_contents($base . '/app/Core/LicenseService.php');
$assert(str_contains($licenseSource, "['shadow', 'warn', 'enforce']"), 'Modalità progressive della licenza mancanti.');
$assert(str_contains($licenseSource, "['PUBLIC', 'READ', 'EXPORT', 'TECHNICAL']"), 'Matrice operazioni in modalità limitata incompleta.');
$assert(isset($tableSchemas['instance_identity'], $tableSchemas['licenses'], $tableSchemas['license_modules'], $tableSchemas['license_sync_logs'], $tableSchemas['license_overrides']), 'Schema fondazione licenza incompleto.');
$assert(isset($tableSchemas['license_module_history']), 'Storico entitlement per downgrade mancante.');
$licenseLifecycle = (string) file_get_contents($base . '/app/Service/LicenseLifecycleService.php');
$licenseClient = (string) file_get_contents($base . '/app/Service/LicenseApiClient.php');
$licenseCipher = (string) file_get_contents($base . '/app/Core/LicenseKeyCipher.php');
$licenseVerifier = (string) file_get_contents($base . '/app/Core/LicenseSignatureVerifier.php');
$assert(str_contains($licenseCipher, "aes-256-gcm") && str_contains($licenseCipher, 'APP_KEY'), 'Cifratura autenticata della chiave licenza mancante.');
$assert(str_contains($licenseClient, "hash_hmac('sha256'") && str_contains($licenseClient, 'X-Luna-Nonce'), 'Firma HMAC o protezione replay richiesta mancanti.');
$assert(str_contains($licenseClient, "parse_url(\$baseUrl, PHP_URL_SCHEME) !== 'https'"), 'Endpoint licenze non vincolato a HTTPS.');
$assert(str_contains($licenseVerifier, 'sodium_crypto_sign_verify_detached') && str_contains($licenseVerifier, 'canonicalJson'), 'Verifica Ed25519 del payload mancante.');
$assert(str_contains($licenseLifecycle, 'DATE_ADD(NOW(), INTERVAL 7 DAY)') && str_contains($licenseLifecycle, 'license_module_history'), 'Grace period o storico moduli mancanti.');
$assert(str_contains($licenseLifecycle, 'assertCustomerOrganization') && str_contains($licenseLifecycle, "'licensed_organization_id' => \$organizationId > 0"), 'Il binding azienda deve usare esclusivamente un ID locale verificato.');
$assert(is_file($base . '/views/settings/license.php') && is_file($base . '/app/Controller/LicenseController.php'), 'Interfaccia tecnica licenza incompleta.');
if (function_exists('openssl_encrypt')) {
    $previousAppKey = getenv('APP_KEY');
    putenv('APP_KEY=base64:' . base64_encode(str_repeat('K', 32)));
    try {
        $cipher = new \Luna\Core\LicenseKeyCipher();
        $encryptedKey = $cipher->encrypt('LUNA-TEST-LICENSE-123456789');
        $assert($encryptedKey !== 'LUNA-TEST-LICENSE-123456789' && $cipher->decrypt($encryptedKey) === 'LUNA-TEST-LICENSE-123456789', 'Round-trip cifratura licenza non riuscito.');
        $assert(!str_contains($encryptedKey, 'TEST-LICENSE'), 'La chiave licenza compare nel ciphertext.');
    } catch (Throwable $exception) {
        $assert(false, 'Errore test cifratura licenza: ' . $exception->getMessage());
    } finally {
        $previousAppKey === false ? putenv('APP_KEY') : putenv('APP_KEY=' . $previousAppKey);
    }
}
if (function_exists('sodium_crypto_sign_keypair')) {
    $previousPublicKey = getenv('LUNA_LICENSE_PUBLIC_KEY');
    try {
        $keyPair = sodium_crypto_sign_keypair();
        $publicKey = sodium_crypto_sign_publickey($keyPair);
        $secretKey = sodium_crypto_sign_secretkey($keyPair);
        putenv('LUNA_LICENSE_PUBLIC_KEY=base64:' . base64_encode($publicKey));
        $signedTestPayload = ['modules' => ['accounting'], 'plan_code' => 'TEST', 'status' => 'ACTIVE'];
        $signature = base64_encode(sodium_crypto_sign_detached(\Luna\Core\LicenseSignatureVerifier::canonicalJson($signedTestPayload), $secretKey));
        (new \Luna\Core\LicenseSignatureVerifier())->verify($signedTestPayload, $signature);
        $tamperRejected = false;
        try {
            (new \Luna\Core\LicenseSignatureVerifier())->verify($signedTestPayload + ['max_users' => 999], $signature);
        } catch (Throwable) {
            $tamperRejected = true;
        }
        $assert($tamperRejected, 'Un payload licenza alterato deve essere rifiutato.');
    } catch (Throwable $exception) {
        $assert(false, 'Errore test firma licenza: ' . $exception->getMessage());
    } finally {
        $previousPublicKey === false ? putenv('LUNA_LICENSE_PUBLIC_KEY') : putenv('LUNA_LICENSE_PUBLIC_KEY=' . $previousPublicKey);
    }
}
$_SESSION = [];
try {
    $renderedAccounting = '';
    $renderedAccounting .= $renderAccountingView('journal', ['entries' => [], 'totals' => ['debit' => 0, 'credit' => 0, 'drafts' => 0], 'from' => '2026-01-01', 'to' => '2026-12-31', 'status' => '', 'type' => '', 'search' => '', 'accountId' => 0, 'accounts' => []]);
    $renderedAccounting .= $renderAccountingView('form', ['accounts' => [], 'entry' => ['entry_date' => '2026-01-01', 'competence_date' => '2026-01-01', 'entry_type' => 'MANUAL'], 'lines' => []]);
    $entry = ['id' => 1, 'protocol_number' => 'GEN-2026-000001', 'description' => 'Test', 'entry_date' => '2026-01-01', 'entry_type' => 'MANUAL', 'counterparty' => null, 'status' => 'DRAFT', 'source_type' => 'MANUAL', 'total_debit' => 0, 'total_credit' => 0, 'document_number' => null, 'notes' => null];
    $renderedAccounting .= $renderAccountingView('entry', ['entry' => $entry, 'lines' => []]);
    $renderedAccounting .= $renderAccountingView('trial-balance', ['sections' => ['ASSET'=>[],'LIABILITY'=>[],'EQUITY'=>[],'REVENUE'=>[],'EXPENSE'=>[]], 'totals' => ['debit'=>0,'credit'=>0,'assets'=>0,'liabilities'=>0,'expenses'=>0,'revenues'=>0,'profit_loss'=>0,'balance_assets'=>0,'balance_liabilities'=>0], 'opening' => ['posted'=>false,'carried'=>false,'adjustment'=>0], 'from' => '2026-01-01', 'to' => '2026-12-31', 'search' => '', 'accountType' => '']);
    $renderedAccounting .= $renderAccountingView('vat-registers', ['register' => 'SALES', 'year' => 2026, 'month' => 1, 'search' => '', 'movements' => [], 'summary' => [], 'totals' => ['taxable' => 0, 'vat' => 0, 'deductible' => 0], 'vatCodes' => []]);
    $renderedAccounting .= $renderAccountingView('vat-settlements', ['settlements' => [], 'year' => 2026]);
    $settlement = ['id' => 1, 'period_type' => 'MONTHLY', 'period_year' => 2026, 'period_number' => 1, 'calculated_at' => '2026-02-01', 'updated_at' => '2026-02-01', 'status' => 'CALCULATED', 'vat_debit' => 0, 'vat_credit' => 0, 'previous_credit' => 0, 'interest_amount' => 0, 'balance' => 0, 'notes' => null];
    $renderedAccounting .= $renderAccountingView('vat-settlement', ['settlement' => $settlement, 'details' => []]);
    $renderedAccounting .= $renderAccountingView('setup', ['accounts' => [], 'settings' => [], 'registers' => [], 'causes' => [], 'mappings' => [], 'mappingLabels' => []]);
    $renderedAccounting .= $renderAccountingView('treasury', ['direction' => '', 'openItems' => [], 'payments' => [], 'bankAccounts' => [], 'bankTransactions' => [], 'links' => [], 'withholdings' => [], 'accounts' => []]);
    $periodStart = new DateTimeImmutable('2026-01-01');
    $periodEnd = new DateTimeImmutable('2026-12-31');
    $lipeRow = ['id' => 7, 'quarter_number' => 3, 'schema_version' => '2026-draft', 'validation_json' => '{"valid":true,"errors":[]}', 'status' => 'DRAFT', 'updated_at' => '2026-11-24 10:00:00'];
    $renderedAccounting .= $renderAccountingView('compliance', ['year' => 2026, 'adjustments' => [], 'lipe' => [$lipeRow], 'annual' => [], 'closingRuns' => [], 'schedules' => [], 'categories' => [], 'assets' => [], 'depreciations' => [], 'accounts' => [], 'statements' => [], 'statementTotals' => [], 'periodStart' => $periodStart, 'periodEnd' => $periodEnd]);
    $assert(str_contains($renderedAccounting, 'Prima nota') && str_contains($renderedAccounting, 'Registri IVA') && str_contains($renderedAccounting, 'Liquidazioni IVA'), 'Rendering viste contabili incompleto.');
    $assert(str_contains($renderedAccounting, 'Piano dei conti') && str_contains($renderedAccounting, 'Tesoreria e partite') && str_contains($renderedAccounting, 'Adempimenti, bilancio e cespiti'), 'Rendering contabilità avanzata incompleto.');
    $assert(str_contains($renderedAccounting, '/accounting/compliance/lipe/7/export/pdf')
        && str_contains($renderedAccounting, '/accounting/compliance/lipe/7/export/xlsx')
        && str_contains($renderedAccounting, '/accounting/compliance/lipe/7/export/csv'),
        'Pulsanti di esportazione del raccordo LIPE mancanti.');
} catch (Throwable $exception) {
    $assert(false, 'Errore rendering viste contabili: ' . $exception->getMessage());
}
$renderView = static function (string $file, array $variables) use ($base): string {
    extract($variables, EXTR_SKIP);
    ob_start();
    require $base . '/views/' . $file . '.php';
    return (string) ob_get_clean();
};
try {
    $renderedOperations = '';
    $renderedOperations .= $renderView('operations/logistics', ['balances'=>[],'transfers'=>[],'picks'=>[],'warehouses'=>[],'products'=>[],'orders'=>[]]);
    $renderedOperations .= $renderView('operations/projects', ['projects'=>[],'project'=>null,'metrics'=>[],'time'=>[],'expenses'=>[],'milestones'=>[],'users'=>[]]);
    $renderedOperations .= $renderView('operations/communications', ['settings'=>[],'messages'=>[],'documents'=>[]]);
    $renderedOperations .= $renderView('operations/hr', ['leaves'=>[],'balances'=>[],'users'=>[],'runs'=>[],'configs'=>[],'admin'=>false]);
    $renderedOperations .= $renderView('operations/ecommerce', ['channels'=>[],'orders'=>[],'catalog'=>[],'queue'=>[]]);
    $renderedOperations .= $renderView('operations/rental', ['contracts'=>[],'tickets'=>[],'deadlines'=>[],'users'=>[]]);
    $renderedOperations .= $renderView('operations/calendar', ['accounts'=>[],'events'=>[],'logs'=>[],'users'=>[]]);
    $renderedOperations .= $renderView('operations/reports', ['exports'=>[]]);
    $assert(str_contains($renderedOperations, 'Logistica e magazzino') && str_contains($renderedOperations, 'Consuntivazione commesse'), 'Rendering pannelli operativi incompleto.');
    $assert(str_contains($renderedOperations, 'Canali e-commerce') && str_contains($renderedOperations, 'Report direzionali'), 'Rendering integrazioni o report incompleto.');
} catch (Throwable $exception) {
    $assert(false, 'Errore rendering pannelli operativi: ' . $exception->getMessage());
}
try {
    $_SERVER['REQUEST_URI'] = '/r/customers';
    $renderedWorkspace = [];
    $renderedWorkspace[] = $renderView('workspace/search', ['query' => 'rossi', 'results' => []]);
    $renderedWorkspace[] = $renderView('workspace/notifications', ['notifications' => []]);
    $renderedWorkspace[] = $renderView('workspace/onboarding', [
        'onboarding' => ['percentage' => 0, 'completed' => 0, 'total' => 1, 'steps' => [[
            'key' => 'company', 'title' => 'Profilo aziendale', 'description' => 'Dati fiscali',
            'url' => '/settings/company', 'automatic' => true, 'manual' => false, 'completed' => false, 'notes' => null,
        ]]],
        'quality' => [['label' => 'Scritture contabili quadrate', 'count' => 0, 'ok' => true, 'url' => '/accounting/journal', 'severity' => 'danger']],
    ]);
    $renderedWorkspace[] = $renderView('professional/index', [
        'prints' => [], 'filings' => [], 'imports' => [], 'suggestions' => [],
        'quality' => [['label' => 'Scritture contabili quadrate', 'count' => 0, 'ok' => true, 'url' => '/accounting/journal', 'severity' => 'danger']],
        'bankAccounts' => [], 'endpoints' => [],
        'printTypes' => ['JOURNAL' => 'Libro giornale'], 'filingTypes' => ['F24' => 'Deleghe F24'],
    ]);
    $resourceModule = [
        'group' => 'Anagrafiche', 'title' => 'Clienti', 'singular' => 'Cliente',
        'columns' => ['business_name', 'active'],
        'fields' => [
            'business_name' => ['label' => 'Ragione sociale', 'type' => 'text'],
            'active' => ['label' => 'Attivo', 'type' => 'checkbox'],
        ],
    ];
    $renderedWorkspace[] = $renderView('resource/index', [
        'slug' => 'customers', 'module' => $resourceModule, 'rows' => [], 'search' => '',
        'filters' => ['active' => ''], 'filterFields' => ['active' => $resourceModule['fields']['active']],
        'dateFrom' => [], 'dateTo' => [],
        'sort' => 'id', 'direction' => 'DESC', 'perPage' => 50, 'page' => 1, 'pages' => 1,
        'total' => 0, 'savedViews' => [],
    ]);
    $joinedWorkspace = implode("\n", $renderedWorkspace);
    $assert(str_contains($joinedWorkspace, 'Centro professionale') && str_contains($joinedWorkspace, 'Configurazione aziendale'), 'Rendering workspace professionale incompleto.');
    $assert(str_contains($joinedWorkspace, 'Operazione massiva') && str_contains($joinedWorkspace, 'Ricerca globale'), 'Rendering UX archivi o ricerca incompleto.');
    if (class_exists(DOMDocument::class)) {
        foreach ($renderedWorkspace as $index => $html) {
            $dom = new DOMDocument();
            $previous = libxml_use_internal_errors(true);
            $loaded = $dom->loadHTML('<!doctype html><html><body><main>' . $html . '</main></body></html>', LIBXML_NONET);
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            $assert($loaded, "HTML non analizzabile nella vista workspace {$index}.");
            $ids = [];
            foreach ($dom->getElementsByTagName('*') as $element) {
                if ($element->hasAttribute('id')) {
                    $id = $element->getAttribute('id');
                    $assert(!isset($ids[$id]), "ID HTML duplicato {$id} nella vista workspace {$index}.");
                    $ids[$id] = true;
                }
            }
        }
    }
} catch (Throwable $exception) {
    $assert(false, 'Errore rendering workspace professionale: ' . $exception->getMessage());
}
$workspaceService = (string) file_get_contents($base . '/app/Service/WorkspaceService.php');
$complianceWorkspaceService = (string) file_get_contents($base . '/app/Service/ComplianceWorkspaceService.php');
$officialPrintService = (string) file_get_contents($base . '/app/Service/OfficialPrintService.php');
$vatService = (string) file_get_contents($base . '/app/Service/VatService.php');
$trialBalanceView = (string) file_get_contents($base . '/views/accounting/trial-balance.php');
$trialBalanceService = (string) file_get_contents($base . '/app/Service/TrialBalanceService.php');
$ledgerService = (string) file_get_contents($base . '/app/Service/LedgerReportService.php');
$importService = (string) file_get_contents($base . '/app/Service/ImportService.php');
$vatRegistersView = (string) file_get_contents($base . '/views/accounting/vat-registers.php');
$vatSettlementView = (string) file_get_contents($base . '/views/accounting/vat-settlement.php');
$assert(str_contains($vatSettlementView, 'data-no-table-tools')
    && str_contains($vatSettlementView, 'Scarica PDF fiscale')
    && str_contains((string) file_get_contents($base . '/app/Service/TabularExportService.php'), 'vatSettlementPdfContent'),
    'La liquidazione IVA usa il PDF fiscale server-side e non la stampa della pagina web.');
$importPreviewView = (string) file_get_contents($base . '/views/imports/preview.php');
$assert(str_contains($trialBalanceView, 'Stato patrimoniale') && str_contains($trialBalanceView, 'Conto economico') && str_contains($trialBalanceView, 'statement-account-link'), 'La situazione contabile deve essere gerarchica e collegata ai mastrini.');
$assert(str_contains($trialBalanceView, 'PDF sintetico')
    && str_contains($trialBalanceView, 'PDF con clienti/fornitori')
    && str_contains($trialBalanceView, 'include_parties')
    && str_contains($trialBalanceService, 'partyBalances')
    && str_contains($trialBalanceService, 'Saldo non attribuito a un sottoconto')
    && str_contains($tabularExport, 'streamTrialBalancePdf')
    && str_contains($tabularExport, "setPaper('A4', 'portrait')")
    && str_contains($tabularExport, 'SITUAZIONE CONTABILE A SEZIONI PER COMPETENZA')
    && str_contains($tabularExport, 'STATO PATRIMONIALE')
    && str_contains($tabularExport, 'CONTO ECONOMICO'),
    'La situazione contabile deve offrire stampe a sezioni contrapposte con e senza saldi clienti/fornitori.');
$standardCausesMigration = (string) file_get_contents($base . '/database/migrations/031_restore_standard_accounting_causes.sql');
$assert((bool) preg_match('/WHERE 1 = 1\s+ON DUPLICATE KEY UPDATE/', $standardCausesMigration),
    'Il ripristino delle causali standard deve evitare l’ambiguità INSERT SELECT / ON DUPLICATE KEY di MariaDB.');
$causeActivationMigration = (string) file_get_contents($base . '/database/migrations/034_activate_imported_accounting_causes.sql');
$accountingSetupView = (string) file_get_contents($base . '/views/accounting/setup.php');
$journalView = (string) file_get_contents($base . '/views/accounting/journal.php');
$accountingFormView = (string) file_get_contents($base . '/views/accounting/form.php');
$partyLedgerService = (string) file_get_contents($base . '/app/Service/PartyLedgerService.php');
$assetRegisterView = (string) file_get_contents($base . '/views/accounting/asset-register-year.php');
$assert(str_contains($causeActivationMigration, 'UPDATE accounting_causes')
    && str_contains($causeActivationMigration, 'SET active = 1')
    && str_contains($accountingSetupView, 'Attiva e selezionabile in prima nota')
    && str_contains($accountingSetupView, 'cause_id='),
    'Le causali importate devono essere attive, selezionabili e modificabili dalla configurazione.');
$assert(str_contains($accountingController, "\$_GET['cause_id']")
    && str_contains($accountingController, 'c.code AS cause_code')
    && str_contains($journalView, 'Tutte le causali'),
    'La prima nota deve poter essere consultata e stampata per causale contabile.');
$assert(str_contains($partyLedgerService, 'has_period_opening')
    && str_contains($partyLedgerService, "e.entry_type = 'OPENING'")
    && str_contains($partyLedgerService, '!$hasPeriodOpening'),
    'Le schede clienti e fornitori non devono duplicare i progressivi quando esiste una apertura nel periodo.');
$assert(str_contains($tabularExport, 'ledgerPdfContent')
    && str_contains($accountingController, 'streamLedgerPdf')
    && str_contains($tabularExport, 'Causale e descrizione'),
    'Il PDF del mastrino generale deve usare il formato professionale delle schede clienti e fornitori.');
$assert(str_contains($accountingFormView, 'data-account-ledger-link')
    && str_contains($appJs, 'account.ledger_url')
    && str_contains($accountingController, "'ledger_url'"),
    'Durante la registrazione deve essere possibile aprire il mastrino senza abbandonare la prima nota.');
$assert(str_contains($officialPrintService, 'supplier_name')
    && str_contains($assetRegisterView, 'Fornitore / documento'),
    'Le schede e il registro cespiti devono riportare fornitore e documento di acquisto.');
$assert(str_contains($trialBalanceView, 'Apertura non contabilizzata') && str_contains($trialBalanceView, 'Differenza Dare / Avere') && str_contains($accountingController, 'TOTALI SALDI'), 'Controlli di apertura, totali e differenza della situazione contabile mancanti.');
$assert(str_contains($trialBalanceView, 'Includi scritture di chiusura')
    && str_contains($trialBalanceService, "e.entry_type <> 'CLOSING'")
    && str_contains($ledgerService, "e.entry_type <> 'CLOSING'"),
    'Situazione contabile e mastrini devono mostrare per default i saldi ante-chiusura.');
$assert(str_contains($importService, "'C80' => 'OPENING'")
    && str_contains($importService, "'C82', 'C84', 'C86' => 'CLOSING'"),
    'Le causali DATEV di apertura e chiusura devono essere classificate contabilmente.');
$assert(str_contains($importService, 'journalAccountId')
    && str_contains($importService, 'Protocollo già importato: nessuna duplicazione.'),
    'L’import dei movimenti DATEV deve recuperare i sottoconti mancanti e impedire la duplicazione dei protocolli.');
$assert(str_contains($accountingController, 'notes LIKE :search_notes')
    && is_file($base . '/database/migrations/024_datev_source_protocol_backfill.sql'),
    'I protocolli DATEV storici devono essere ricercabili e riversati nel campo dedicato.');
$assert(str_contains($trialBalanceView, 'anche senza saldo')
    && str_contains($trialBalanceService, 'hasBranchBalance')
    && str_contains($trialBalanceService, "\$search === '' && !\$hasBranchBalance(\$id)"),
    'La ricerca mastrini deve rendere consultabili anche i conti senza saldo nel periodo.');
$assert(str_contains($vatRegistersView, 'Totali per articolo e aliquota IVA') && str_contains($vatRegistersView, 'REVERSE_CHARGE') && str_contains($vatRegistersView, 'SELF_INVOICES'), 'Registri IVA professionali incompleti.');
$assert(str_contains($vatSettlementView, 'Dettaglio per registro, articolo e aliquota IVA'), 'Dettaglio aliquote della liquidazione IVA mancante.');
$assert(str_contains($vatSettlementView, 'IVA DA VERSARE') && str_contains($vatSettlementView, 'CREDITO IVA DA RIPORTARE'), 'Esito della liquidazione IVA non sufficientemente evidente.');
$assert(str_contains($vatSettlementView, 'Imposta a credito') && str_contains($vatSettlementView, 'Indetraibile') && str_contains($vatSettlementView, 'Sospesa'), 'Prospetto di liquidazione privo della quadratura fiscale completa.');
$assert(str_contains($vatService, "['TD04', 'TD08']") && str_contains($vatService, "document_fiscal_type IN ('TD04','TD08') THEN -1"), 'Le note di credito FatturaPA devono ridurre imponibile e IVA anche sul ciclo passivo.');
$assert(str_contains($importService, "'vat_summaries' => \$summaries")
    && str_contains($importService, 'Rettifica riepilogo FatturaPA')
    && str_contains($importService, 'ROLLBACK TO SAVEPOINT'),
    'L’import FatturaPA deve usare i riepiloghi fiscali e isolare gli errori della singola fattura.');
$assert(str_contains($importService, "'payment_schedules' => \$paymentSchedules")
    && str_contains($importService, 'replaceFatturaPaSchedules')
    && str_contains($importService, 'abs($scheduled - $netPayable) > .02'),
    'L’import FatturaPA deve conservare le rate coerenti e ricalcolare quelle non quadrate.');
$assert(str_contains($importPreviewView, 'Scadenze da riallineare')
    && str_contains($importPreviewView, 'Netto da pagare/incassare'),
    'L’anteprima FatturaPA deve spiegare il riallineamento delle scadenze prima della conferma.');
$assert(str_contains($importService, 'Documento esistente completato con prima nota, IVA e scadenza.')
    && str_contains($importService, 'replaceFatturaPaLines')
    && str_contains($importService, "source_type = 'DOCUMENT' AND source_id = ?")
    && str_contains($importService, '$reverseAmounts')
    && str_contains($importService, '$total = abs('),
    'L’import FatturaPA deve recuperare i documenti storici o incompleti senza duplicarli.');
$assert(is_file($base . '/database/migrations/026_document_registration_date.sql')
    && str_contains($importService, 'registration_date')
    && str_contains($importPreviewView, 'name="registration_date"')
    && str_contains($importService, 'non può precedere la data documento'),
    'L’import FatturaPA deve richiedere e conservare una data di registrazione distinta dalla data documento.');
$assert(str_contains($importService, 'rollbackFatturaPa')
    && str_contains($importService, 'DELETE FROM accounting_open_items')
    && str_contains($importService, 'DELETE FROM vat_movements')
    && str_contains($importService, 'DELETE FROM journal_entries')
    && str_contains($importService, 'DELETE FROM documents')
    && str_contains($importService, 'is_finalized = 1')
    && str_contains($importService, 'pagamenti o incassi collegati')
    && str_contains($importPreviewView, 'incluse prima nota, IVA, scadenze e partite'),
    'Il rollback FatturaPA deve eliminare atomicamente tutti gli effetti generati e bloccare dipendenze successive.');
$assert(str_contains($officialPrintService, 'VAT_REVERSE_CHARGE') && str_contains($officialPrintService, 'VAT_SELF_INVOICES') && str_contains($officialPrintService, 'VAT_LIQUIDATION'), 'Tipi di stampa IVA ufficiale incompleti.');
$assert(str_contains($vatService, 'vat_description, vat_legal_reference') && str_contains($vatService, 'GROUP BY register_type, vat_code, vat_rate'), 'Liquidazioni IVA prive del raggruppamento storico per articolo e aliquota.');
$accountingService = (string) file_get_contents($base . '/app/Service/AccountingService.php');
$journalView = (string) file_get_contents($base . '/views/accounting/journal.php');
$entryView = (string) file_get_contents($base . '/views/accounting/entry.php');
$assert(str_contains($accountingService, 'journal_entry_revisions') && str_contains($accountingService, 'is_finalized = 0'), 'Revisioni delle scritture provvisorie mancanti.');
$assert(str_contains($accountingService, "\$document['registration_date'] ?: \$document['document_date']")
    && str_contains($vatService, "\$registrationDate = (string) (\$document['registration_date'] ?: \$document['document_date'])")
    && str_contains($vatService, "\$document['document_date'] : null"),
    'Prima nota e periodo IVA devono usare la data registrazione conservando la data documento come data fiscale.');
$assert(str_contains($application, "'/documents/{type}/{id}/registration-date'")
    && str_contains($application, "'/imports/{id}/registration-date'")
    && str_contains($application, "'/accounting/journal/{id}/registration-date'")
    && str_contains($accountingService, 'changeDocumentRegistrationDate')
    && str_contains($importService, 'changeFatturaPaRegistrationDate')
    && str_contains($accountingService, 'Correzione data di registrazione del documento')
    && str_contains($entryView, 'Documento collegato')
    && str_contains((string) file_get_contents($base . '/views/documents/view.php'), 'Correggi data di registrazione'),
    'La data di registrazione dei documenti già importati deve poter essere corretta riallineando prima nota e IVA.');
$assert(str_contains($accountingService, 'changeLineAccount') && str_contains($entryView, 'Cambia conto') && str_contains($entryView, 'data-account-search') && str_contains($appJs, 'data-account-change-dialog'), 'Cambio rapido ricercabile del conto sulle righe contabili mancante.');
$journalLinesView = (string) file_get_contents($base . '/views/accounting/lines-form.php');
$assert(str_contains($accountingController, "\$_GET['entry_date']")
    && str_contains($accountingController, "'/accounting/journal/create?entry_date='")
    && str_contains($appJs, "document.body.appendChild(results)")
    && str_contains($appJs, 'account-lookup-results-floating'),
    'La nuova prima nota deve conservare la data dopo la contabilizzazione e la ricerca conti non deve essere tagliata dalla tabella.');
$assert(str_contains($accountingService, 'replaceProvisionalLines')
    && str_contains($application, "'/accounting/journal/{id}/lines/edit'")
    && str_contains($application, "'/accounting/journal/{id}/lines'")
    && str_contains($entryView, 'Modifica righe')
    && str_contains($journalLinesView, 'data-require-balanced="1"')
    && str_contains($journalLinesView, 'data-add-accounting-line')
    && str_contains($journalLinesView, 'data-remove-line'),
    'Le righe di una scrittura provvisoria devono poter essere aggiunte, modificate e rimosse con controllo di quadratura.');
$assert(str_contains($accountingService, 'deleteProvisional')
    && str_contains($accountingService, 'rollbackPaymentsForJournal')
    && str_contains($accountingService, "status IN ('DRAFT','POSTED')")
    && str_contains($journalView, 'Elimina')
    && str_contains($entryView, 'Elimina scrittura')
    && !str_contains($accountingController, "in_array(\$entry['source_type'], ['MANUAL', 'DOCUMENT'], true)"),
    'Testata ed eliminazione devono essere disponibili su tutte le scritture non definitive, con rollback dei pagamenti collegati.');
$assert(is_file($base . '/database/migrations/032_document_vat_summaries.sql')
    && str_contains($accountingService, 'replaceDocumentVatSummary')
    && str_contains($accountingService, 'splitLine')
    && str_contains($entryView, 'Salva e successiva')
    && str_contains($entryView, 'data-open-line-split')
    && str_contains($entryView, 'data-vat-summary-form')
    && str_contains($entryView, 'data-split-vat-summary-row')
    && !str_contains($entryView, 'vat-article-inline'),
    'La classificazione analitica deve lasciare le righe XML in sola lettura e gestire articoli, split e detraibilità nel riepilogo IVA.');
$assert(str_contains($documentController, "'document_kind'")
    && str_contains($documentController, "'Articolo / descrizione'")
    && str_contains($documentIndex, 'Nota di credito')
    && str_contains((string) file_get_contents($base . '/views/documents/pdf.php'), 'Tipo:'),
    'Elenchi ed esportazioni delle fatture devono distinguere fatture e note di credito e riportare le righe analitiche.');
$accountingFormView = (string) file_get_contents($base . '/views/accounting/form.php');
$documentPdfView = (string) file_get_contents($base . '/views/documents/pdf.php');
$assert(str_contains($documentPdfView, 'Articolo IVA') && str_contains($documentPdfView, 'Non imponibile / esente / escluso'),
    'Il PDF fattura deve esporre il riepilogo fiscale per articolo e distinguere le operazioni escluse.');
$renderPaymentPdf = static function (string $type, string $method = 'MP05', string $iban = 'IBAN_AZIENDA', string $status = 'DRAFT') use ($base): string {
    $document = [
        'document_type' => $type, 'status' => $status, 'number' => 'TEST-1', 'document_date' => '2026-12-03',
        'counterparty_type' => $type === 'PURCHASE_INVOICE' ? 'SUPPLIER' : 'CUSTOMER',
        'counterparty_name' => 'Controparte test', 'currency' => 'EUR', 'payment_method_code' => $method,
        'bank_name' => 'BANCA_CONTROPARTE', 'bank_iban' => 'IBAN_CONTROPARTE',
        'due_date' => '2026-12-30', 'taxable_total' => 100, 'vat_total' => 22, 'total' => 122,
        'balance_due' => 122, 'stamp_duty_total' => 0, 'withholding_total' => 0,
    ];
    $organization = ['iban' => $iban];
    $counterparty = $lines = [];
    $definition = ['singular' => 'Fattura'];
    ob_start();
    require $base . '/views/documents/pdf.php';
    return (string) ob_get_clean();
};
$salesPaymentPdf = $renderPaymentPdf('SALES_INVOICE');
$assert(str_contains($salesPaymentPdf, 'IBAN_AZIENDA')
    && !str_contains($salesPaymentPdf, 'IBAN_CONTROPARTE') && !str_contains($salesPaymentPdf, 'BANCA_CONTROPARTE')
    && !str_contains($renderPaymentPdf('SALES_INVOICE', 'MP05', ''), 'IBAN_CONTROPARTE')
    && !str_contains($renderPaymentPdf('SALES_INVOICE', 'MP01'), 'IBAN_AZIENDA')
    && !str_contains($renderPaymentPdf('SALES_INVOICE', 'MP05', 'IBAN_AZIENDA', 'HISTORICAL'), 'IBAN_AZIENDA'),
    'Il PDF delle fatture attive deve mostrare l’IBAN aziendale per il bonifico, mai la banca del cliente o il conto corrente attuale sullo storico.');
$purchasePaymentPdf = $renderPaymentPdf('PURCHASE_INVOICE');
$assert(str_contains($purchasePaymentPdf, 'IBAN_CONTROPARTE') && !str_contains($purchasePaymentPdf, 'IBAN_AZIENDA'),
    'Nel PDF delle fatture passive l’IBAN deve restare quello riportato sul documento.');
$assert(str_contains($entryView, 'source-document-preview') && str_contains($entryView, 'data-current-description'),
    'La prima nota deve mostrare la fattura e consentire di correggere la descrizione delle righe.');
$assert(str_contains($accountingFormView, 'data-manual-account-catalog')
    && str_contains($accountingFormView, 'data-guided-payment-search')
    && str_contains($accountingFormView, 'data-guided-payment-catalog'),
    'La nuova prima nota deve offrire ricerca dinamica dei conti e delle fatture nello scadenzario.');
$appJavascript = (string) file_get_contents($base . '/public/assets/app.js');
$assert(str_contains($appJavascript, "const lookup = row.querySelector('[data-line-account-lookup]')")
    && str_contains($appJavascript, 'lookup.resolveTypedAccount = resolveTypedAccount')
    && str_contains($appJavascript, "search.setCustomValidity(valid ? '' : 'Cerca e aggiungi almeno una fattura dai risultati.')")
    && is_file($base . '/database/migrations/031_restore_standard_accounting_causes.sql'),
    'La prima nota manuale deve aggiungere righe senza errori e disporre delle causali contabili standard.');
$assert(str_contains($accountingFormView, 'data-guided-payment-items')
    && str_contains($appJavascript, "hidden.name = 'open_item_ids[]'")
    && str_contains((string) file_get_contents($base . '/app/Service/ReceivablesService.php'), 'recordPayments')
    && str_contains((string) file_get_contents($base . '/app/Controller/TreasuryController.php'), 'Pagamento multiplo contabilizzato'),
    'La prima nota deve poter chiudere più fatture dello scadenzario con una sola scrittura e restare nel flusso contabile.');
$assert(str_contains($accountingFormView, 'data-account-field="customer_id"')
    && str_contains($accountingFormView, 'data-account-field="supplier_id"')
    && str_contains($accountingController, 'private function accountCatalog')
    && str_contains($appJavascript, 'sottoconto fornitore'),
    'Le righe Dare/Avere devono ricercare anche i sottoconti cliente e fornitore.');
$assert(str_contains($accountingService, "'WITHHOLDING_PAYABLE'")
    && str_contains($accountingService, 'Ritenuta da versare all’erario')
    && str_contains($accountingService, 'causeForWithholdingDocument'),
    'Le fatture dei percipienti devono separare netto fornitore e ritenuta verso Erario.');
$assert(str_contains($accountingFormView, 'settlement_source')
    && str_contains((string) file_get_contents($base . '/app/Service/ReceivablesService.php'), 'settlement_account_id')
    && is_file($base . '/database/migrations/030_payment_settlement_account.sql'),
    'Incassi e pagamenti devono conservare la banca o cassa effettivamente selezionata.');
$assert(str_contains($accountingService, 'document_vat_summaries')
    && str_contains($vatService, 'document_vat_summaries')
    && str_contains($appJavascript, 'data-add-vat-summary-row')
    && str_contains($application, "'/accounting/journal/{id}/vat-summary'")
    && !str_contains($application, "'/accounting/journal/{id}/vat-deductibility'")
    && !str_contains($application, "'/accounting/journal/{id}/document-lines/{lineId}/vat-article'"),
    'Il riepilogo IVA modificabile deve alimentare insieme prima nota, registri e liquidazioni.');
$assert(str_contains($vatService, 'nextVatProtocol')
    && str_contains($vatService, "document_reference, document_reference_date")
    && str_contains((string) file_get_contents($base . '/views/accounting/vat-registers.php'), 'Protocollo IVA'),
    'Il protocollo IVA deve essere distinto dal numero del documento originale.');
$partyLedgerService = (string) file_get_contents($base . '/app/Service/PartyLedgerService.php');
$receivablesService = (string) file_get_contents($base . '/app/Service/ReceivablesService.php');
$assert(str_contains($receivablesService, '$partySummary')
    && str_contains($receivablesService, "'counterparty' => \$partySummary"),
    'I pagamenti multipli mantengono i nominativi delle controparti nella scrittura.');
$resourceController = (string) file_get_contents($base . '/app/Controller/ResourceController.php');
$assert(str_contains($partyLedgerService, 'journal_entry_lines') && str_contains($partyLedgerService, 'accounting_open_items') && str_contains($partyLedgerService, 'signed_outstanding'), 'Il partitario deve integrare movimenti, partite e note di credito.');
$assert(str_contains($partyLedgerService, 'document_date')
    && str_contains($partyLedgerService, 'accounting_running_balance')
    && str_contains($partyLedgerService, 'progressive_debit')
    && str_contains($partyLedgerService, 'collective_account'),
    'La scheda contabile cliente/fornitore deve includere progressivi, documento, conto collettivo e saldo contabile.');
$assert(str_contains($partyLedgerService, 'matchHistoricalLines') && str_contains($partyLedgerService, 'documentPartyMap') && str_contains($partyLedgerService, 'assignLine'), 'La riconciliazione automatica e manuale dei sottoconti storici è incompleta.');
$assert(str_contains($application, "'/accounting/subledgers/reconcile'") && str_contains((string) file_get_contents($base . '/views/accounting/subledgers.php'), 'Riconciliazione storico DATEV'), 'Interfaccia di riconciliazione dei sottoconti mancante.');
$assert(str_contains($accountingService, "['supplier_id' => \$partyId]") && str_contains($accountingService, "['customer_id' => \$partyId]"), 'Le fatture devono alimentare automaticamente il sottoconto cliente/fornitore.');
$assert(str_contains($receivablesService, "['supplier_id' => (int) \$item['party_id']]") && str_contains($receivablesService, "['customer_id' => (int) \$item['party_id']]"), 'Incassi e pagamenti devono alimentare automaticamente il sottoconto cliente/fornitore.');
$assert(str_contains($receivablesService, "array_key_exists('balance_due', \$document)"), 'Le scadenze devono usare il netto dovuto e non il totale lordo in presenza di ritenute.');
$assert(str_contains($receivablesService, 'alignWithholdingSchedules')
    && str_contains($receivablesService, "abs((float) (\$document['total'] ?? 0)) - \$withholding")
    && is_file($base . '/database/migrations/033_realign_withholding_schedules.sql'),
    'Le scadenze esistenti dei percipienti devono essere riallineate automaticamente al netto da pagare.');
$assert(str_contains($resourceController, "'CLI-'") && str_contains($resourceController, "'FOR-'") && substr_count($importService, "LPAD(id, 8, '0')") >= 2, 'I codici sottoconto devono essere generati automaticamente per anagrafiche e importazioni.');
$assert(str_contains($accountingService, 'accounting_account_mappings m')
    && str_contains($accountingService, 'Automatismi contabili incompleti'),
    'Le scritture automatiche devono rispettare i collegamenti del piano dei conti importato.');
$assert(str_contains($journalView, 'Provvisoria') && str_contains($officialPrintService, "is_finalized = 1"), 'Stato provvisorio o finalizzazione del libro giornale mancanti.');
$assert(str_contains($entryView, '/accounting/ledger/')
    && is_file($base . '/database/migrations/025_reactivate_used_leaf_accounts.sql'),
    'Ogni conto movimentato deve restare consultabile direttamente dalla scrittura e nei mastrini.');
$assert(!str_contains($workspaceService, "status = 'COMMITTED'") && !str_contains($workspaceService, "'INVALID','FAILED','PARTIAL'"), 'Stati import non compatibili con lo schema.');
$assert(str_contains($workspaceService, 'Fatture senza prima nota')
    && str_contains($workspaceService, 'Fatture senza movimento IVA')
    && str_contains($workspaceService, 'Scadenze non coerenti col netto'),
    'Il Centro professionale deve intercettare le principali incoerenze documentali.');
$assert(!str_contains($complianceWorkspaceService, 'api_endpoint_configs WHERE id = ? AND organization_id = ? AND active = 1'), 'Gli endpoint professionali devono usare il campo enabled.');
$assert(str_contains($complianceWorkspaceService, 'e.display_name AS endpoint_name'), 'Il Centro professionale deve usare la colonna display_name degli endpoint.');
$assert(!str_contains($complianceWorkspaceService, 'lipe_communications WHERE organization_id = ? AND period_year'), 'Il fascicolo LIPE usa colonne non presenti.');
$assert(!str_contains($complianceWorkspaceService, 'reverse_charge = 1') && !str_contains($officialPrintService, 'civil_accumulated_depreciation'), 'Query professionali non allineate allo schema contabile.');
$professionalServices = ['WorkspaceService', 'BankStatementService', 'OfficialPrintService', 'ComplianceWorkspaceService'];
foreach ($professionalServices as $service) {
    $assert(is_file($base . '/app/Service/' . $service . '.php'), "Servizio workspace professionale mancante: {$service}");
}
$css = (string) file_get_contents($base . '/public/assets/app.css');
$assert(substr_count($css, '{') === substr_count($css, '}'), 'Parentesi CSS non bilanciate.');
$assert(str_contains($css, '.topbar-search') && str_contains($css, '.professional-section') && str_contains($css, '@media(prefers-reduced-motion:reduce)'), 'Design system professionale o accessibilitÃ  CSS incompleti.');

$assert(
    str_contains($css, '.page :where(input:not([type="hidden"]):not([type="checkbox"]):not([type="radio"]),select,textarea)')
    && str_contains($css, 'input[type="file"]::file-selector-button')
    && str_contains($css, '.inline-form>input:not([type="hidden"])'),
    'Il design system deve coprire tutti i controlli visibili, i file e i form compatti.'
);
$documentFormView = (string) file_get_contents($base . '/views/documents/form.php');
$assert(str_contains($documentFormView, 'data-customer-lookup')
    && str_contains($documentFormView, 'name="counterparty_id" required data-counterparty')
    && str_contains($documentFormView, 'data-vat-number')
    && str_contains($appJs, "search.setAttribute('role', 'combobox')")
    && str_contains($appJs, "select.dispatchEvent(new Event('change', { bubbles: true }))")
    && str_contains($appJs, 'Seleziona un cliente dalla tendina.'),
    'La ricerca cliente deve mantenere il selettore originale e gli automatismi del documento.');
$assert(
    substr_count($documentFormView, 'class="field') >= 8
    && !preg_match('/<label(?:\s+class="full-width")?>\s*<span>/', $documentFormView),
    'Tutti i campi della testata documenti devono usare lo stile field.'
);
$importIndexView = (string) file_get_contents($base . '/views/imports/index.php');
$assert(
    str_contains($importIndexView, '<label class="field"><span>Tipo dati *')
    && str_contains($importIndexView, '<label class="field"><span>File *'),
    'Il form import deve applicare lo stile field anche a select e file.'
);

$endpointService = (string) file_get_contents($base . '/app/Service/EndpointConfigService.php');
$assert(!preg_match('/\bcurl_|file_get_contents\s*\(\s*\$baseUrl|new\s+(?:Client|HttpClient)\b/', $endpointService), 'La configurazione endpoint non deve effettuare chiamate di rete.');
$endpointView = (string) file_get_contents($base . '/views/settings/endpoints.php');
$assert(str_contains($endpointView, 'endpoint_id=') && str_contains($endpointView, 'name="id"'), 'Le configurazioni endpoint devono poter essere modificate e disattivate.');
$einvoiceService = (string) file_get_contents($base . '/app/Service/EinvoiceService.php');
$fatturaPaClass = new ReflectionClass(\Luna\Service\FatturaPaService::class);
$xmlGenerator = $fatturaPaClass->newInstanceWithoutConstructor();
$sdiProgressive = $fatturaPaClass->getMethod('progressive');
$firstAttempt = $sdiProgressive->invoke($xmlGenerator, 174, 1);
$secondAttempt = $sdiProgressive->invoke($xmlGenerator, 174, 2);
$assert($firstAttempt === '004U1' && $secondAttempt === '004U2'
    && $sdiProgressive->invoke($xmlGenerator, 175, 1) !== $firstAttempt
    && $sdiProgressive->invoke($xmlGenerator, 36 ** 4 - 1, 35) === 'ZZZZZ',
    'Il nome file SdI deve avere un progressivo alfanumerico di cinque caratteri, distinto per documento e per tentativo.');
foreach ([[0, 1], [36 ** 4, 1], [174, 0], [174, 36]] as [$fileDocumentId, $fileAttempt]) {
    try {
        $sdiProgressive->invoke($xmlGenerator, $fileDocumentId, $fileAttempt);
        $assert(false, 'Un progressivo fuori intervallo non va troncato o riutilizzato.');
    } catch (InvalidArgumentException) {
        $assert(true, '');
    }
}
$inboundInvoiceService = (string) file_get_contents($base . '/app/Service/InboundInvoiceService.php');
$documentView = (string) file_get_contents($base . '/views/documents/view.php');
$assert(str_contains($einvoiceService, "strlen(\$recipientCode) === 6") && str_contains($einvoiceService, 'Invio verso PA non ancora attivo'), 'L’invio PA deve essere bloccato tecnicamente nel gestionale.');
$assert(str_contains($einvoiceService, 'checksum_sha256') && str_contains($einvoiceService, "['SEND_FAILED', 'SDI_ERROR', 'ERROR']"), 'L’invio SdI deve essere idempotente e ritentabile soltanto dopo errore.');
$assert(str_contains($inboundInvoiceService, 'pending_only') && str_contains($inboundInvoiceService, 'function acknowledge'), 'Le fatture passive devono essere acquisite con presa in carico esplicita.');
$assert(str_contains($inboundInvoiceService, "'sdi_id'") && str_contains($inboundInvoiceService, "'sdi_received_at'"), 'La ricezione API deve conservare identificativo e data SdI.');
$assert(str_contains($documentView, '/sdi-send') && str_contains($documentView, '/sdi-sync'), 'La fattura attiva deve esporre invio e sincronizzazione SdI.');
$numberService = (string) file_get_contents($base . '/app/Service/DocumentNumberService.php');
$assert(str_contains($application, "'/documents/{type}/{id}/number'")
    && str_contains($documentView, 'Continua la serie FPR')
    && str_contains($numberService, 'renameSalesDraft')
    && str_contains($numberService, "d.status = 'DRAFT'")
    && str_contains($numberService, 'invoiceNumberInUse')
    && str_contains($numberService, 'lastFprProgressive'),
    'La serie fatture per anno deve considerare lo storico e proteggere le fatture già registrate.');
$renderSdiCell = static function (string $status, ?array $transmission, bool $canManageSdi = true) use ($base): string {
    $document = ['id' => 42, 'status' => $status, 'number' => 'FPR 42'];
    $type = 'invoices';
    ob_start();
    require $base . '/views/documents/sdi-list-action.php';
    return (string) ob_get_clean();
};
$assert(str_contains($documentIndex, 'Trasmissione SdI') && str_contains($documentIndex, '/sdi-list-action.php'),
    'L’elenco delle fatture deve mostrare la trasmissione SdI.');
$assert(str_contains($renderSdiCell('DRAFT', null), 'Emetti e invia allo SdI')
    && str_contains($renderSdiCell('ISSUED', null), '/sdi-send')
    && !str_contains($renderSdiCell('HISTORICAL', null), '/sdi-send')
    && !str_contains($renderSdiCell('ISSUED', null, false), '/sdi-send'), 'Azioni SdI incoerenti con stato o permessi.');
$assert(str_contains($renderSdiCell('REJECTED', ['status' => 'REJECTED_BY_SDI']), 'Reinvia correzione')
    && str_contains($renderSdiCell('SENT', ['status' => 'ACCEPTED_BY_SDI', 'external_id' => 'remote']), 'in attesa di esito')
    && str_contains($renderSdiCell('ACCEPTED', ['status' => 'DELIVERED', 'sdi_id' => '123']), 'ID SdI: 123')
    && !str_contains($renderSdiCell('ACCEPTED', ['status' => 'DELIVERED']), '/sdi-send'), 'Esiti e reinvii SdI non corretti.');
$sdiCli = (string) file_get_contents($base . '/bin/luna');
$assert(str_contains($sdiCli, "case 'einvoice:sync':"), 'Comando schedulabile di sincronizzazione SdI mancante.');
$assert(str_contains($sdiCli, "Env::bool('LUNA_EINVOICE_AUTO_IMPORT')")
    && str_contains($sdiCli, "case 'einvoice:import-pending':")
    && str_contains($sdiCli, '->receive(productionOnly: $autoImport)')
    && str_contains($inboundInvoiceService, "(\$payload['environment'] ?? null) !== 'production'")
    && preg_match('/->commit\(\$batchId, automaticSdi: true\);.*?->acknowledge\(\[\$file\]\);/s', $sdiCli)
    && str_contains($importService, 'Documento già contabilizzato: nessuna modifica automatica.'),
    'Il cron deve registrare le passive solo in produzione, confermarle dopo il salvataggio e non modificare i duplicati.');
$importService = (string) file_get_contents($base . '/app/Service/ImportService.php');
$assert(is_file($base . '/database/migrations/038_inbound_sdi_metadata.sql')
    && str_contains($importService, 'loadFatturaPaMetadata')
    && str_contains($importService, 'backfillFatturaPaSdiMetadata')
    && str_contains($importService, "['nome_file'], \$headers['id_sdi'], \$headers['data_ricezione']")
    && str_contains($documentView, 'Data e ora di ricezione'),
    'ID e data di ricezione SdI devono essere importati dal report Aruba e mostrati sulla fattura passiva.');
$assert(str_contains($application, "'/imports/{id}/sdi-metadata'")
    && str_contains((string) file_get_contents($base . '/views/imports/preview.php'), 'Recupera dati SdI'),
    'I lotti già importati devono poter recuperare i metadati SdI senza reimportare la contabilità.');
foreach (['open_items', 'vat_movements', 'fixed_assets', 'bank_transactions'] as $target) {
    $assert(str_contains($importService, "'{$target}'"), "Target import DATEV mancante: {$target}");
}
$assert(str_contains($importService, 'fondo_ammortamento') && str_contains($importService, 'tax_net_value'), 'L\'import cespiti deve preservare fondi e valori netti storici.');
$assert(str_contains($importService, 'SAVEPOINT import_fixed_asset_row'), 'L\'import cespiti deve isolare gli errori per riga.');
$assert(!str_contains($importService, 'Numero documento, data o importo non validi.'), 'I pagamenti storici senza documento devono poter essere importati.');
$assert(str_contains($schema, 'code_conflict') && str_contains($schema, 'L2S.'), 'Il seed contabile non deve sovrascrivere codici del piano dei conti esistente.');
$allViews = '';
foreach (glob($base . '/views/*.php') ?: [] as $viewFile) {
    $allViews .= file_get_contents($viewFile);
}
$assert(!str_contains($allViews, 'javascript:'), 'URL javascript non consentiti nelle viste.');

$cli = (string) file_get_contents($base . '/bin/luna');
$migrateStart = strpos($cli, "case 'migrate':");
$bootstrapStart = strpos($cli, 'bootstrapSuperuser($db)', $migrateStart ?: 0);
$migrateBlock = $migrateStart !== false && $bootstrapStart !== false
    ? substr($cli, $migrateStart, $bootstrapStart - $migrateStart)
    : '';
$assert($migrateBlock !== '', 'Comando migrate non trovato.');
$assert(!str_contains($migrateBlock, 'beginTransaction('), 'Le migrazioni DDL MySQL non devono usare una transazione PDO.');
$assert(!str_contains($migrateBlock, 'commit('), 'Le migrazioni DDL MySQL non devono invocare commit().');
$assert(str_contains($cli, 'migration_steps') && str_contains($cli, 'columnExists'), 'Le migrazioni devono poter riprendere dopo un DDL parzialmente applicato.');
$assert(!str_contains($schema, 'chk_cause_line_account'), 'Il CHECK su account_id non Ã¨ compatibile con le versioni MariaDB usate da Plesk.');
$assert(str_contains($schema, 'professional_validation_reference') && str_contains($schema, 'IMPORTED_PAYSLIPS'), 'Il payroll deve richiedere validazione professionale e supportare cedolini importati.');
$payrollService=(string)file_get_contents($base.'/app/Service/PayrollService.php');
$ecommerceService=(string)file_get_contents($base.'/app/Service/EcommerceService.php');
$leaveService=(string)file_get_contents($base.'/app/Service/LeaveService.php');
$inventoryService=(string)file_get_contents($base.'/app/Service/InventoryService.php');
$assert(str_contains($payrollService,"calculation_mode']!=='IMPORTED_PAYSLIPS'")&&str_contains($payrollService,'Quadratura netto non valida'),'Il payroll di produzione deve accettare solo cedolini importati e quadrati.');
$assert(str_contains($ecommerceService,'/orders/2026-01-01/orders')&&!str_contains($ecommerceService,'AWS4-HMAC-SHA256'),'Adapter Amazon non aggiornato a Orders 2026 e autenticazione LWA.');
$assert(str_contains($ecommerceService,"'PULL_PRODUCTS' =>")&&str_contains($ecommerceService,"'PUSH_PRICES' =>")&&str_contains($ecommerceService,"'ACK_ORDER' =>"),'Operazioni adapter e-commerce incomplete.');
$assert(str_contains($leaveService,'function cancel(')&&str_contains($inventoryService,'function cancelPick(')&&str_contains($inventoryService,'function cancelTransfer('),'Workflow di annullamento operativo incompleto.');
$assert(str_contains((string) file_get_contents($base . '/app/Service/SecretResolver.php'), 'ENV:'), 'I segreti delle integrazioni devono essere risolti da ambiente.');
$assert(str_contains($cli, 'random_bytes(18)') && str_contains($cli, 'CREDENZIALI SUPERUSER'), 'Bootstrap sicuro del superuser mancante.');
$assert(!str_contains($cli, "case 'setup:admin':"), 'Il setup azienda da CLI deve essere sostituito dal setup web riservato.');
$assert(str_contains($cli, "case 'license:status':") && str_contains($cli, 'bootstrapInstanceIdentity'), 'Diagnostica o identità installazione licenza mancanti.');
$assert(str_contains($cli, "case 'license:sync':") && str_contains($cli, "case 'cron:license':"), 'Comandi sincronizzazione licenza mancanti.');
$assert(str_contains($cli, "operationAllowed('WRITE')") && str_contains($cli, "operationallyEnabled('ecommerce')"), 'I cron devono rispettare stato licenza e moduli correnti.');

$secretPatterns = [
    '/GOCSPX-[A-Za-z0-9_-]+/',
    '/DefaultCalendarSecretKey/i',
    '/calendar\.google\.clientSecret\s*=\s*[^\s]/i',
    '/DB_PASSWORD\s*=\s*(?!change-me\b)[^\s]+/i',
];
foreach ($iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)) as $file) {
    if (!$file->isFile()
        || realpath($file->getPathname()) === realpath(__FILE__)
        || str_contains($file->getPathname(), DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR)) {
        continue;
    }
    $content = file_get_contents($file->getPathname());
    if ($content === false) {
        continue;
    }
    foreach ($secretPatterns as $pattern) {
        $assert(!preg_match($pattern, $content), 'Possibile segreto in ' . $file->getPathname());
    }
}

$journalAdjustmentMigration = (string) file_get_contents($base . '/database/migrations/037_journal_line_adjustments.sql');
$accountingForm = (string) file_get_contents($base . '/views/accounting/form.php');
$accountingService = (string) file_get_contents($base . '/app/Service/AccountingService.php');
$assert(str_contains($journalAdjustmentMigration, 'source_journal_entry_id')
    && str_contains($journalAdjustmentMigration, 'INVOICE_TO_RECEIVE'), 'Migrazione dati competenza da prima nota incompleta.');
$assert(str_contains($accountingForm, 'data-adjustment-panel')
    && str_contains($accountingForm, 'Risconto attivo'), 'Interfaccia dati competenza in prima nota assente.');
$assert(str_contains($accountingService, 'syncLineAdjustments')
    && str_contains($accountingService, 'calculatedAdjustmentAmount'), 'Sincronizzazione assestamenti da prima nota assente.');

echo sprintf("Controlli superati: %d\n", $passes);
if ($failures !== []) {
    fwrite(STDERR, "Controlli falliti:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "Tutti i controlli sono passati.\n";
