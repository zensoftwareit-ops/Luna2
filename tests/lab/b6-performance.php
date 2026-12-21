<?php

declare(strict_types=1);

// Only called from the disposable HTTP lab; benchmark phases exclude dataset creation.
$perfYear = 2041;
$db->beginTransaction();
try {
    $customer = $db->prepare('INSERT INTO customers (organization_id, code, business_name, vat_number) VALUES (?,?,?,?)');
    for ($i = 1; $i <= 6000; $i++) {
        $prefix = $i <= 60 && $i % 2 === 0 ? 'B6-ID' : 'B6ID';
        $customer->execute([$orgA, "PERF-$i", "Anagrafica sintetica $i", sprintf('%s%06d', $prefix, $i <= 60 ? intdiv($i - 1, 2) : $i)]);
    }
    $invoice = $db->prepare("INSERT INTO documents (organization_id,document_type,number,fiscal_year,document_date,counterparty_type,counterparty_id,
        counterparty_name,taxable_total,vat_total,total,status) VALUES (?,'SALES_INVOICE',?,2041,?,'CUSTOMER',1,'Riferimento sintetico',100,22,122,'ISSUED')");
    $line = $db->prepare("INSERT INTO document_lines (organization_id,document_id,line_number,description,quantity,unit_price,taxable_amount,vat_rate,vat_amount,total_amount)
        VALUES (?,?,1,'Riga sintetica B6',1,100,100,22,22,122)");
    for ($i = 1; $i <= 12000; $i++) {
        $invoice->execute([$orgA, sprintf('B6-PERF-%05d',$i), sprintf('2041-%02d-%02d', 1+intdiv($i-1,1000), 1+($i%28))]);
        if ($i <= 480) { $line->execute([$orgA,(int)$db->lastInsertId()]); }
    }
    $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) { $db->rollBack(); }
    throw $e;
}
$results = [];
foreach ([
    'filtered_list' => ['/documents/invoices?from=2041-01-01&to=2041-12-31&q=B6-PERF-003&per_page=50','B6-PERF-003', null],
    'duplicate_review' => ['/r/customers/review-duplicates?field=vat_number&page=2','B6ID000020', null],
    'csv_all_matching' => ['/documents/invoices/export/csv?from=2041-01-01&to=2041-01-28&q=B6-PERF-00','B6-PERF-00999', 999],
] as $name => [$url, $marker, $expectedRows]) {
    $samples = [];
    $bytes = 0;
    for ($i = -3; $i < 25; $i++) {
        $start = hrtime(true);
        [$status, $body] = $request($url, $ownerCookie);
        $elapsed = (hrtime(true) - $start) / 1e6;
        if ($status !== 200 || !str_contains($body, $marker) || str_contains($body, 'Warning</b>')) {
            throw new RuntimeException("B6 benchmark fixture/result mismatch: $name (HTTP $status)");
        }
        if ($expectedRows !== null && substr_count($body, "\r\n") !== $expectedRows + 1) {
            throw new RuntimeException('B6 export omitted or duplicated rows.');
        }
        if ($i >= 0) { $samples[] = $elapsed; }
        $bytes = strlen($body);
    }
    sort($samples);
    $results[$name] = ['p50_ms'=>round($samples[12],1),'p95_ms'=>round($samples[23],1),'max_ms'=>round(max($samples),1),'bytes'=>$bytes];
}
echo 'B6_PERF ', json_encode(['documents'=>12000,'analytic_lines'=>480,'customers'=>6000,'samples'=>25,'warmups'=>3,'cases'=>$results], JSON_THROW_ON_ERROR), PHP_EOL;
