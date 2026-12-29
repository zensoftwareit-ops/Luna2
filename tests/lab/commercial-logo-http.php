<?php

declare(strict_types=1);

use Luna\Core\Database;
use Luna\Service\OrganizationLogo;

if (PHP_SAPI !== 'cli' || $argc !== 2 || !preg_match('/\Alogo_lab_[a-f0-9]{12}\z/', (string) getenv('DB_DATABASE'))
    || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_PORT') !== '33338') {
    exit(2);
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';
$db = Database::connect();
$assert = static function (bool $ok, string $test): void {
    if (!$ok) throw new RuntimeException($test);
    echo "PASS: $test\n";
};
$db->exec("INSERT INTO organizations (business_name) VALUES ('Logo A'),('Logo B')");
$orgA = (int) $db->query("SELECT id FROM organizations WHERE business_name='Logo A'")->fetchColumn();
$orgB = (int) $db->query("SELECT id FROM organizations WHERE business_name='Logo B'")->fetchColumn();
$db->exec("UPDATE organizations SET vat_number='00000000001' WHERE id=$orgA");
$db->exec("INSERT INTO customers (organization_id,business_name,vat_number) VALUES ($orgA,'Cliente sintetico','00000000002')");
$customer = (int) $db->lastInsertId();
$db->exec("INSERT INTO documents (organization_id,document_type,number,fiscal_year,document_date,due_date,counterparty_type,counterparty_id,
    counterparty_name,payment_method_code,vat_collectability,taxable_total,vat_total,total,balance_due,status)
    VALUES ($orgA,'SALES_INVOICE','LOGO-SYNTH',2031,'2031-02-01','2031-03-01','CUSTOMER',$customer,'Cliente sintetico','MP05','I',100,22,122,122,'ISSUED')");
$doc = (int) $db->lastInsertId();
$db->exec("INSERT INTO document_lines (organization_id,document_id,line_number,description,quantity,unit,unit_price,taxable_amount,vat_rate,vat_amount,total_amount)
    VALUES ($orgA,$doc,1,'Riga sintetica',1,'NR',100,100,22,22,122)");
$secret = bin2hex(random_bytes(16));
$users = $db->prepare('INSERT INTO users (organization_id,name,email,password_hash,role) VALUES (?,?,?,?,?)');
foreach ([[$orgA,'owner','OWNER'],[$orgA,'reader','VIEWER'],[$orgB,'other','OWNER']] as [$org,$alias,$role]) {
    $users->execute([$org, $alias, $alias . '@example.invalid', password_hash($secret, PASSWORD_ARGON2ID), $role]);
}
$pngImage = imagecreatetruecolor(74, 25);
ob_start(); imagepng($pngImage); $png = (string) ob_get_clean();
$jpegImage = imagecreatetruecolor(74, 25);
ob_start(); imagejpeg($jpegImage); $jpeg = (string) ob_get_clean();
$tooWide = imagecreatetruecolor(2001, 1);
ob_start(); imagepng($tooWide); $oversized = (string) ob_get_clean();
$port = 38036;
$ext = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'ext';
$options = [PHP_BINARY,'-n','-d',"extension_dir=$ext",'-d','extension=mbstring','-d','extension=pdo_mysql',
    '-d','extension=gd','-d','extension=fileinfo','-S',"127.0.0.1:$port",'-t','public',__DIR__.'/fixtures/browser-router.php'];
$proc = proc_open($options, [0=>['pipe','r'],1=>['file',$argv[1].'/http.out','w'],2=>['file',$argv[1].'/http.err','w']],
    $pipes, dirname(__DIR__, 2), array_replace(getenv(), ['LUNA_AUTHORIZATION_ENFORCEMENT'=>'enforce','SESSION_NAME'=>'luna_logo_lab']),
    ['bypass_shell'=>true]);
if (!is_resource($proc)) throw new RuntimeException('Unable to start logo HTTP lab.');
fclose($pipes[0]);
$call = static function (string $route, string &$cookie, array|string|null $data = null, ?string $boundary = null) use ($port): array {
    $headers = $cookie === '' ? '' : "Cookie: $cookie\r\n";
    if ($data !== null) {
        $headers .= 'Content-Type: ' . ($boundary ? "multipart/form-data; boundary=$boundary" : 'application/x-www-form-urlencoded') . "\r\n";
    }
    $ctx = stream_context_create(['http'=>['method'=>$data === null?'GET':'POST', 'header'=>$headers,
        'content'=>is_array($data)?http_build_query($data):($data??''), 'follow_location'=>0, 'ignore_errors'=>true, 'timeout'=>4]]);
    $body = @file_get_contents("http://127.0.0.1:$port" . $route, false, $ctx);
    $response = $http_response_header ?? [];
    foreach ($response as $line) {
        if (preg_match('/^Set-Cookie: (luna_logo_lab=[^;]+)/i', $line, $match)) $cookie = $match[1];
    }
    return [preg_match('/^HTTP\/\S+ (\d+)/', $response[0] ?? '', $match) ? (int)$match[1] : 0, (string)$body];
};
try {
    $cookie = '';
    for ($i=0; $i<40; ++$i) {
        [$status] = $call('/health', $cookie);
        if ($status === 200) break;
        usleep(100000);
    }
    $assert($status === 200, 'local logo HTTP lab ready');
    $login = static function (string $alias) use ($call,$assert,$secret): array {
        $cookie = '';
        [, $page] = $call('/login', $cookie);
        preg_match('/name="_token" value="([^"]+)"/', $page, $csrf);
        [$status] = $call('/login', $cookie, ['_token'=>$csrf[1]??'', 'email'=>$alias.'@example.invalid', 'password'=>$secret]);
        $assert($status === 302, 'synthetic account authenticated');
        [, $page] = $call('/dashboard', $cookie);
        preg_match('/name="_token" value="([^"]+)"/', $page, $csrf);
        return [$cookie, $csrf[1] ?? ''];
    };
    [$owner,$ownerCsrf] = $login('owner');
    [$reader,$readerCsrf] = $login('reader');
    [$other,$otherCsrf] = $login('other');
    $upload = static function (string &$cookie, string $token, string $bytes, int $ignoredOrg) use ($call): array {
        $b='LunaLogoUploadBoundary';
        $body="--$b\r\nContent-Disposition: form-data; name=\"_token\"\r\n\r\n$token\r\n"
            ."--$b\r\nContent-Disposition: form-data; name=\"organization_id\"\r\n\r\n$ignoredOrg\r\n"
            ."--$b\r\nContent-Disposition: form-data; name=\"logo\"; filename=\"claimed.png\"\r\nContent-Type: image/png\r\n\r\n$bytes\r\n--$b--\r\n";
        return $call('/settings/company/logo',$cookie,$body,$b);
    };
    $a = new OrganizationLogo($db,$orgA);
    $b = new OrganizationLogo($db,$orgB);
    [$status,$xmlBefore] = $call("/documents/invoices/$doc/xml",$owner);
    $assert($status === 200 && str_contains($xmlBefore,'<RegimeFiscale>RF01</RegimeFiscale>')
        && str_contains($xmlBefore,'<ModalitaPagamento>MP05</ModalitaPagamento>'), 'fiscal XML retains fiscal regime and payment codes');
    [$status] = $upload($reader,$readerCsrf,$png,$orgA);
    $assert($status === 403 && $a->preview() === null, 'viewer cannot upload');
    [$status] = $upload($owner,'',$png,$orgA);
    $assert($status === 419 && $a->preview() === null, 'logo upload requires CSRF');
    [$status] = $upload($owner,$ownerCsrf,$png,$orgB);
    $assert($status === 302 && $a->preview() !== null && $b->preview() === null, 'upload uses the authenticated organization, not a submitted ID');
    [, $page] = $call('/settings/company',$owner);
    $assert(str_contains($page,'data:image/png;base64,') && str_contains($page,'Sostituisci logo'), 'settings shows current logo preview');
    [$status,$pdf] = $call("/documents/invoices/$doc/pdf",$owner);
    $assert($status === 200 && str_starts_with($pdf,'%PDF') && str_contains($pdf,'/Subtype /Image'), 'commercial download includes its company logo');
    [$foreignStatus,$outside] = $call("/documents/invoices/$doc/pdf",$other);
    $assert($foreignStatus !== 200 && !str_starts_with($outside,'%PDF'), 'other company cannot download the commercial document or its logo');
    [$status,$xmlAfter] = $call("/documents/invoices/$doc/xml",$owner);
    $assert($status === 200 && $xmlAfter === $xmlBefore, 'printed logo leaves fiscal XML byte-for-byte unchanged');
    $before = $a->preview();
    foreach (['<svg/>', $oversized, str_repeat('x', OrganizationLogo::MAX_BYTES + 1)] as $bad) {
        $upload($owner,$ownerCsrf,$bad,$orgA);
        $assert($a->preview() === $before, 'invalid format or size cannot replace the saved logo');
    }
    $upload($other,$otherCsrf,$jpeg,$orgA);
    $upload($owner,$ownerCsrf,$jpeg,$orgA);
    $assert($a->preview()['width'] === 74 && $a->preview()['height'] === 25 && str_starts_with($a->preview()['src'], 'data:image/jpeg;base64,')
        && $b->preview() !== null, 'JPEG replacement uses actual format and dimensions; other logo remains independent');
    $call('/settings/company/logo/remove',$owner,['_token'=>$ownerCsrf,'organization_id'=>$orgB]);
    $assert($a->preview() === null && $b->preview() !== null, 'removal affects only the authenticated organization');
} finally {
    proc_terminate($proc);
    proc_close($proc);
}
