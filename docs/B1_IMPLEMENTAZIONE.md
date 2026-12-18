# B1 · Separazione della stabile e prime correzioni

## Riferimenti e artefatti separati

- **Stabile:** `luna2-php` resta su `8123ee293f45a7499c8bc39407b01fb6c78aed2f`, identificato dal tag annotato permanente `luna2-pre-macro-update`. Non riscrivere il tag durante gli hotfix.
- **Macro Update:** sviluppo esclusivamente su `luna2-macro-update`. Gli hotfix stabili rilevanti si riportano selettivamente con `git cherry-pick -x` dopo verifica e regressione. Nessun merge nella stabile senza autorizzazione Zen.
- **Archivio stabile:** `output/stable/Luna2-stabile-8123ee2-sorgenti.zip` è prodotto da `git archive` del tag. `Luna2-stabile-8123ee2-con-dipendenze.zip` parte dalla stessa estrazione, contiene `vendor` generato dal lock, SQL 001–039 e istruzioni Plesk, senza `.env`, credenziali, dump o storage aziendale.
- **Artefatti Macro Update:** costruire separatamente solo da un commit esplicito del branch Macro, con nomenclatura diversa in `output/macro-update/`. Non usare il worktree e non aggiungere al pacchetto artifact precedenti. Il sorgente candidato B1 è un artefatto di sviluppo, non un rilascio o un pacchetto autorizzato al deploy.

Per riprodurre lo ZIP stabile con dipendenze: esportare il tag in una directory vuota, installare con Composer da `composer.lock` usando `install --no-dev --prefer-dist --no-interaction --no-scripts --no-plugins` con le estensioni richieste; poi eseguire `php bin/luna storage:init` nell’estrazione. Il collaudo ha usato la cache Composer offline, non ha copiato il `vendor` dal worktree. Prerequisiti PHP/Plesk in `README.md` e `docs/PLESK_DEPLOY.md` dentro il pacchetto stabile. Runtime e binari MariaDB non sono distribuiti nei due ZIP.

## Cambi implementati

1. **Concorrenza del migratore.** Un advisory lock MariaDB/MySQL per schema viene acquisito prima di qualsiasi DDL/bootstrap e liberato a fine comando. Un secondo `bin/luna migrate` con lo stesso codice e sullo stesso schema esce senza modifiche; un altro schema non viene bloccato. Non è un lock di tutte le scritture, non copre vecchie CLI che non lo rispettano e non rende atomico il DDL. Non modificati né aggiunti file SQL.
2. **L26, CSV cespiti normalizzato.** Le categorie attive già configurate si risolvono all’interno della sola azienda. Il codice esplicito è preferito; il campo precedente per nome/codice funziona se univoco. I fondi e i valori netti incoerenti o malformati sono rifiutati per riga; un fondo fiscale pari a zero non viene sostituito dal fondo civile. I cespiti degli originali Koinos seguono il percorso preesistente. Nessun nuovo criterio fiscale o automatismo contabile.

## Verifica e rollback

In PowerShell 7/Windows, con PHP CLI e i binari MariaDB disponibili localmente:

```powershell
pwsh -NoProfile -File tests/lab/verify-stable-install.ps1 -Archive output/stable/Luna2-stabile-8123ee2-con-dipendenze.zip -MariaDbBin C:/runtime/mariadb/bin
pwsh -NoProfile -File tests/lab/run-b1-regression.ps1 -MariaDbBin C:/runtime/mariadb/bin
```

Il primo test estrae lo ZIP completo, usa le migrazioni reali su un DB vuoto, ripete il comando e verifica il login via HTTP loopback. Il secondo collauda i lock concorrenti, il passaggio da 038 a 039 preservando un conto testimone e l'identità, e il CSV cespiti con annullamento limitato ai record creati e audit preservato. I DB sono sintetici e locali. Il ripristino di un database reale con operazioni successive non è collaudato qui.

Risultati locali: PHP 8.4.28 e MariaDB 11.8.6; dalla stabile 39 migrazioni al primo passaggio, zero al secondo e login HTTP 200. Candidato B1: 14 verifiche mirate, suite generale superata e 597 controlli del fixture fiscale. I controlli fiscali sono regressioni su dati sintetici, non validazione professionale.

La reinstallazione della stabile dal tag è **un’installazione nuova**, non un downgrade schema. Per queste sole modifiche non è stata introdotta alcuna migrazione; usare il precedente pacchetto non annulla i record importati, che restano dati operativi. L’annullamento del lotto è una funzione distinta con dipendenze da verificare; per altri aggiornamenti occorrono un backup verificato e gestione separata del delta. Restano aperti L09, L11, L23, L27 e L28: non dedurre la compatibilità produttiva da questo laboratorio. L29 resta B3.
