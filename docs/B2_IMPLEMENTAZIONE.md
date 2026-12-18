# B2 · Dismissione licensing — implementazione locale

Il gestionale, le rotte e il cron ordinario funzionano senza erogazione, verifica, firma, piano o tetti commerciali. Non è stato introdotto un licensing locale. Il progetto esterno di erogazione non è stato modificato né spento; il gateway SdI e i suoi contratti non sono stati modificati.

## Risultato applicativo

- Rimossi client di verifica, lifecycle, controllo firma/cache, controller e pannello licenze e limiti commerciali su utenti/aziende. Restano controllo dei ruoli (stessa modalità configurabile), CSRF, perimetro per azienda, unicità, validazione password, continuità del titolare e lock tecnico per le modifiche concorrenti agli utenti. La creazione delle aziende resta riservata al superuser.
- I moduli usano soltanto `module_settings` per azienda e i default del catalogo. Non viene creato o modificato alcun override durante l’upgrade. Modulo esplicitamente spento: accesso via rotta diretto bloccato, job dedicati non eseguiti, dati non cancellati. Riabilitando il modulo, la visibilità torna ai soli ruoli autorizzati. Il webhook marketplace risolve il tenant dal canale, non dall’eventuale sessione.
- `cron:daily` non legge né sincronizza licenze. `cron:license` è transitoriamente un **no-op** che non accede al DB né alla rete, per non interrompere le vecchie schedulazioni. Si potrà rimuovere il job al rollout autorizzato; non rimuovere `cron:daily`.
- Diagnostica `instance:status` in sola lettura. `instance_identity`, domini, certificati, progressivi, documenti e impostazioni SdI restano indipendenti e non vengono rinumerati o riscritti.
- Nessun nuovo SQL. Sono conservate le migrazioni 010–012 e le relative tabelle per riproducibilità, archivio e ritorno controllato. Non sono una policy operativa: l’unico trattamento residuo di riferimenti legacy è nel comando distruttivo e separato di azzeramento, per non lasciare riferimenti orfani. Non cancellare chiavi o storico finché serve ripristinare il codice precedente, né riattivare un endpoint per far girare B2.

## Evidenze e operatività

`tests/lab/run-b1-regression.ps1` rimane il runner integrato Windows/PowerShell 7: MariaDB 11.8.6 usa-e-getta e PHP 8.4.28. Le prove esercitano creazione/riattivazione oltre i vecchi limiti, divieto di creare aziende per il titolare, due aziende con dati distinti, ACL/CSRF anche su accesso diretto, blocco di download a modulo spento e recupero dello storico a modulo riattivato. `cron:daily` ha aggiornato scadenze con archivio commerciale revocato e anche con tabelle di licensing assenti. Il vecchio task dedicato è innocuo senza DB. Gli adapter SdI hanno usato esclusivamente uno stub loopback per ricezione, ACK e stato in uscita; non è stato trasmesso alcun documento reale.

La regressione HTTP verifica anche che il webhook e-commerce non accodi operazioni se il modulo è spento o manca la chiave e accodi nel tenant corretto con una firma valida.

**Prima di un pilota futuro:** inventariare impostazioni locali e precedenti differenze indotte dalla licenza, ruoli e storico. La rimozione dei blocchi commerciali rende operativi i moduli già abilitati o attivi per default; non usare un precedente stato commerciale come impostazione amministrativa implicita. Verificare e concordare eventuali differenze di visibilità/scrittura per ruoli ordinari nei profili reali e controllare i **job arretrati** prima di riattivare le schedulazioni: le code prima sospese dalla licenza non sono necessariamente vuote. Nessuna attivazione, osservazione o pulizia dei sistemi esterni è stata svolta.

Per B1/B2 utilizzare [la guida al collaudo isolato](COLLAUDO_MACRO_PLESK.md). Per tornare indietro preservare DB e storage correnti e seguire [la verifica del ripristino](B1_RECOVERY.md). Il precedente codice può ancora dipendere dal licensing e non si deve ripristinare un vecchio DB sopra la copia corrente. Il collaudo locale non autorizza pilot, ritiro endpoint o cancellazione di archivi.
