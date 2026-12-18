# Deploy Plesk

## Configurazione dominio

1. selezionare PHP 8.2+ con handler FPM;
2. impostare la document root su `luna2-php/public`;
3. abilitare HTTPS e redirect permanente da HTTP;
4. disabilitare directory listing;
5. impostare `display_errors=Off`, `log_errors=On`, `session.cookie_httponly=1`, `session.cookie_secure=1`;
6. impostare `upload_max_filesize` e `post_max_size` coerenti con `IMPORT_MAX_BYTES`;
7. abilitare le estensioni elencate nel README.

## Deploy da branch

Nel pannello Git di Plesk collegare `zensoftwareit-ops/Luna2` e selezionare il branch `luna2-php`. Dopo ogni pull eseguire come azioni aggiuntive:

```bash
composer install --no-dev --optimize-autoloader --no-interaction
php bin/luna storage:init
php bin/luna migrate
```

Il file `.env` viene creato una sola volta sul server e non è versionato. Le directory `storage/*` devono essere scrivibili dall’utente PHP ma non pubbliche.

Al termine accedere come `SUPERUSER` a **Stato del sistema**. La pagina deve mostrare tutte le migrazioni applicate e nessuna estensione o directory mancante. Gli errori applicativi sono registrati in `storage/logs/application-YYYY-MM-DD.log` con lo stesso codice di riferimento mostrato a video. Non abilitare `APP_DEBUG` in produzione.

## Primo avvio

```bash
cp .env.example .env
php bin/luna key:generate
php bin/luna migrate
```

L’output della prima `migrate` contiene le credenziali casuali del `SUPERUSER` e non le mostrerà una seconda volta. In Plesk eseguire quindi la migrazione tramite **Attività pianificate → Esegui uno script PHP**, salvare subito le credenziali mostrate nell’output e rimuovere l’attività temporanea.

Dopo il login aprire **Aziende e utenti** per:

1. creare e inizializzare l’azienda;
2. creare il primo `OWNER` e gli altri utenti aziendali;
3. sostituire la password iniziale del superuser;
4. aprire **Gestione moduli** e scegliere le aree disponibili per l’azienda.

## Automazioni

Per un candidato Macro Update mantenere separato il laboratorio: [procedura di collaudo isolato](COLLAUDO_MACRO_PLESK.md). Nel ramo B2 `cron:daily` non dipende più dal licensing; prima di una futura riattivazione verificare code e integrazioni arretrate. Il vecchio `cron:license` non fa nulla.

Creare da **Attività pianificate → Aggiungi attività → Esegui un comando** un task ogni 5 minuti:

```bash
/opt/plesk/php/8.4/bin/php /percorso/luna2-php/bin/luna cron:daily
```

Il task elabora in modo idempotente e-mail, code marketplace, calendari, ticket/SLA, rinnovi, fatture ricorrenti e notifiche del workspace. Per il canale SdI aggiungere inoltre un task ogni cinque minuti con argomento `einvoice:sync`, seguendo `FATTURAZIONE_ELETTRONICA_GO_LIVE.md`.

Ad ogni aggiornamento autorizzato eseguire `migrate` sul database esistente: non cancellarlo e non applicare a mano singoli file SQL. In **Stato del sistema** devono risultare applicate tutte le migrazioni presenti nel pacchetto della versione installata. Il ramo Macro Update rifiuta l’avvio di un secondo migratore Luna2 sullo stesso database mentre il primo è in esecuzione. Attendere che la prima esecuzione termini e controllarne l’esito; il lock non esclude altri processi o CLI precedenti privi del lock. Se una migrazione fallisce, conservare l’errore e il backup: non presumere un rollback automatico del DDL. Le istruzioni di verifica sono in [ERP_PARITY_RELEASE.md](ERP_PARITY_RELEASE.md); per il canale fiscale seguire [FATTURAZIONE_ELETTRONICA_GO_LIVE.md](FATTURAZIONE_ELETTRONICA_GO_LIVE.md).

Se sono attivi i domini personalizzati, aggiungere anche il task ogni 5 minuti descritto in [DOMINI_PERSONALIZZATI_PLESK.md](DOMINI_PERSONALIZZATI_PLESK.md). Il solo `cron:daily` effettua un controllo riepilogativo, ma non sostituisce la sincronizzazione frequente durante l'attivazione di DNS e certificato.

Dopo la migrazione accedere con un utente aziendale `OWNER`, `ADMIN` o `ACCOUNTANT` e aprire **Centro professionale**. Verificare:

1. checklist e controlli qualità;
2. generazione di una stampa di prova;
3. presenza dei conti bancari configurati;
4. caricamento di un estratto conto campione;
5. comparsa delle notifiche dopo l’esecuzione del task pianificato.

## Backup e rollback

- dump MySQL cifrato prima di ogni migrazione;
- copia di `.env` e `storage/private` nel backup protetto;
- almeno una prova mensile di ripristino;
- per rollback codice, selezionare il commit precedente in Plesk; non fare downgrade delle migrazioni senza procedura specifica;
- per cutover Koinos, conservare anche l’export originale con checksum.
