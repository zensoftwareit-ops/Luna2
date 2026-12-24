<?php

declare(strict_types=1);

// Included by the existing isolated authenticated HTTP lab. No network except loopback.
$root = '/operations/vehicles';
$nonceToken = $csrf[1];
$modules = static function (bool $vehicles, bool $rental) use ($db, $orgA): void {
    $write = $db->prepare('INSERT INTO module_settings (organization_id,module_key,enabled) VALUES (?,?,?)
        ON DUPLICATE KEY UPDATE enabled=VALUES(enabled)');
    $write->execute([$orgA,'vehicles',(int) $vehicles]);
    $write->execute([$orgA,'rental',(int) $rental]);
};
$db->exec("INSERT INTO rental_contracts(organization_id,contract_number,customer_name,vehicle_plate,start_date,end_date)
    VALUES ($orgA,'B62-OLD-A','Synthetic rental A','OLD 20','2031-02-01','2032-01-31'),
           ($orgB,'B62-OLD-B','Synthetic rental B','OLD 20','2031-02-01','2032-01-31')");
$legacyId = (int) $db->query("SELECT id FROM rental_contracts WHERE organization_id=$orgA AND contract_number='B62-OLD-A'")->fetchColumn();
$foreignContract = (int) $db->query("SELECT id FROM rental_contracts WHERE organization_id=$orgB AND contract_number='B62-OLD-B'")->fetchColumn();
$readRental = static fn (): array => $db->query("SELECT * FROM rental_contracts WHERE id=$legacyId")->fetch();
$legacy = $readRental();
$modules(false, true);
[$code, $page] = $request('/operations/rental', $ownerCookie);
[$vehiclesCode] = $request($root, $ownerCookie);
$assert($code === 200 && str_contains($page, 'B62-OLD-A') && $vehiclesCode === 403, 'B6.2 legacy rental remains accessible on its old URL with Vehicles off');
$db->exec("INSERT INTO rental_tickets (organization_id,rental_contract_id,ticket_number,customer_name,opened_at,subject,sla_due_at,assigned_to)
    VALUES ($orgA,$legacyId,'B63-ACL-TICKET','Synthetic rental A','2031-02-02','Synthetic ACL ticket','2031-02-03',$owner)");
[$code,$page] = $request('/operations/rental', $viewerCookie);
$assert($code === 200 && str_contains($page, 'B62-OLD-A') && str_contains($page, 'B63-ACL-TICKET') && str_contains($page, 'ACL Owner')
    && !preg_match('~(?:href|action)="/(?:operations/rental/(?:automate|contracts/\d+/meter|tickets/\d+/status)|r/rental-(?:contracts|tickets)/create)"~', $page),
    'B6.3 viewer can read legacy contracts, tickets and assignees without denied actions');
preg_match('/name="_token" value="([^"]+)"/', $page, $observerCsrf);
[$meterCode] = $request("/operations/rental/contracts/$legacyId/meter", $viewerCookie, ['_token'=>$observerCsrf[1] ?? '']);
$assert($meterCode === 403 && $readRental() === $legacy, 'B6.3 direct viewer meter write remains denied with no legacy data change');
[$code,$page] = $request('/operations/rental', $ownerCookie);
$assert($code === 200 && str_contains($page, '/operations/rental/automate') && str_contains($page, "/operations/rental/contracts/$legacyId/meter")
    && preg_match('~action="/operations/rental/tickets/\d+/status"~', $page) === 1,
    'B6.3 owner retains authorized legacy rental actions');
$modules(true, false);
[$code,$vehiclePage] = $request($root, $ownerCookie);
[$rentalCode] = $request('/operations/rental', $ownerCookie);
$assert($code === 200 && str_contains($vehiclePage, 'Anagrafica veicoli') && $rentalCode === 403, 'B6.2 Vehicles works independently of rental');
preg_match('/name="_token" value="([^"]+)"/', $vehiclePage, $tokenMatch);
$nonceToken = $tokenMatch[1] ?? $nonceToken;
$data = ['plate'=>'old-20','vin'=>'TESTB62VIN','make'=>'Casa sintetica','model'=>'Originale','registration_date'=>'2029-01-09','odometer_km'=>'49800'];
[$code] = $request($root, $ownerCookie, $data);
$assert($code === 419, 'B6.2 create requires CSRF');
[$code,, $path] = $request($root, $ownerCookie, $data + ['_token'=>$nonceToken, 'organization_id'=>$orgB]);
$id = (int) basename($path);
$plate = static fn (): string => (string) $db->query("SELECT plate FROM vehicles WHERE organization_id=$orgA AND id=$id")->fetchColumn();
$assert($code === 302 && $id > 0 && $plate() === 'OLD20', 'B6.2 plate normalized, organization taken from session');
$request($root, $ownerCookie, $data + ['_token'=>$nonceToken]);
$assert((int)$db->query("SELECT COUNT(*) FROM vehicles WHERE organization_id=$orgA AND plate='OLD20'")->fetchColumn() === 1,
    'B6.2 duplicate normalized plate or VIN cannot create another record');
[$code, $viewerPage] = $request($path, $viewerCookie);
preg_match('/name="_token" value="([^"]+)"/', $viewerPage, $viewerMatch);
[$writeCode] = $request($path, $viewerCookie, $data + ['_token'=>$viewerMatch[1] ?? '']);
$assert($code === 200 && !str_contains($viewerPage,'Salva scheda') && $writeCode === 403, 'B6.2 viewer can read but cannot modify via direct POST');
$db->exec("INSERT INTO vehicles(organization_id,plate,make,model,created_by,updated_by)
    VALUES ($orgB,'OLD20','Other tenant vehicle','Secret fixture',$owner,$owner)");
$foreignId = (int)$db->lastInsertId();
[$code, $foreignView] = $request($root . '/' . $foreignId, $ownerCookie);
$assert($code === 404 && !str_contains($foreignView, 'Other tenant vehicle'), 'B6.2 cross-tenant record is not disclosed');

$modules(true, true);
$request($path . '/rental-links', $ownerCookie, ['_token'=>$nonceToken,'contract_id'=>$foreignContract]);
$assert((int) $db->query('SELECT COUNT(*) FROM vehicle_rental_links')->fetchColumn() === 0, 'B6.2 links never infer identity by plate or link another tenant');
$request($path . '/rental-links', $ownerCookie, ['_token'=>$nonceToken,'contract_id'=>$legacyId]);
$request($path . '/rental-links', $ownerCookie, ['_token'=>$nonceToken,'contract_id'=>$legacyId]);
$assert((int) $db->query('SELECT COUNT(*) FROM vehicle_rental_links')->fetchColumn() === 1 && $readRental() === $legacy,
    'B6.2 explicit link and replay preserve every original rental field');

$upload = static function (string $contents) use ($nonceToken, $request, &$ownerCookie, $path): array {
    $boundary = 'LunaVehicleTestBoundaryB62';
    $body = "--{$boundary}\r\nContent-Disposition: form-data; name=\"_token\"\r\n\r\n{$nonceToken}\r\n"
        . "--{$boundary}\r\nContent-Disposition: form-data; name=\"title\"\r\n\r\nCarta di circolazione sintetica\r\n"
        . "--{$boundary}\r\nContent-Disposition: form-data; name=\"document\"; filename=\"lab.pdf\"\r\nContent-Type: application/pdf\r\n\r\n"
        . $contents . "\r\n--{$boundary}--\r\n";
    return $request($path . '/documents', $ownerCookie, $body, "Content-Type: multipart/form-data; boundary={$boundary}\r\n");
};
$upload('Non un PDF');
$assert((int) $db->query('SELECT COUNT(*) FROM vehicle_documents')->fetchColumn() === 0, 'B6.2 upload type checked from bytes, not browser MIME');
$pdf = "%PDF-1.4\n% Luna synthetic test attachment\n%%EOF\n";
$upload($pdf);
$doc = (int) $db->query("SELECT id FROM vehicle_documents WHERE vehicle_id=$id")->fetchColumn();
[$code, $body] = $request($path . "/documents/$doc/download", $ownerCookie);
[$mismatch] = $request($root . "/$foreignId/documents/$doc/download", $ownerCookie);
$assert($doc > 0 && $code === 200 && $body === $pdf && $mismatch === 404, 'B6.2 multipart archive and scoped download return identical bytes');

$stage = static function (string $text) use ($request, $path, &$ownerCookie, $nonceToken, $doc, $db, $id): int {
    $request($path . '/ocr', $ownerCookie, ['_token'=>$nonceToken,'document_id'=>$doc,'ocr_text'=>$text]);
    return (int)$db->query("SELECT MAX(id) FROM vehicle_ocr_reviews WHERE vehicle_id=$id")->fetchColumn();
};
$first = $stage("TARGA: BB123CD\nMODELLO: Da correggere\nKM: 50100\nAltro: non archiviare");
$second = $stage("TARGA: CC123CD\nMARCA: Riga uno\nMARCA: Riga due");
$secondProposal=json_decode($db->query("SELECT proposed_json FROM vehicle_ocr_reviews WHERE id=$second")->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
$assert($first > 0 && $second > $first && $plate() === 'OLD20'
    && $secondProposal['plate'] === 'CC123CD' && !isset($secondProposal['make']) && isset($secondProposal['_warnings']['make']),
    'B6.2 OCR staging alters no vehicle and ambiguous fields are not proposed');
$corrected = array_replace($data, ['plate'=>'BB123CE','model'=>'Corretto','odometer_km'=>'50100','decision'=>'apply','_token'=>$nonceToken]);
$request($path . "/ocr/$first", $ownerCookie, $corrected);
$request($path . "/ocr/$second", $ownerCookie, array_replace($corrected, ['plate'=>'CC123CD']));
$request($path . "/ocr/$first", $ownerCookie, array_replace($corrected, ['plate'=>'DD123CD']));
$assert($plate() === 'BB123CE' && $db->query("SELECT status FROM vehicle_ocr_reviews WHERE id=$first")->fetchColumn() === 'APPLIED'
    && $db->query("SELECT status FROM vehicle_ocr_reviews WHERE id=$second")->fetchColumn() === 'PENDING',
    'B6.2 corrected data applied once; stale/replay attempts cannot overwrite the reviewed plate');
$request($path . "/ocr/$second", $ownerCookie, ['_token'=>$nonceToken,'decision'=>'discard']);
$assert($db->query("SELECT status FROM vehicle_ocr_reviews WHERE id=$second")->fetchColumn() === 'DISCARDED', 'B6.2 obsolete proposal can be discarded');

$request($path . '/tasks', $ownerCookie, ['_token'=>$nonceToken,'kind'=>'MAINTENANCE','title'=>'Intervento sintetico','due_date'=>'2099-01-01','due_km'=>'50000']);
$task = (int)$db->query("SELECT id FROM vehicle_tasks WHERE vehicle_id=$id")->fetchColumn();
[$code, $detail] = $request($path, $ownerCookie);
$assert($code === 200 && str_contains($detail, 'Intervento sintetico') && str_contains($detail,'In scadenza') && str_contains($detail,'Corretto'),
    'B6.2 threshold 50000 triggers at 50100 km despite a future date');
$request($path . "/tasks/$task/complete", $ownerCookie, ['_token'=>$nonceToken,'completed_date'=>'2025-03-01','completion_notes'=>'Intervento eseguito']);
$request($path . "/tasks/$task/complete", $ownerCookie, ['_token'=>$nonceToken,'completed_date'=>'2025-03-02','completion_notes'=>'Replay']);
$assert($db->query("SELECT CONCAT(completed_date,':',completion_notes) FROM vehicle_tasks WHERE id=$task")->fetchColumn()
    === '2025-03-01:Intervento eseguito', 'B6.2 completed maintenance retains the original date and outcome');
$db->exec("UPDATE vehicle_documents SET file_bytes=CONCAT(file_bytes,'X') WHERE id=$doc");
[$code] = $request($path . "/documents/$doc/download", $ownerCookie);
$assert($code === 409, 'B6.2 changed attachment bytes are not sent');
$modules(false, true);
[$code] = $request($path . "/documents/$doc/download", $ownerCookie);
[$rentalCode] = $request('/operations/rental', $ownerCookie);
$assert($code === 403 && $rentalCode === 200 && $readRental() === $legacy, 'B6.2 deactivation is isolated from original rental records and routes');
$db->exec("INSERT INTO customers (organization_id,code,business_name) VALUES ($orgA,'B62-RENT-CUSTOMER','Synthetic rental customer')");
$customer = (int) $db->lastInsertId();
$db->exec("INSERT INTO rental_contracts (organization_id,contract_number,customer_id,customer_name,vehicle_plate,start_date,end_date,
    current_km,monthly_fee,status,invoice_day,next_invoice_date,renewal_notice_days)
    VALUES ($orgA,'B62-RUN-LEGACY',$customer,'Synthetic rental customer','LEGACY62',CURRENT_DATE(),CURRENT_DATE()+INTERVAL 1 DAY,
    12800,150,'ACTIVE',1,CURRENT_DATE(),30)");
$contract = (int) $db->lastInsertId();
$db->exec("INSERT INTO rental_tickets (organization_id,rental_contract_id,ticket_number,customer_name,opened_at,subject,sla_due_at)
    VALUES ($orgA,$contract,'B62-SLA','Synthetic rental customer',NOW(), 'Ticket lab',NOW()-INTERVAL 1 HOUR)");
$ticket = (int) $db->lastInsertId();
$request("/operations/rental/contracts/$contract/meter", $ownerCookie, ['_token'=>$nonceToken,'reading_date'=>'2025-03-01','kilometers'=>12900]);
$request('/operations/rental/automate', $ownerCookie, ['_token'=>$nonceToken]);
$request('/operations/rental/automate', $ownerCookie, ['_token'=>$nonceToken]);
$request("/operations/rental/tickets/$ticket/status", $ownerCookie, ['_token'=>$nonceToken,'status'=>'RESOLVED']);
$assert((int)$db->query("SELECT kilometers FROM rental_meter_readings WHERE rental_contract_id=$contract")->fetchColumn() === 12900
    && $db->query("SELECT CONCAT(status,':',sla_breached) FROM rental_tickets WHERE id=$ticket")->fetchColumn() === 'RESOLVED:1'
    && (int)$db->query("SELECT COUNT(*) FROM rental_deadlines WHERE rental_contract_id=$contract AND deadline_type='RENEWAL'")->fetchColumn() === 1,
    'B6.2 the old meter, ticket, SLA and renewal actions still work with Vehicles off');
$drafts = $db->query("SELECT CONCAT(d.status,':',d.total) FROM rental_invoice_links r JOIN documents d ON d.id=r.document_id WHERE r.rental_contract_id=$contract")->fetchAll(PDO::FETCH_COLUMN);
$assert($drafts === ['DRAFT:183.00'], 'B6.2 repeated legacy automation produces one unchanged synthetic rental draft; no invoice is sent');
