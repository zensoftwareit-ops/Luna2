# Gabriele · Istanza di collaudo indipendente Linux/Plesk

Usare **Luna2-Macro-B1-8c2b0dc-con-dipendenze.zip** per la baseline di collaudo, oppure lo ZIP B2 indicato nel verbale di consegna per provare le correzioni successive. Contengono `vendor/` da Composer lock, migrazioni e sorgenti del singolo commit, non database né configurazioni aziendali. Non confonderli con il pacchetto stabile o con uno ZIP di soli sorgenti.

## 1. Isolamento prima dell’avvio

- Predisporre una sottoscrizione/sito di **laboratorio** indipendente e non esposto al pubblico: accesso tramite rete di test, VPN o regole autorizzate da Ops. Nessun puntamento verso vhost, job, storage o schema di produzione.
- Usare un database **vuoto** dedicato, con utente applicativo separato e diritti solo su quello schema. Niente restore o copia di database, file, token, certificati o `.env` di clienti. [Creazione database e utente in Plesk](https://docs.plesk.com/en-US/obsidian/customer-guide/website-databases/creating-databases.65157/).
- Applicare e verificare una politica di rete che neghi l’egress del processo/host di laboratorio salvo il DB di test strettamente necessario. Bloccare anche il recapito del sistema di posta locale (sendmail/MTA). Non fare prove con credenziali reali o richieste ai servizi live. Se l’isolamento non è disponibile o non è verificato, **non avviare il collaudo**.
- Non attivare attività pianificate all’installazione. In particolare niente `einvoice:sync`, `custom-domains:sync` o `cron:license`. Non usare invio mail, lookup esterne o sincronizzazioni live; non impostare canali commerciali. Eventuali collaudi futuri di integrazione devono rimanere su stub locali autorizzati.

## 2. File, PHP e configurazione

1. Verificare lo SHA-256 dello ZIP, poi estrarre nella directory riservata al candidato. Puntare **Hosting Settings → Document root** alla sola sottodirectory `public/` del candidato. Lasciare `.env`, `storage`, `vendor` e `database` fuori dalla webroot. [Document root e gestione hosting](https://docs.plesk.com/en/get-started-managing-websites-with-plesk/guide/plesk-functionality-explained/managing-web-hosting/).
2. Selezionare PHP 8.4 per FPM e usare il corrispondente binario CLI, tipicamente `/opt/plesk/php/8.4/bin/php`, verificando che sia disponibile. Controllare PDO MySQL, mbstring, GD, ZIP, DOM/SimpleXML, fileinfo e gli altri requisiti di `composer.json`. [Impostazioni PHP per dominio](https://docs.plesk.com/en-US/obsidian/customer-guide/websites-and-domains/hosting-settings/php-settings.70742/). Controllare che l’utente di sottoscrizione possa scrivere in `storage`, non nei sorgenti.
3. Copiare **solo** `.env.example` del candidato in `.env`. Impostare `APP_ENV=staging`, `APP_DEBUG=false`, URL HTTPS del laboratorio, `SESSION_NAME=luna2_macro_lab`, database e credenziali nuove. Usare un’`APP_KEY` generata per questa istanza. Impostare `LUNA_AUTHORIZATION_ENFORCEMENT=enforce` se si vuole replicare il collaudo dei ruoli. Lasciare `SDI_DRIVER=manual`, `LUNA_EINVOICE_AUTO_IMPORT=false`, senza provider/token SdI, Plesk API o licenze. Lasciare i campi SMTP senza credenziali e mantenere il trasporto effettivo disabilitato; non configurare SMTP o sendmail dall’interfaccia. Le variabili non sostituiscono il blocco di rete e MTA.

## 3. Prima installazione nello schema di collaudo

Come utente della sottoscrizione, da shell nella directory estratta e **dopo avere controllato che `.env` e variabili di processo puntino solo allo schema lab**:

```bash
/opt/plesk/php/8.4/bin/php bin/luna key:generate
/opt/plesk/php/8.4/bin/php bin/luna storage:init
/opt/plesk/php/8.4/bin/php bin/luna migrate
```

Conservare localmente la chiave e la credenziale bootstrap emesse, senza incollarle in chat, ticket o log condivisi. Impostare la chiave prima del primo accesso, poi cambiare la password del superuser da interfaccia. Se il binario è in un’altra posizione adattare i comandi al runtime della sottoscrizione. Lo ZIP contiene `vendor`: non eseguire `composer update` sul server.

Creare due aziende sintetiche dalla pagina **Azienda e utenti**, ad esempio *Laboratorio A* e *Laboratorio B*, e profili titolare e sola lettura. Non riusare identità fiscali o email esistenti: indirizzi sintetici `example.invalid`, fornitori e documenti fittizi, nessun invio elettronico. È sufficiente creare un preventivo interno per verificare anagrafiche, moduli e isolamento. Per DATEV usare le fixture in `tests/lab/datev/fixtures/`, previa impostazione dei soli conti/categorie di prova.

## 4. Fumo di collaudo e registrazione

- Verificare login e **Stato del sistema**. Ripetendo `migrate`: nessun SQL applicato due volte e stessa identità. In B2 `php bin/luna instance:status` consente la verifica tecnica senza scritture.
- Controllare export delle sole fatture dell’azienda selezionata e rifiuto di un file di un’altra azienda, senza esporre ID o dati reali. Su B2 disattivare un modulo nell’azienda A, verificare il blocco del link diretto e riabilitarlo: lo storico rimane. Verificare che non appaia più il pannello licenze.
- Per un aggiornamento di laboratorio, conservare snapshot/dump e storage dell’istanza di test, ambiente di estrazione separato e SHA-256; non sovrascrivere una versione già in uso con lo ZIP senza preflight. Registrare commit, PHP CLI, PHP-FPM, MariaDB, risultato e anomalie senza pubblicare credenziali.

Il pacchetto è stato reinstallato in isolamento Windows/MariaDB con PHP CLI; questo non sostituisce il smoke Linux/Plesk (L27). Queste istruzioni sono per Gabriele: **nessun deploy è stato eseguito da Codex**.
