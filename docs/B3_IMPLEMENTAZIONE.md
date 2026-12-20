# B3 · Qualità d’uso e Novità di Luna

Base B2: 6f299d2. Versione applicativa B3: 6.9.0-php. Restano invariati stack, regole aziendali, contabilità, ruoli e permessi delle operazioni esistenti, gateway SdI e processi programmati. L’unico cambiamento allo schema è la tabella additiva per L29: nessun backfill, nessuna migrazione di dati aziendali.

| Opportunità B0 | Decisione B3 |
|---|---|
| O01 | Menu ricercabile, tasti/focus, schede coerenti, filtri ed elenchi responsive. |
| O02 | Import da file separato dalla ricezione SdI, guida e feedback finché l’operazione è in corso. Retry e nuovi formati di errore non cambiano senza prova dei flussi. |
| O03 | Ambito export reso esplicito, con lo stesso dataset filtrato; non riscritti calcoli, snapshot e documenti. |
| O09 | Guida in-app, checklist Plesk isolata e archivio L29. |
| O10 | Esito vuoto SdI distinto dall’errore nella pagina Importazioni; conferme sulle operazioni che scrivono. Nessun cambio a code, invio o contratti esterni. |
| O11 | Prove di autorizzazione server, isolamento, CSRF, filtro della risposta e canary di migrazione/rollback su schema isolato. |

O04 (export asincrono e prestazioni ad alto volume) richiede benchmark e non è incluso. O05–O08/O12 restano evoluzioni separate. Non è stato importato codice da Solar.

## Collaudi riproducibili

- tests/run.php: 13.958 controlli superati; tests/lab/check-release-catalog.php: contratto di packaging verificato.
- tests/lab/run-b1-regression.ps1: upgrade da 038 e da B2, ripristino con delta, ACL, DATEV e B2 su MariaDB temporaneo; L29 via HTTP (sessioni, isolamento, CSRF, prese visioni idempotenti, backlog, filtro, manifest guasto e schema non ancora migrato).
- Stesso runner con -BaselineArchive <ZIP-B2> e -ScreenshotDirectory <directory>: Playwright/Edge headless su loopback. Verificati 1440/768/390 px, focus e tastiera, filtri ed export CSV/PDF/XLSX, upload sintetico fermato in anteprima, annullamento della conferma massiva, archivio senza JavaScript e conferma tra schede. Impostare LUNA_PLAYWRIGHT_PATH se Playwright vive fuori dal progetto. I due server usano gli stessi dati sintetici per gli screenshot. La [guida pratica](B3_GUIDA_PRATICA.md) collega il confronto e descrive la ripetizione manuale.

Readiness tecnica per un futuro mandato B4: le modifiche sono separabili e non alterano il motore contabile. Nessuna ipotesi E01–E11 è stata promossa a regola: attesi Elian e validazione fiscale restano condizioni di accettazione dove applicabili. Prima di un rollout restano smoke Linux/Plesk, profili operativi reali, zoom/lettore di schermo assistito e benchmark su volumi rappresentativi.
