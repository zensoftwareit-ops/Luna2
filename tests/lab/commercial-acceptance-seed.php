<?php

declare(strict_types=1);

use Luna\Core\Database;
use Luna\Service\OrganizationLogo;
use Luna\Service\OrganizationService;

if (PHP_SAPI !== 'cli' || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_PORT') !== '33339'
    || !preg_match('/\Acommercial_lab_[a-f0-9]{12}\z/', (string) getenv('DB_DATABASE'))
    || is_file(dirname(__DIR__, 2) . '/.env')) exit(2);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
$db = Database::connect();
$org = (new OrganizationService($db))->create([
    'business_name'=>'Azienda Sintetica Collaudi', 'vat_number'=>'00000000001', 'tax_code'=>'00000000001',
    'country_code'=>'IT', 'fiscal_regime'=>'RF01', 'address'=>'Via Esempio 1', 'city'=>'Milano',
    'postal_code'=>'20100', 'province'=>'MI', 'iban'=>'IT60X0542811101000000123456',
]);
$db->prepare('INSERT INTO users (organization_id,name,email,password_hash,role) VALUES (?,?,?,?,?)')
    ->execute([$org, 'Operatore laboratorio', 'commercial-lab@example.invalid', password_hash('LaboratorioSoloLoopback2027!', PASSWORD_ARGON2ID), 'OWNER']);
$db->exec("INSERT INTO customers (organization_id,code,business_name,vat_number,tax_code,address,postal_code,city,province,country_code,sdi_code,payment_days,payment_method_code,bank_name,bank_abi,bank_cab)
    VALUES ($org,'CLI-LAB','Cliente Sintetico Collaudi','00000000002','00000000002','Via Esempio 2','10100','Torino','TO','IT','0000000',30,'MP05','Banca Sintetica','05428','11101')");
$db->exec("INSERT INTO products (organization_id,code,name,unit,sale_price,vat_rate)
    VALUES ($org,'SERV-LAB','Consulenza di collaudo','NR',100,22)");
$db->exec("INSERT INTO api_endpoint_configs (organization_id,service_key,display_name,environment,base_url,send_path,receive_path,status_path,enabled,timeout_seconds)
    VALUES ($org,'EINVOICE_SDI','Simulatore locale','TEST','http://127.0.0.1:38038','/v1/einvoices/outbound','/v1/einvoices','/v1/einvoices/outbound/{id}',1,3)");
$logo = imagecreatetruecolor(300, 90);
imagefill($logo, 0, 0, imagecolorallocate($logo, 23, 58, 110));
imagestring($logo, 5, 65, 36, 'COLLAUDO LUNA2', imagecolorallocate($logo, 255, 255, 255));
ob_start();
imagepng($logo);
(new OrganizationLogo($db, $org))->replace((string) ob_get_clean());
