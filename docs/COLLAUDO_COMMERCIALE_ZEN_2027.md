# Collaudo operativo Zen — preventivi e fatture 2027

Il candidato è stato collaudato con Chromium, MariaDB e PHP su loopback, usando
un’azienda, un cliente, un servizio e un logo sintetici. Nessun XML è stato
trasmesso allo SdI e nessuna e-mail è uscita dal laboratorio.

- **Preventivi:** creati `PREV-2026-0001` e `PREV-2027-0001` da anagrafiche
  esistenti. Riaperto il secondo, mantenuto il numero e variate descrizione,
  quantità, prezzo e sconto. Ristampa con logo e invio dell’allegato PDF a un
  server SMTP locale. Quadratura dopo la modifica: 342,00 + 75,24 = 417,24 euro.
- **Fatture:** creazione sia diretta sia tramite Preventivo → Ordine cliente →
  Fattura. La ripetizione della stessa conferma ha restituito la stessa bozza
  per entrambi i passaggi. Verificati la serie standard e il proseguimento
  FPR 1/27 → FPR 2/27, non sezionali paralleli. Verificati il PDF di cortesia,
  IBAN, scadenza personalizzata e Ri.Ba. I quattro XML di prova passano lo
  schema ordinario 1.2 disponibile nel kit locale di riferimento.
- **Invio simulato:** HTTP 503 dopo la presa in carico; stesso nome file e stesso
  SHA-256 al retry; una sola trasmissione per quel contenuto; scarto con codice
  e descrizione visibili; nuovo progressivo per il tentativo successivo;
  passaggio a Consegnato dopo «Aggiorna stato SdI». Ulteriore richiesta di invio
  non inoltrata e ritorno in bozza della fattura emessa rifiutato.

Lo scarto e la consegna sono risposte del simulatore, non ricevute ufficiali.
Non è stata collaudata la rettifica delle righe di una fattura già scartata: il
test copre la lettura dell’errore e il nuovo tentativo tecnico. La demo Plesk
non includeva queste correzioni al momento del controllo e non è stata
aggiornata. Restano da verificare il candidato aggiornato su Plesk e il
round-trip effettivo sul gateway TEST da parte di Gabriele. Se nello stesso
ambiente sono attivi TEST e PRODUCTION, il selettore applicativo privilegia
PRODUCTION: per la prova usare un’istanza non produttiva con il solo canale
TEST attivo. Non usare gli XML e gli identificativi sintetici di questo
collaudo come anagrafiche del canale ufficiale.

## Configurazione e prova SMTP

Per Zen: **Comunicazioni → Configurazione e-mail**. Selezionare **Server SMTP**,
inserire l’host del provider, porta **465** e **SSL/TLS implicito (SMTPS)**.
Inserire username, mittente autorizzato e il riferimento
`ENV:LUNA_SMTP_PASSWORD`. La password va in `LUNA_SMTP_PASSWORD` nel file
`.env` applicativo oppure nell’ambiente del runtime PHP. Se la stessa variabile
è già definita nell’ambiente del processo, Luna usa quel valore: controllare
eventuali configurazioni separate di PHP-FPM e del task CLI. Salvare, quindi
usare **Invia e-mail di prova** verso una casella controllata. L’accettazione
SMTP non equivale alla consegna finale in casella. Non occorre il cron per la
prova; la coda dei documenti continua invece a usare il processo abituale.

I valori salvati restano `SMTPS`, `TLS` (STARTTLS) e `NONE` (nessuna
cifratura). Non serve una migrazione. I tre trasporti sono verificati con
server di laboratorio su loopback, inclusa autenticazione tramite riferimento
ENV e risposta 535. Il provider di Zen non è stato contattato.

## Riproduzione in laboratorio

1. In una copia senza `.env`, configurare un MariaDB di laboratorio su
   `127.0.0.1:33339` e un database vuoto `commercial_lab_<12 cifre esadecimali>`.
   Impostare le variabili `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`
   e `DB_PASSWORD` del solo laboratorio; abilitare le estensioni PHP
   `pdo_mysql`, `mbstring`, `gd` e `fileinfo`.
2. Eseguire `php bin/luna migrate` e
   `php tests/lab/commercial-acceptance-seed.php`.
3. Eseguire in un terminale separato
   `php -S 127.0.0.1:38037 -t public tests/lab/fixtures/browser-router.php`.
4. Eseguire
   `node tests/lab/commercial-acceptance-browser.cjs output/pdf/collaudo-commerciale-2027`.
   Se Edge non è nel percorso predefinito, impostare `LUNA_EDGE`. Il runner
   apre i due simulatori locali e salva PDF, XML e il riepilogo JSON. Ripartire
   da un database vuoto per ripetere le verifiche di numerazione esatta.

Per il collaudo SMTP, dopo i punti 1–2, senza avviare il server del punto 3,
eseguire `node tests/lab/smtp-modes-http.cjs`. Il runner usa un certificato
effimero con una CA attendibile soltanto nel processo PHP di laboratorio e
richiede l’estensione OpenSSL. Su Windows, se PHP non carica le estensioni dal
proprio `php.ini`, impostare `LUNA_SMTP_LAB_PHP` e `LUNA_SMTP_LAB_EXT` al
percorso dell’eseguibile e della directory delle estensioni.
