# B6 · Evidenze del candidato 6.11.1

Base B5: 3669950. Candidato con sorgenti, vendor da Composer lock, 41 migrazioni già esistenti, catalogo di quattro release e guide. Nessuna nuova migrazione B6, nessun accesso produttivo o intervento sul gateway SdI o sui servizi centrali.

| Area | Esito sintetico / riproduzione |
|---|---|
| Integrità e regressione B1–B5 | tests/run.php: 14.616 controlli al primo giro B6; tests/lab/run-b4-fiscal.ps1: 615 asserzioni su MariaDB. Suite integrata tests/lab/run-b1-regression.ps1: DATEV, isolamento, ruoli, moduli, numerazione, rollback, restore, L29, conversione e ripetizione. I14 resta riproducibile con IVA mista parziale. |
| Browser | Runner con BaselineArchive B2 ed Edge/Playwright: viewport 1440/768/390, tastiera, focus, archivio senza JavaScript, conferma tra schede, filtri ed export, CSV in anteprima. In più: raggruppamento anagrafiche filtrato da tastiera e ordine → DDT in bozza su mobile. Non è un audit completo di accessibilità o un collaudo con lettore di schermo. |
| Code e simulatori | Webhook firmato sintetico → coda → cron → stesso ordine aggiornato senza nuovi tentativi dopo completamento; modulo disattivato salta il lavoro. SMTP loopback: 451, nessun retry prematuro, poi accettazione senza terzo invio; Q01–Q04 confermano backoff e limiti. SdI solo stub loopback: ricezione, dettaglio, ACK e stato in uscita, non invio live. |
| Concorrenza e ripristino | Lock del migratore tra due connessioni e indipendenza tra schemi; riconciliazioni concorrenti B4, conferme superate e rollback B5. Il runner B6 avvia le baseline autentiche, migra in avanti con dati già presenti e usa dump/restore reale: bozza post-upgrade, pagamenti, presa visione e ricevuta di conversione. La mancanza del file post-upgrade blocca il confronto; la coppia finale SQL/storage deve coincidere. |

### Prestazioni di laboratorio

MariaDB 11.8.6, PHP 8.4.28, HTTP loopback Windows. Dataset: 12.000 documenti, 480 righe analitiche e 6.000 clienti nel tenant sintetico. Tre riscaldamenti e 25 richieste seriali per caso; tempi end-to-end inclusa risposta, senza TLS/FPM/Plesk. Il CSV comprende esattamente 999 righe più l’intestazione. Il runner verifica contenuto e assenza di warning prima di accettare una misura.

| Operazione | p50 | p95 | Max |
|---|---:|---:|---:|
| Elenco fatture, testo e periodo | 151,5 ms | 167,2 ms | 169,8 ms |
| Verifica duplicati, seconda pagina | 83,3 ms | 99,3 ms | 103,3 ms |
| Export CSV con filtri | 213,7 ms | 234,6 ms | 241,3 ms |

Riproduzione: impostare LUNA_B6_PERF=1 nel processo del runner di laboratorio; per le prove browser indicare lo ZIP B2 con BaselineArchive e, se necessario, il percorso Playwright con LUNA_PLAYWRIGHT_PATH. Per il test su pacchetti usare tests/lab/verify-stable-install.ps1 con Archive candidato e PreviousArchives (stabile pre-Macro Update, B4, B5). I tempi osservati non sono una soglia produttiva; restano throughput concorrente, memoria FPM, lock/restore su volumi reali e misure sulla coorte.

### Difetti B6 corretti

- **L41:** la stessa consegna firmata non deve creare più job. La deduplica è limitata a quel canale e distingue l’ID di consegna dall’ID ordine. Se manca l’ID di consegna, usa evento e corpo esatto. L’inserimento dell’evento e della coda è atomico. Il replay legacy è riconosciuto quando è lo stesso evento/corpo e risulta già accodato o elaborato. Non è un recupero automatico di code vecchie o esiti provider incerti.
- Etichetta accessibile esplicita per la destinazione nell’anteprima di conversione, rilevata dal collaudo browser B6. Nessun cambiamento alle regole contabili o ai contratti SdI.

[Guida di collaudo](B6_GUIDA_COLLAUDO.md) · [Gate per B7](B6_GATE_B7.md) · [Aggiornamento, arresto e ripristino](B6_AGGIORNAMENTO_ARRESTO_RIPRISTINO.md).
