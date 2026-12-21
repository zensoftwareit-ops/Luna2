<?php

declare(strict_types=1);

// Only included after the loopback runner has verified ownership of the disposable DB.
$db->exec("INSERT INTO module_settings (organization_id,module_key,enabled) VALUES
    ($orgA,'anagraphics',1),($orgA,'purchases',1) ON DUPLICATE KEY UPDATE enabled=1");
$insertCustomer = $db->prepare('INSERT INTO customers (organization_id, code, business_name, vat_number, tax_code, active) VALUES (?, ?, ?, ?, ?, ?)');
foreach ([
    [$orgA, 'B5-R-A', 'Scheda B5 attiva', 'LAB 12-345', 'LABCF1', 1],
    [$orgA, 'B5-R-B', 'Scheda B5 inattiva', 'lab.12345', null, 0],
    [$orgA, 'B5-R-C', 'Scheda B5 attiva', 'LAB99444', 'LABCF1', 1],
    [$orgA, 'B5-R-D', 'Scheda senza identificativo', null, null, 1],
    [$orgB, 'B5-R-X', 'RISERVATO ALTRO TENANT', 'LAB12345', null, 1],
] as $record) {
    $insertCustomer->execute($record);
}
$db->exec("INSERT INTO suppliers (organization_id,code,business_name,vat_number) VALUES
    ($orgA,'B5-R-S','Fornitore distinto B5','LAB12345')");
$review = '/r/customers/review-duplicates';
$cloneEnv = $clone . '/.env';
$partyCount = fn (): int => (int) $db->query("SELECT COUNT(*) FROM customers WHERE organization_id=$orgA")->fetchColumn();
$beforeReview = $partyCount();
[$code,$html] = $request($review, $ownerCookie);
$assert($code === 200 && str_contains($html,'Scheda B5 inattiva') && str_contains($html,'Scheda B5 attiva')
    && !str_contains($html,'LAB99444') && !str_contains($html,'RISERVATO ALTRO TENANT') && !str_contains($html,'Fornitore distinto B5'),
    'B5 duplicate review matches normalized IDs in its tenant and register only, including inactive parties');
[$code,$html] = $request($review . '?field=tax_code', $ownerCookie);
$assert($code === 200 && str_contains($html,'LABCF1') && !str_contains($html,'Scheda B5 inattiva') && $partyCount()===$beforeReview,
    'B5 identifier switch uses a different key and never changes party data');
[$code,$html] = $request($review, $viewerCookie);
$assert($code === 200 && !str_contains($html,'Apri scheda'), 'B5 read-only reviewer is not offered editing rights');
$request('/settings/modules', $ownerCookie, ['_token'=>$csrf[1], 'modules'=>['sales','imports','purchases','ecommerce']]);
[$code,$html] = $request($review, $ownerCookie);
$assert($code === 403 && !str_contains($html,'Scheda B5 attiva'), 'B5 deactivating anagraphics protects the review URL');
$request('/settings/modules', $ownerCookie, ['_token'=>$csrf[1], 'modules'=>['sales','imports','purchases','anagraphics','ecommerce']]);
file_put_contents($cloneEnv, "LUNA_B5_PARTY_REVIEW=false\nLUNA_B5_CONVERSION_PREVIEW=false\n");
try {
    [$code] = $request($review, $ownerCookie);
    $assert($code === 404, 'B5 party review can be disabled locally');
} finally {
    unlink($cloneEnv);
}

$seedSource = static function (int $org, string $kind, string $number) use ($db): array {
    $partyType = $kind === 'PURCHASE_ORDER' ? 'SUPPLIER' : 'CUSTOMER';
    $table = $partyType === 'SUPPLIER' ? 'suppliers' : 'customers';
    $party = (int) $db->query("SELECT id FROM $table WHERE organization_id=$org ORDER BY id LIMIT 1")->fetchColumn();
    $db->prepare("INSERT INTO documents (organization_id,document_type,number,fiscal_year,document_date,counterparty_type,counterparty_id,counterparty_name,status,taxable_total,vat_total,total)
        VALUES (?,?,?,2034,'2034-01-01',?,?,'Luna Lab B5','CONFIRMED',100,22,122)")
        ->execute([$org,$kind,$number,$partyType,$party]);
    $doc = (int) $db->lastInsertId();
    $db->prepare("INSERT INTO document_lines (organization_id,document_id,line_number,description,quantity,unit,taxable_amount,vat_amount,total_amount)
        VALUES (?,?,1,'Riga sintetica B5',10,'NR',100,22,122)")->execute([$org,$doc]);
    return [$doc,(int)$db->lastInsertId()];
};
[$source,$line] = $seedSource($orgA, 'SALES_ORDER', 'B5-ORD');
[$foreign,$foreignLine] = $seedSource($orgB, 'SALES_ORDER', 'B5-OTHER');
[$purchase,$purchaseLine] = $seedSource($orgA, 'PURCHASE_ORDER', 'B5-PO');
[$multi,$multiLine] = $seedSource($orgA, 'SALES_ORDER', 'B5-OMITTED');
$db->prepare("INSERT INTO document_lines (organization_id,document_id,line_number,description,quantity,unit)
    VALUES (?,?,2,'Non selezionare implicitamente',4,'NR')")->execute([$orgA,$multi]);
$multiExtra = (int) $db->lastInsertId();
$path = "/documents/orders/$source";
$form = ['_token'=>$csrf[1],'target_type'=>'SALES_INVOICE','document_date'=>'2034-01-12','warehouse_id'=>'','quantities'=>[$line=>'4']];
$preview = static function (string $path, string &$cookie, array $fields) use ($request, $assert): string {
    [$status, $body] = $request($path . '/convert-preview', $cookie, $fields);
    $assert($status === 200 && preg_match('/name="request_key" value="([a-f0-9]{32})"/', $body, $key) === 1,
        "B5 preview renders a confirmation form (HTTP $status)");
    return $key[1];
};
$sequenceCount = static fn (): int => (int) $db->query("SELECT COUNT(*) FROM document_sequences WHERE organization_id=$orgA")->fetchColumn();
$children = static fn (): int => (int) $db->query("SELECT COUNT(*) FROM documents WHERE organization_id=$orgA AND source_document_id=$source")->fetchColumn();
$postings = static fn (): int => (int) $db->query("SELECT COUNT(*) FROM journal_entries WHERE organization_id=$orgA")->fetchColumn();
$transmissions = static fn (): int => (int) $db->query("SELECT COUNT(*) FROM sdi_transmissions WHERE organization_id=$orgA")->fetchColumn();
$initial = [$sequenceCount(),$children(),$postings(),$transmissions()];
[$code] = $request($path . '/convert-preview', $ownerCookie, array_diff_key($form, ['_token'=>true]));
$assert($code === 419, 'B5 preview is CSRF-protected');
[$code] = $request("/documents/quotes/$source/convert-preview", $ownerCookie, $form);
$assert($code === 404, 'B5 wrong document type cannot be used as alternate source route');
[$code] = $request("/documents/orders/$foreign/convert-preview", $ownerCookie, $form);
$assert($code === 404, 'B5 another tenant source cannot be previewed');
[$code] = $request($path . '/convert-preview', $viewerCookie, $form);
$assert($code === 403, 'B5 viewer cannot reach conversion preview');
[$code] = $request($path . '/convert-preview', $ownerCookie, array_replace($form, ['quantities'=>[$foreignLine=>'4']]));
$assert($code === 302 && $children() === 0, 'B5 unknown line cannot turn into a default full conversion');
[$code,, $retry] = $request("/documents/orders/$multi/convert-preview", $ownerCookie, array_replace($form, ['quantities'=>[$multiLine=>'2']]));
$assert($code === 302 && $retry === "/documents/orders/$multi"
    && (int) $db->query("SELECT COUNT(*) FROM documents WHERE source_document_id=$multi")->fetchColumn() === 0,
    'B5 preview with truncated inputs never falls back to converting omitted lines');
$first = $preview($path, $ownerCookie, $form);
$stale = $preview($path, $ownerCookie, $form);
$assert($initial === [$sequenceCount(),$children(),$postings(),$transmissions()], 'B5 preview does not allocate a number, post, send or create a draft');
$otherSession = $login('owner@example.invalid');
[, $page] = $request($path, $otherSession);
preg_match('/name="csrf-token" content="([^"]+)"/', $page, $csrfOther);
$request($path . '/convert-confirm', $otherSession, ['_token'=>$csrfOther[1], 'request_key'=>$first]);
$assert($children() === 0, 'B5 preview cannot be confirmed from another session even for the same user');
[$code,, $where] = $request($path . '/convert-confirm', $ownerCookie, ['_token'=>$csrf[1],'request_key'=>$first,'target_type'=>'DDT','quantities'=>[$line=>'10']]);
$assert($code === 302 && preg_match('#^/documents/invoices/(\d+)$#D', $where, $dest) && $children() === 1, 'B5 uses only the reviewed server-side payload');
$target = (int) $dest[1];
$check = $db->query("SELECT d.status,l.quantity,l.vat_amount FROM documents d JOIN document_lines l ON l.document_id=d.id WHERE d.id=$target")->fetch();
$assert($check['status'] === 'DRAFT' && (float)$check['quantity'] === 4.0 && (float)$check['vat_amount'] === 8.8
    && $postings() === $initial[2] && $transmissions() === $initial[3], 'B5 partial conversion uses the pre-existing rounding and does not post or send');
[, $chain] = $request($path, $ownerCookie);
$assert(str_contains($chain, 'Catena documentale') && str_contains($chain, '/documents/invoices/' . $target), 'B5 links to the visited draft from its source');
$serial = $db->query("SELECT sequence_key,next_value FROM document_sequences WHERE organization_id=$orgA ORDER BY sequence_key")->fetchAll();
[$code,, $repeat] = $request($path . '/convert-confirm', $ownerCookie, ['_token'=>$csrf[1],'request_key'=>$first]);
$assert($code === 302 && $repeat === $where && $children() === 1
    && $serial === $db->query("SELECT sequence_key,next_value FROM document_sequences WHERE organization_id=$orgA ORDER BY sequence_key")->fetchAll(),
    'B5 repeat confirmation returns the existing draft and consumes no extra number');
[$code,, $bounce] = $request($path . '/convert-confirm', $ownerCookie, ['_token'=>$csrf[1],'request_key'=>$stale]);
$assert($code === 302 && $bounce === $path && $children() === 1, 'B5 a second, now stale preview cannot convert residual units accidentally');
$retryKey = $preview("/documents/orders/$multi", $ownerCookie, array_replace($form, ['quantities'=>[$multiLine=>'2',$multiExtra=>'0']]));
$payload = ['_token'=>$csrf[1],'request_key'=>$retryKey];
$db->exec("CREATE TRIGGER b5_receipt_failure_fixture BEFORE INSERT ON document_conversion_requests
    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Synthetic B5 failure'");
try {
    [$code] = $request("/documents/orders/$multi/convert-confirm", $ownerCookie, $payload);
    $assert($code === 500
        && (int) $db->query("SELECT COUNT(*) FROM documents WHERE source_document_id=$multi")->fetchColumn() === 0
        && (float) $db->query("SELECT converted_quantity FROM document_lines WHERE id=$multiLine")->fetchColumn() === 0.0
        && $serial === $db->query("SELECT sequence_key,next_value FROM document_sequences WHERE organization_id=$orgA ORDER BY sequence_key")->fetchAll(),
        'B5 a late write error rolls back document, source quantity and numbering');
} finally {
    $db->exec('DROP TRIGGER b5_receipt_failure_fixture');
}
[$code,, $retried] = $request("/documents/orders/$multi/convert-confirm", $ownerCookie, $payload);
$assert($code === 302 && str_starts_with($retried, '/documents/invoices/')
    && (int) $db->query("SELECT COUNT(*) FROM documents WHERE source_document_id=$multi")->fetchColumn() === 1,
    'B5 retry after rollback creates exactly one draft');
$purchasePath = "/documents/purchase-orders/$purchase";
$purchaseKey = $preview($purchasePath, $ownerCookie, array_replace($form, ['target_type'=>'PURCHASE_INVOICE','quantities'=>[$purchaseLine=>'3']]));
[$code,, $purchaseTarget] = $request($purchasePath . '/convert-confirm', $ownerCookie, ['_token'=>$csrf[1],'request_key'=>$purchaseKey]);
$assert($code === 302 && str_starts_with($purchaseTarget,'/documents/purchase-invoices/'), 'B5 purchase-order preview uses the existing purchase flow');
file_put_contents($cloneEnv, "LUNA_B5_CONVERSION_PREVIEW=false\n");
try {
    [$code,$legacyForm] = $request($path, $ownerCookie);
    [$disabled] = $request($path . '/convert-confirm', $ownerCookie, ['_token'=>$csrf[1],'request_key'=>$first]);
    $assert($code === 200 && str_contains($legacyForm, $path . '/convert"') && $disabled === 404 && $children() === 1,
        'B5 local switch disables preview and confirmation with the original conversion still visible');
} finally {
    unlink($cloneEnv);
}

$db->exec('RENAME TABLE document_conversion_requests TO document_conversion_requests_lab');
try {
    [$code,$oldForm] = $request($path, $ownerCookie);
    $assert($code === 200 && str_contains($oldForm, $path . '/convert"') && !str_contains($oldForm, 'Rivedi conversione'), 'B5 before migration the previous conversion remains available');
    [$code] = $request($path . '/convert-preview', $ownerCookie, $form);
    $assert($code === 404, 'B5 missing schema cannot confirm an unrecorded preview');
    [$code,, $oldTarget] = $request($path . '/convert', $ownerCookie, array_replace($form, ['quantities'=>[$line=>'1']]));
    $assert($code === 302 && str_starts_with($oldTarget,'/documents/invoices/') && $children() === 2, 'B5 prior direct conversion remains interoperable');
} finally {
    $db->exec('RENAME TABLE document_conversion_requests_lab TO document_conversion_requests');
}
