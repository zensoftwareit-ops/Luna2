# B1 · Implementazione locale e collaudi

## Riferimenti e artefatti separati

- **Stabile:** `luna2-php` resta su `8123ee293f45a7499c8bc39407b01fb6c78aed2f`, identificato dal tag annotato permanente `luna2-pre-macro-update`. Non riscrivere il tag durante gli hotfix.
- **Macro Update:** sviluppo esclusivamente su `luna2-macro-update`. Gli hotfix stabili rilevanti si riportano selettivamente con `git cherry-pick -x` dopo verifica e regressione. Nessun merge nella stabile senza autorizzazione Zen.
- **Archivio stabile:** `output/stable/Luna2-stabile-8123ee2-sorgenti.zip` è prodotto da `git archive` del tag. `Luna2-stabile-8123ee2-con-dipendenze.zip` parte dalla stessa estrazione, contiene `vendor` generato dal lock, SQL 001–039 e istruzioni Plesk, senza `.env`, credenziali, dump o storage aziendale.
- **Artefatti Macro Update:** costruire separatamente solo da un commit esplicito del branch Macro, con nomenclatura diversa in `output/macro-update/`. Non usare il worktree e non aggiungere al pacchetto artifact precedenti. Il sorgente candidato B1 è un artefatto di sviluppo, non un rilascio o un pacchetto autorizzato al deploy.

Per riprodurre lo ZIP stabile con dipendenze: esportare il tag in una directory vuota, installare con Composer da `composer.lock` usando `install --no-dev --prefer-dist --no-interaction --no-scripts --no-plugins` con le estensioni richieste; poi eseguire `php bin/luna storage:init` nell’estrazione. Il collaudo ha usato la cache Composer offline, non ha copiato il `vendor` dal worktree. Prerequisiti PHP/Plesk in `README.md` e `docs/PLESK_DEPLOY.md` dentro il pacchetto stabile. Runtime e binari MariaDB non sono distribuiti nei due ZIP.

## Cambi implementati

1. **Concorrenza del migratore.** Un advisory lock MariaDB/MySQL per schema viene acquisito prima di qualsiasi DDL/bootstrap e liberato a fine comando. Un secondo `bin/luna migrate` con lo stesso codice e sullo stesso schema esce senza modifiche; un altro schema non viene bloccato. Non è un lock di tutte le scritture, non copre vecchie CLI che non lo rispettano e non rende atomico il DDL. Non modificati né aggiunti file SQL.
2. **L26, CSV cespiti normalizzato.** Le categorie attive già configurate si risolvono all’interno della sola azienda. Il codice esplicito è preferito; il campo precedente per nome/codice funziona se univoco. I fondi e i valori netti incoerenti o malformati sono rifiutati per riga; un fondo fiscale pari a zero non viene sostituito dal fondo civile. I cespiti degli originali Koinos seguono il percorso preesistente. Nessun nuovo criterio fiscale o automatismo contabile.
3. **Ripristino con operazioni successive.** Il [comparatore di checkpoint](B1_RECOVERY.md) blocca le differenze rispetto allo stato finale congelato. L’azzeramento non è un restore: ora è etichettato esplicitamente, conserva lo storico dei passi di migrazione e rifiuta schemi che contengono tabelle sconosciute/non transazionali invece di svuotarle.
4. **Integrità dei download DATEV.** Il download serve gli stessi byte già verificati in memoria temporanea o spool locale: file corrotto, mutato o troncato non viene presentato come originale integro. I controlli di ruolo e organizzazione restano davanti alla lettura dei file e sono esercitati tramite HTTP.
5. **Retry mail e marketplace.** Scadenza dei tentativi calcolata dall’orologio del DB che seleziona i job; il claim ricontrolla scadenza, tentativi e organizzazione per non riprendere uno stato superato. Confermato con PHP e MariaDB in fusi diversi e errori prima di qualsiasi chiamata esterna. Non dimostra consegna esattamente una volta dopo crash durante un invio e non tocca SdI.
6. **Regressioni riproducibili.** I fixture DATEV sintetici sono nel branch, non dipendono da esportazioni clienti. Riprodotta su una fonte parziale l’esclusione di un movimento nativo nello stesso registro/periodo: il fixture misura 22 inclusi e 11 esclusi, **non** prescrive quale sia il totale fiscale corretto. L24 resta aperta per Elian.

## Verifica e rollback

In PowerShell 7/Windows, con PHP CLI e i binari MariaDB disponibili localmente:

```powershell
pwsh -NoProfile -File tests/lab/verify-stable-install.ps1 -Archive output/stable/Luna2-stabile-8123ee2-con-dipendenze.zip -MariaDbBin C:/runtime/mariadb/bin
pwsh -NoProfile -File tests/lab/run-b1-regression.ps1 -MariaDbBin C:/runtime/mariadb/bin
```

Il primo test estrae lo ZIP completo, usa le migrazioni reali su un DB vuoto, ripete il comando e verifica il login via HTTP loopback. Il secondo avvia un MariaDB effimero e un’app web locale con storage isolato; collauda lock, passaggio da 038 a 039, CSV cespiti, restore mediante dump SQL e verifica storage, ACL HTTP, parser/import DATEV e retry. Usa PHP CLI con PDO MySQL, mbstring, ZIP/GD e vendor installato da lock. I DB sono sintetici e locali.

Risultati locali: PHP 8.4.28 e MariaDB 11.8.6; dalla stabile 39 migrazioni al primo passaggio, zero al secondo e login HTTP 200. Candidato B1: **62 verifiche mirate** (14 aggiornamento/cespiti, 11 recupero e azzeramento, 14 HTTP, 5 parser, 14 DATEV e 4 retry), suite generale e 597 controlli del fixture fiscale passati. Il run completo mirato ha impiegato circa 21 s sul campione locale: non è una misura p95 o una stima delle finestre di lock di produzione. I controlli fiscali sono regressioni su dati sintetici, non validazione professionale.

La reinstallazione della stabile dal tag è **un’installazione nuova**, non un downgrade schema. Per queste sole modifiche non è stata introdotta alcuna migrazione; usare il precedente pacchetto non annulla i record importati, che restano dati operativi. L’annullamento del lotto è una funzione distinta con dipendenze da verificare; per altri aggiornamenti occorrono un backup verificato e gestione separata del delta. Vedi il [registro cumulativo](MACRO_UPDATE_REGISTRO.md) per responsabilità e residui.

**Readiness B2:** B1 è completato nel perimetro implementabile e riproducibile in laboratorio. La base tecnica consente di iniziare B2 in sviluppo quando autorizzato: branch, reinstallabilità stabile, fixture, controlli concorrenza, ACL e confronto post-update sono separati e ripetibili. Non è prontezza a dismettere servizi o ad aggiornare clienti. Prima di un pilota restano necessari inventario dei profili e dei consumatori, verifica in Linux/Plesk, esercitazione con tempi/RTO/RPO e delta reali, matrice licensing/ruoli per coorte e validazioni DATEV/contabili. Non sono impedimenti per il codice B2 indipendente. L29 resta B3.
