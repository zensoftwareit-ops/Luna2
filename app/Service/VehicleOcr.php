<?php

declare(strict_types=1);

namespace Luna\Service;

use InvalidArgumentException;
use RuntimeException;

/** Untrusted input becomes a proposal only. No provider or network is required. */
final class VehicleOcr
{
    public const FIELDS = ['plate'=>'Targa (A)','registration_date'=>'Immatricolazione (B)','make'=>'Marca (D.1)','version'=>'Tipo / variante (D.2)',
        'model'=>'Modello (D.3)','vin'=>'Telaio (E)','category'=>'Categoria (J)','displacement'=>'Cilindrata (P.1)',
        'power'=>'Potenza (P.2)','fuel'=>'Alimentazione (P.3)','seats'=>'Posti (S.1)','mass'=>'Massa ammessa (F.2)',
        'trailer'=>'Rimorchio frenato (O.1)','emissions'=>'Classe ambientale (V.9)','odometer_km'=>'Chilometraggio (non standard)'];
    private const MAP = ['A'=>'plate','B'=>'registration_date','D.1'=>'make','D.2'=>'version','D.3'=>'model','E'=>'vin','J'=>'category',
        'P.1'=>'displacement','P.2'=>'power','P.3'=>'fuel','S.1'=>'seats','F.2'=>'mass','O.1'=>'trailer','V.9'=>'emissions','TARGA'=>'plate','TELAIO'=>'vin','VIN'=>'vin','MARCA'=>'make',
        'MODELLO'=>'model','IMMATRICOLAZIONE'=>'registration_date','KM'=>'odometer_km'];

    /**
     * Adapter boundary: a future optional producer (e.g. Daria) may return
     * equivalent extracted text. This class never calls a remote service.
     * @return array{fields:array,warnings:array}
     */
    public static function proposal(string $text): array
    {
        if ($text==='' || strlen($text)>65536 || !mb_check_encoding($text,'UTF-8')) {
            throw new InvalidArgumentException('Testo OCR vuoto, troppo lungo o non valido.');
        }
        $fields=$warnings=$conflicts=[];
        $codes=implode('|',array_map(static fn ($key)=>preg_quote($key,'/'),array_keys(self::MAP)));
        foreach (preg_split('/\R/u',$text) ?: [] as $line) {
            if (!preg_match('/^\s*\(?('.$codes.')\)?(?:\s*[:=]\s*|\s+)(\S.*)$/iuD',$line,$m)) { continue; }
            $key=self::MAP[strtoupper($m[1])];
            $raw=trim($m[2]);
            // A second labelled field on the same line makes the boundary ambiguous.
            if (preg_match('/\s+(?:\((?:'.$codes.')\)|(?:'.$codes.')\s*[:=])\s*/iu',$raw)) {
                $conflicts[$key]=true;
            }
            $value=self::normalize($key,$raw);
            if (isset($fields[$key]) && ($fields[$key]!==$value || strlen($m[1])>3)) { $conflicts[$key]=true; }
            $fields[$key]=$value;
            if (!self::plausible($key,$value)) { $warnings[$key]='Formato incerto: confronta con l’originale.'; }
        }
        foreach ($conflicts as $key=>$_) { unset($fields[$key]); $warnings[$key]='Più letture incompatibili o campo ambiguo.'; }
        if (!$fields) { throw new InvalidArgumentException('Nessun campo univoco. Inserisci i dati manualmente o verifica l’immagine.'); }
        foreach (self::FIELDS as $key=>$_) {
            if ($key!=='odometer_km' && !array_key_exists($key,$fields) && !isset($warnings[$key])) {
                $warnings[$key]='Non rilevato.';
            }
        }
        return compact('fields','warnings');
    }

    public static function available(string $binary): bool
    {
        return function_exists('proc_open') && $binary!=='' && preg_match('~^(?:[A-Za-z]:[\\\\/]|/)~',$binary)
            && is_file($binary) && (PHP_OS_FAMILY==='Windows' || is_executable($binary));
    }

    public static function local(array $document,string $tesseract,string $pdfRenderer,string $language): string
    {
        if (!self::available($tesseract) || !preg_match('/\A[a-z]{3}(?:\+[a-z]{3}){0,2}\z/',$language)) {
            throw new RuntimeException('OCR locale non configurato. Puoi usare l’inserimento manuale o il testo OCR esterno.');
        }
        $mime=$document['mime_type'];
        $tmp=sys_get_temp_dir().DIRECTORY_SEPARATOR.'luna-ocr-'.bin2hex(random_bytes(16));
        if (!@mkdir($tmp,0700)) { throw new RuntimeException('Spazio temporaneo OCR non disponibile.'); }
        try {
            if ($mime==='application/pdf' && !self::available($pdfRenderer)) {
                throw new RuntimeException('Conversione PDF locale non configurata. Usa un’immagine oppure inserisci i dati manualmente.');
            }
            $input=$tmp.DIRECTORY_SEPARATOR.($mime==='application/pdf'?'input.pdf':($mime==='image/png'?'input.png':'input.jpg'));
            if (file_put_contents($input,$document['file_bytes'],LOCK_EX)!==strlen($document['file_bytes'])) {
                throw new RuntimeException('Impossibile preparare il documento per l’OCR.');
            }
            $stop=microtime(true)+25;
            $images=[$input];
            if ($mime==='application/pdf') {
                self::command([$pdfRenderer,'-f','1','-l','2','-scale-to','2600','-png',$input,$tmp.'/page'],$tmp,$stop);
                $images=glob($tmp.'/page-*.png') ?: [];
            }
            if (!$images || count($images)>2) { throw new RuntimeException('Non risultano pagine leggibili.'); }
            $text=[];
            foreach ($images as $image) {
                $dimensions=@getimagesize($image);
                if (!$dimensions || $dimensions[0]*$dimensions[1]>24000000 || filesize($image)>16000000) {
                    throw new RuntimeException('Immagine troppo grande o illeggibile. Riduci la risoluzione e riprova.');
                }
                $text[]=self::command([$tesseract,$image,'stdout','-l',$language,'--psm','6'],$tmp,$stop);
            }
            return implode("\n",$text);
        } finally {
            foreach (glob($tmp.'/*') ?: [] as $path) { if (is_file($path)) { @unlink($path); } }
            @rmdir($tmp);
        }
    }

    private static function command(array $command,string $cwd,float $deadline): string
    {
        $output=$cwd.'/stdout.txt'; $errors=$cwd.'/stderr.txt';
        $env=['OMP_THREAD_LIMIT'=>'1','PATH'=>PHP_OS_FAMILY==='Windows'?(string)getenv('SystemRoot').'\\System32':'/usr/bin:/bin'];
        if (PHP_OS_FAMILY==='Windows') { $env['SystemRoot']=(string)getenv('SystemRoot'); }
        $process=@proc_open($command,[0=>['pipe','r'],1=>['file',$output,'wb'],2=>['file',$errors,'wb']],$pipes,$cwd,$env,['bypass_shell'=>true]);
        if (!is_resource($process)) { throw new RuntimeException('Impossibile avviare l’OCR locale.'); }
        fclose($pipes[0]);
        try {
            do {
                $status=proc_get_status($process);
                clearstatcache();
                if (microtime(true)>$deadline || (int)@filesize($output)>65536 || (int)@filesize($errors)>65536) {
                    proc_terminate($process,9);
                    throw new RuntimeException('Limite OCR raggiunto. Usa una scansione più nitida o inserisci i campi manualmente.');
                }
                if ($status['running']) { usleep(50000); }
            } while ($status['running']);
            if ($status['exitcode']!==0) { throw new RuntimeException('L’OCR locale non ha potuto leggere il file. Verifica formato e lingua configurata.'); }
            return (string)file_get_contents($output,false,null,0,65536);
        } finally {
            proc_close($process);
        }
    }

    private static function normalize(string $key,string $value): string
    {
        $value=mb_substr($value,0,100);
        if ($key==='registration_date' && preg_match('/^(\d{2})[.\/-](\d{2})[.\/-](\d{4})$/D',$value,$date)) {
            return $date[3].'-'.$date[2].'-'.$date[1];
        }
        return in_array($key,['plate','vin'],true)?strtoupper(str_replace(' ','',$value)):$value;
    }

    private static function plausible(string $key,string $value): bool
    {
        return match($key) {
            'plate'=>(bool)preg_match('/^[A-Z]{2}\d{3}[A-Z]{2}$/D',$value),
            'vin'=>(bool)preg_match('/^[A-HJ-NPR-Z0-9]{17}$/D',$value),
            'registration_date'=>(bool)(preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$value,$m) &&
                checkdate((int)$m[2],(int)$m[3],(int)$m[1]) && $value<=date('Y-m-d')),
            'odometer_km','displacement','seats','mass','trailer'=>(bool)preg_match('/^\d{1,8}$/D',$value),
            'power'=>(bool)preg_match('/^\d{1,4}(?:[.,]\d{1,3})?$/D',$value),
            default=>mb_strlen($value)>1,
        };
    }
}
