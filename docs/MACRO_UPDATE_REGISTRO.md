# Registro cumulativo permanente · B6.1 e B6.2

Fonte corrente. L01–L41 restano tracciate con il riesame B6; L42 copre Veicoli e la transizione del Noleggio. I registri precedenti restano fotografie storiche. P0 blocca l’area applicabile, P1 va risolta prima di estendere, P2 è da deliberare. Le voci restano aperte salvo dove indicato; responsabili proposti salvo l’analisi E01–E11 affidata a Elian.

| ID | Priorità | Questione | Responsabile | Criterio di accettazione | Stato | Evidenza oggi / prossima prova |
|---|---|---|---|---|---|---|
| L01 | P0 | Versioni/schema/cron/personalizzazioni per istanza ignoti | Zen Ops | Manifest sanitizzato e prove per profilo | Aperta | Collector letto in laboratorio; produttivo non censito; FPM/cron da completare |
| L02 | P0 | Raccordo LIPE, classificazioni, snapshot ed export | Elian + Zen | Quadrature code-by-code su periodo approvato, evidenze PDF/XLSX/CSV | Aperta | Fixture sintetico superato nel dossier base; E01/E05/E06 aperti |
| L03 | P0 | Date sostanziali distinte e periodi protetti | Elian | Fixture CP04, regole documentate e firmate | Aperta | Metadati 038; E02 |
| L04 | P0 | Doppioni e attribuzione storico/analitica | Elian + Zen | Registro, mastrini e partite riconciliati | Aperta | Analitica presente; E03 e caso DATEV reale non eseguito |
| L05 | P1 | Automatismi e ripresa import passivo | Zen | Errori ripetibili, prova esito netto, nessun doppio posting/ack | Aperta | Flusso staging/ack da incrociare con fixture E02/E04 |
| L06 | P0 per i profili coinvolti | Regimi, cassa, split/reverse e pro-rata | Elian | Matrice approvata, casi ed eccezioni tracciati | Aperta | Implementazione parziale; E05–E07 |
| L07 | P1 | Distinzione stampa e conservazione | Elian + Zen | Processo e responsabilità documentate, record verificabili | Aperta | Snapshot e hash riscontrati; E10 |
| L08 | P1 | Confini contabilità–logistica/commesse | Zen prodotto + Elian | Flusso e trattamento stock/costo validati | Aperta | Confine da dimostrare; E11 |
| L09 | P0 | Restore e attività post-aggiornamento | Zen Ops | Checkpoint + delta, prove CP08, tempi misurati e nessuna perdita | Aperta | Dump e ripristino reali in laboratorio: vecchio backup, file mancante e costo alterato bloccati, copia finale verificata. Restano PITR/replay reale, volumi, eventi in transito e RTO/RPO. |
| L10 | P0 | Isolamento, ACL e permessi export/cron | Zen tecnica | Matrice ruoli/aziende, prove negative e revisione indipendente | Aperta | HTTP isolato: autenticazione, separazione tenant/export, viewer e CSRF verificati. Restano matrice completa per profili reali e verifica di accessi/cron durante B2. |
| L11 | P1 | Fonti di test DATEV non autosufficienti | Zen QA | Fixture consentiti, riproducibili, separati da dati aziendali | Aperta | Fixture versionati nel branch, CSV/XLS/XLSX/ZIP e integrazione I01–I14; sessioni UI DATEV end-to-end e casi da concordare con Elian restano aperti. |
| L12 | P1 | Prestazioni e finestre di lock non misurate | Zen QA/Ops | p95, RAM, durata migrazioni e condizioni stabili su dataset rappresentativi | Aperta | Suite allargata ~21 s su laboratorio sintetico; non è una misura p95 su volumi né una garanzia per finestre di lock reali. |
| L13 | P2 | Portata del riuso Solar e scelte di stack | Zen prodotto/tecnica | Decisione con costi/benefici e gate misurabili | Aperta | O01–O12 proposti; selezione da deliberare |
| L14 | P1 | Cron, retry, code e stato consegna end-to-end | Zen Ops | Replay controllato, audit notifiche, nessuna reintegrazione col gateway live in questo mandato | Aperta | Q01–Q04: backoff e tentativi terminali verificati senza rete su mail ed e-commerce. Restano replay provider e gestione di esiti incerti/worker interrotti. |
| L15 | P1 | Accessibilità e navigazione su flussi di lavoro reali | Zen prodotto | Tastiera/zoom/mobile e prove operatore per i workflow prioritari | Verificata in parte; aperta per la demo | [Modalità di prova e confronti B2/B3](B3_GUIDA_PRATICA.md). Restano lettore di schermo assistito, zoom e flussi completi di profili operativi reali. |
| L16 | P1 | Cespiti: calcolo per anno solare contro esercizi non solari | Elian + Zen QA | Fixture di confine con date, quote e scritture riconciliate | Aperta | Anno solare riscontrato in codice; E08 |
| L17 | P0 | Transizione moduli/ACL senza entitlement sostitutivi | Zen tecnica + Gabriele | B2-A/C: nessun licensing locale; matrice configurazione, ruoli e storico prima/dopo | Verificata in laboratorio; aperta per il pilota | Isolamento, permessi, attivazione amministrativa e accesso allo storico provati; inventariare i moduli effettivi e confrontare i profili reali prima della promozione. |
| L18 | P0 | Rimuovere tutti i tetti commerciali utenti/aziende; preservare ruoli e vincoli tecnici | Zen tecnica | B2-B: ulteriori utenti/aziende attivabili con ruoli legittimi, isolamento e sicurezza invariati | Risolta tecnicamente in sviluppo B2 | Collaudo HTTP: creazione e riattivazione oltre i vecchi limiti; solo il superutente può creare aziende. |
| L19 | P0 | Disaccoppiare cron da licenza senza interrompere i job operativi | Zen Ops | Outage endpoint simulato, replay e nessun arresto di task non commerciali | Verificata in laboratorio; aperta per il pilota | Cron operativo collaudato con licenza revocata e archivio assente. Prima del pilota inventariare schedulazioni e code arretrate; verificare la riattivazione senza duplicati. |
| L20 | P0 | Consumatori WP, Stripe, provisioning e componenti centrali condivisi | Zen Ops + proprietari servizi | Inventario ownership e quiet period senza chiamate; firma di dismissione selettiva | Aperta | Il candidato non usa il licensing centrale. Altri consumatori e servizi restano da censire; nessuno spegnimento o revoca. |
| L21 | P0 | Indipendenza SdI, Plesk, identità, policy HTTP e rilasci | Zen Ops + owner gateway | Smoke inbound/outbound/ack, DNS/certificati e aggiornamenti via stub, nessun cambio gateway | Verificata in parte; aperta per Plesk | SdI su stub loopback: ricezione, dettaglio, ACK e stato in uscita; identità invariata. Restano DNS, certificati, FPM e smoke su Plesk isolato. |
| L22 | P0 | Transizione rollbackabile e retention licenze | Zen Ops + Zen tecnica | Ponte e storico reversibili con operazioni post-pilota; approvare retention, nessuna cancellazione prematura | Aperta | B2 non cambia schema né elimina l’archivio. Restore da provare nel pilota con riconciliazione delle operazioni successive; retention definitiva da decidere. |
| L23 | P1 | Diagnostico B0 e futuro censimento non invasivo | Gabriele + Zen Ops | Test con canary, negazione scrittura, differenze schema e limite end-to-end su profili approvati; raccolta separata | Aperta | D01–D06 superati su MariaDB/Windows, incluso arresto del collector a 12 s; restano adapter, limiti Linux e censimento autorizzato |
| L24 | P0 se profilo misto | Precedenza DATEV per periodo/registro con fonte parziale | Elian + Zen QA | E01 riprodotto, saldo senza omissioni o doppioni e confronto fonti | Aperta; protezione tecnica B6.1 | I14 riprodotto: filtrati 11 di IVA nativa oltre 22 DATEV. B6.1 rileva l'interferenza per azienda/mese/tipo di registro, inclusi eventi di cassa, e impedisce nuove finalizzazioni interessate. Nessuna correzione al calcolo: pendono criteri di completezza e identità, test di riconciliazione e validazione del profilo. |
| L25 | P1 | Completezza contabile per profilo e perimetro Elian | Elian + Zen prodotto | Schede E01–E11 approvate o motivate non applicabili; separare validazione finale | Aperta | [Dati e alternative](B4_CASI_ELIAN.md) e [indicazioni preliminari B5](B5_IMPLEMENTAZIONE.md); restano decisioni e validazione fiscale. |
| L26 | P1 per il profilo che usa il CSV normalizzato cespiti | Import CSV cespiti non passa categoria richiesta | Zen QA + Elian | Fixture positiva categoria valida, negativa categoria altrui/fondi incoerenti, nessun parziale | Risolta tecnicamente in sviluppo B1 | `779ca4f`: [regressione locale](../tests/lab/b1-regression.php), categoria valida e legacy univoca, rifiuto righe incoerenti/estranee, annullamento e audit. Nessun deploy né chiusura di E08 |
| L27 | P1 | FPM effettivo, processi pianificati e metadati Plesk non acquisiti automaticamente | Zen Ops + Gabriele | Adapter limitato a ID noti e valori sanitizzati, prova su Linux/Plesk isolato, nessun segreto/egress e tempo misurato | Aperta | Solo dichiarati nel report B0; nessun censimento produttivo |
| L28 | P0 per B7 | Gate consolidamento B6 e prova rollout/rollback per coorte | Zen coordinamento + Ops | Dossier integrale firmato; restore con delta verificato, RTO/RPO e arresto attivabile, mandato B7 separato | Aperta | Roadmap B0–B7 definita; nessuna distribuzione testata su host reali |
| L29 | P1 · B3 | Novità di Luna / What's New | Zen prodotto + tecnica + QA | Catalogo versionato nel pacchetto, modale e backlog, presa visione server per utente/versione, archivio con ACL, accessibilità e fallback; nessuna dipendenza centrale | Implementata e collaudata in sviluppo B3 | [Validazione e processo editoriale](B3_RELEASE_NOTES.md), prove HTTP e browser in laboratorio. Approvazione note e smoke operativo prima di una distribuzione. |
| L30 | P1 | Retry mail ed e-commerce calcolati con orologi diversi | Zen QA | Fusi PHP/DB diversi, ritardo rispettato e limite tentativi | Risolta tecnicamente in sviluppo B1 | Q01–Q04; claim ricontrolla scadenza, tentativi e organizzazione. L14 resta aperta per flussi esterni. |
| L31 | P1 | Azzeramento confuso con restore; storico migrazioni e tabelle non Luna2 a rischio | Zen Ops | Schema non previsto rifiutato prima dei DML, `migration_steps` intatti e UI esplicita | Risolta tecnicamente in sviluppo B1 | Regressione su tabelle personalizzate e reset esplicito, in copia sintetica. Nessun reset produttivo. |
| L32 | P1 | Download DATEV rileggeva il file dopo la verifica | Zen QA | Consegnare solo i byte già verificati; bloccare contenuto corrotto/differente | Risolta tecnicamente in sviluppo B1 | Prova HTTP con file valido, altra azienda, ruolo non ammesso e file alterato a pari lunghezza. |
| L33 | P1 | Il webhook e-commerce deve rispettare l’abilitazione del proprio tenant e rifiutare richieste prive di una chiave configurata | Zen QA | Con modulo disattivato o senza chiave, nessun job; con modulo attivo e firma valida, coda solo nel tenant del canale | Risolta tecnicamente in sviluppo B2 | [Regressione HTTP](../tests/lab/b1-acl.php) con firma sintetica, senza marketplace reali. |
| L34 | P1 | Stato documento in export poteva essere sostituito dal codice HTTP; parametro paginazione assente produceva warning nei download | Zen QA | Export con stato reale, dataset coerente con elenco, nessun warning e dati della sola azienda | Risolta tecnicamente in sviluppo B3 | Prova di link e contenuto CSV con Playwright e regressione HTTP con due aziende sintetiche. |
| L35 | P0 | Il blocco del giornale poteva finalizzare righe non rappresentate dalla stampa validata | Zen QA | Rifiutare scritture o riporti cambiati; non modificare stato, finalizzazione o periodo in caso di rifiuto | Risolta tecnicamente in sviluppo B4 | Stampa sintetica superata, riporto tardivo e rigenerazione provati. E10 resta aperta. |
| L36 | P1 | Download e ZIP fiscali riaprivano file già verificati | Zen QA | Byte validati uguali a quelli consegnati; file alterato e archivio di altra azienda rifiutati | Risolta tecnicamente in sviluppo B4 | Prove con sostituzione a pari dimensione, manifest ZIP e segregazione. Non attesta conservazione. |
| L37 | P0 | Riapertura o sovrascrittura del prospetto IVA annuale bloccato | Zen QA | Stato, dati e validazione invariati in caso di downgrade o ricalcolo non ammesso | Risolta tecnicamente in sviluppo B4 | Regressioni su rinnovo bozza, blocco, tentativo di riapertura, rigenerazione e altra azienda. |
| L38 | P1 | Residuo banca non corrente durante riconciliazioni concorrenti | Zen QA | Due sessioni non superano l’importo; disabbinare non storna il pagamento | Risolta tecnicamente in sviluppo B4 | Due connessioni MariaDB, conflitto o rifiuto sul residuo, replay e disabbinamento. E03 e prove con volumi reali aperte. |
| L39 | P1 | Verifica dei possibili duplicati nelle anagrafiche (O05) | Zen prodotto + QA | Identificativi coincidenti per archivio e azienda, senza scritture; nessuna fusione implicita | Implementata in sviluppo B5 | Prove HTTP su identificativi, isolamento, ruolo e interruttore locale. Fusioni e attribuzioni automatiche non implementate. |
| L40 | P1 | Anteprima e conferma idempotente delle conversioni (O12) | Zen prodotto + QA | Nessuna scrittura in anteprima; una bozza per conferma; rifiuto piano superato e rollback completo | Implementata in sviluppo B5 | Regressioni su vendite/acquisti, numerazione, ACL, 041, replay e retry. Resta il collaudo sulla demo isolata. |
| L41 | P1 | La stessa consegna e-commerce poteva accodare un secondo job | Zen QA | Replay identico con/senza ID consegna, preservando gli aggiornamenti distinti sullo stesso ordine e il perimetro del canale | Risolta tecnicamente in B6 | Prove HTTP con firma sintetica, retrocompatibilità replay legacy esatto, worker locale, modulo spento e nessun nuovo job su replay. Non riguarda SdI o stati incerti dei provider (L14). |
| L42 | P1 | Compatibilità di Veicoli con Noleggio e collaudo operativo | Zen QA + Ops | Migrazione additiva senza alterare contratti/storico; attivazioni indipendenti; upload/download, revisione OCR, scadenze e ripristino isolati | Implementata in sviluppo B6.2; B6.3 aperto | [Regressione legacy](../tests/lab/b62-vehicles-http.php), [regressione flotta](../tests/lab/b62-fleet-http.php), [upgrade e restore](../tests/lab/b6-upgrade.php), [guida](B62_GUIDA_VEICOLI.md). |
| L43 | P1 | Pianificazione unificata, compatibilità dei contratti e OCR facoltativo | Zen QA + Ops | Nessuna sovrapposizione nella stessa agenda, conservazione dei contratti, documenti commerciali senza fatturazione autonoma, OCR non bloccante | Implementata; collaudo runtime B6.3 aperto | Intervalli senza sovrapposizione, cauzioni e verbali tracciati, promemoria interni e OCR con revisione. Da verificare Tesseract/Poppler reali e loro isolamento sul worker Linux, volumi, documenti rappresentativi e applicabilità delle regole B6.1. Daria non collegata. |

### Riesame B6: evidenza raggiunta e dipendenze residue

T = correzione risolta con evidenza tecnica; L = verificato solo in laboratorio; P = prova Linux/Plesk isolata ancora necessaria; R = inventario, dati, profili o servizi reali con mandato separato; E = decisione/validazione specialistica. Sigle combinate non costituiscono chiusura. Le evidenze trasversali sono nei [risultati B6](B6_EVIDENZE.md); i criteri sopra rimangono vincolanti.

| ID | Esito B6 | Evidenza o prossimo stop |
|---|---|---|
| L01 | L/P/R | Runtime di laboratorio identificato; inventario FPM, cron e personalizzazioni per coorte non acquisito. |
| L02 | L/E | Suite fiscale su classificazioni, snapshot ed export sintetici; attesi E01/E05/E06 aperti. |
| L03 | L/E | Date e metadata su fixture; esito professionale E02 su periodi e rettifica aperto. |
| L04 | L/R/E | Partitari e precedenze riprovati; fonte mista reale e attribuzioni E03 da validare. |
| L05 | L/P/R/E | Import/rollback e adapter in isolamento; crash tra archivio/ACK/posting, profili E02/E04 reali ancora da verificare. |
| L06 | L/E | Raffronto fiscale sintetico senza nuovo criterio per E05–E07. |
| L07 | L/R/E | Hash e ZIP verificati; adozione/conservatore e obblighi per profilo da validare. |
| L08 | R/E | E11 e scelte di raccordo stock/commesse restano aperte; nessuna nuova scrittura. |
| L09 | L/P/R | Backup finale e ripristino con delta sintetico verificati; PITR, watermark e RTO/RPO reali non acquisiti. |
| L10 | L/P/R | Ruoli e due tenant verificati via HTTP; matrice profili reali e configurazione FPM/cron da completare. |
| L11 | L/R/E | Fixture e replay I01–I14; copertura end-to-end di ogni formato/profilo reale ed evidenze approvate restano aperte. |
| L12 | L/P/R | Campioni HTTP con benchmark sintetico, non sostituiscono p95 e capacità della coorte. |
| L13 | L/R | Scelte di riuso B3/B5 applicate senza dipendenze Solar; evoluzioni non selezionate restano separate. |
| L14 | L/P/R | SMTP, webhook, retry e cron isolati; recovery di job a esito incerto e provider non provati. |
| L15 | L/P/R | Prove Playwright per viewport, tastiera e aggiornamenti; zoom assistito, lettore di schermo e utenti reali restano aperti. |
| L16 | E/R | Nessuna modifica alle quote per esercizi non solari; E08 per installazioni applicabili. |
| L17 | L/P/R | Moduli locali, storico e RBAC provati; differenze con profili esistenti prima del pilota. |
| L18 | T | Creazione/riattivazione oltre i vecchi limiti; ruolo superutente e isolamento invariati. |
| L19 | L/P/R | Cron senza licensing e rispetto moduli; arretrati e riattivazione da verificare. |
| L20 | R | Nessun censimento di produzione o spegnimento condiviso. |
| L21 | L/P/R | SdI su stub, identità preservata; FPM/DNS/certificati e dipendenze live non provati. |
| L22 | L/P/R | Archive legacy conservato; restore con delta sintetico; retention e ritorno per singolo profilo da approvare. |
| L23 | L/P/R | Evidenze B0 conservate; diagnostico Linux/Plesk e acquisizione autorizzata mancanti. |
| L24 | L/E/R | I14 riprodotto; criterio autorevolezza e completezza non approvato. **Stop B7 per profili IVA misti interessati.** |
| L25 | E/R | Indicazioni preliminari E01–E11 registrate; nessuna validazione finale. |
| L26 | T | CSV cespiti normale, righe estranee/errate e rollback audit riprovati; E08 distinta. |
| L27 | P/R | PHP-FPM effettivo, metadati/schedulazioni e diagnostico su Plesk non acquisiti. |
| L28 | L/P/R | Candidato, runbook e [blocchi per coorte](B6_GATE_B7.md) predisposti; firme, RTO/RPO e mandato B7 mancanti. |
| L29 | T/L/P | Manifest, validazione, presa visione e fallback passati; restano approvazione note e smoke operativo. |
| L30 | T | Q01–Q04 ripetuti con clock e limiti; non risolve recovery di stati incerti. |
| L31 | T | SQL estraneo bloccato prima dei DML e storico migrazioni preservato. |
| L32 | T | Rifiuto a pari dimensione e originali disponibili solo al profilo autorizzato. |
| L33 | T | Gate modulo e firma nuovamente provati; replay distinto in L41. |
| L34 | T | Stato su export e filtri conservati, CSV/PDF/XLSX e isolamento riprovati. |
| L35 | T | Stampa e riporto superati non chiudono il giornale; E10 resta aperta. |
| L36 | T | Fascicoli con byte verificati e alterazioni respinte; nessuna attestazione di conservazione. |
| L37 | T | Prospetto IVA annuale bloccato non riaperto né rigenerato. |
| L38 | T/R/E | Residuo concorrente verificato in laboratorio; abbinamenti reali e E03 aperti. |
| L39 | T/L/P | Confronto in sola lettura, ruoli e prova browser; volumi/coorte Plesk da verificare. |
| L40 | T/L/P | Stale/replay/retry e conversione browser; ricevuta verificata dopo restore sintetico, pilota da fare. |
| L41 | T/R | Replay locale corretto; provider, arretrati e cutover ibridi da verificare se applicabili. |

**Regole permanenti:** non riutilizzare ID; mantenere anche risolti, duplicati e non applicabili. Per la chiusura servono commit/versione, ambiente, scenario, atteso/ottenuto, evidenze riproducibili, perimetro e conferma del responsabile; accettazione dossier o decisione strategica non equivalgono a chiusura tecnica. Registrare data e approvatore della variazione di stato e il collegamento al gate del macroblocco.

| Revisione | Cambio |
|---|---|
| Dossier preliminare | Apertura L01–L16 |
| Dossier integrativo | Conferma L01–L16, apertura L17–L25 |
| Preparazione B0 | Decisione definitiva: rimuovere commercial licensing e tutti i limiti relativi, non sostituirli. L17–L22 rimangono aperti come verifiche di transizione. Nuove L26–L28; E01–E11 non chiuse. |
| Integrazione B3 | Aperta L29, Novità di Luna. Aggiunti progettazione e gate; nessuna implementazione autorizzata. |
| Prosecuzione B0 | Aggiornate le evidenze L11 e L23 con collaudi sintetici aggiuntivi. Nessun gate chiuso. |
| Avvio B1 | B0 accettato. Stabile/tag separati dal branch Macro Update. L26 risolta localmente con regressione; L09, L11, L23, L27 e L28 restano aperte. |
| Chiusura implementativa B1 | Guardie di ripristino, ACL HTTP, fixture DATEV e retry collaudati. L30–L32 risolte tecnicamente; L09, L10, L11, L12, L14, L24 e L27 restano aperte per le evidenze residue indicate. B2 avviabile in sviluppo solo su mandato; nessuna promozione o dismissione. |
| Chiusura implementativa B2 | [Codice, prove e criteri di transizione](B2_IMPLEMENTAZIONE.md). L18 e L33 risolte tecnicamente; L17 e L19–L22 mantengono le verifiche di pilota e operatività indicate. Nessuna promozione, dismissione centrale o modifica al gateway SdI. |
| Consegna implementativa B3 | [Perimetro e collaudi](B3_IMPLEMENTAZIONE.md). L29 implementata, L34 corretta; L15 e L27 mantengono le prove residue. E01–E11 aperte, nessun cambio al motore contabile. |
| Consegna tecnica B4 | [Correzioni e collaudo](B4_IMPLEMENTAZIONE.md); L35–L38 risolte in sviluppo. E01–E11 mantengono decisione e validazione distinte. Nessuna promozione in produzione. |
| Consegna implementativa B5 | [Perimetro e prove](B5_IMPLEMENTAZIONE.md); L39–L40 implementate. Ricevute le indicazioni preliminari di Elian, senza promozione a regole fiscali. Nessun deploy. |
| Consolidamento B6 | Riesame L01–L40 preservato, L41 aggiunta. [Evidenze](B6_EVIDENZE.md) e [procedura da approvare](B6_AGGIORNAMENTO_ARRESTO_RIPRISTINO.md). Nessun mandato B7. |
| Accettazione B6 e gate operativo | Candidato `e5dee69`, 6.11.1: archivio verificato localmente; ciclo Linux/Plesk non avviato. L27 e L28 non chiuse, L24/E01 bloccante per fonti IVA native e DATEV parziali. E01–E11 aperte, nessuna autorizzazione B7. |
| B6.1 consolidamento contabile | Checkpoint B6 `e5dee69` conservato; collaudo operativo Plesk rinviato a dopo il consolidamento contabile e B6.2. L02/L24: anteprima invariata ma fonti sovrapposte segnalate; blocco di nuove finalizzazioni della liquidazione e degli stati di validazione/blocco per LIPE, annuale e stampa ufficiale della liquidazione. L03–L05/E02–E04, E11: regressioni su date originali, residui, conti distinti anche con mapping mancante, giacenza e replay. L06/E05: approvazione esplicita, controllo del periodo corrente e invalidazione atomica. L07/E10: stampa non bloccabile con sovrapposizione rilevata dopo la validazione; nessuna attestazione di conservazione. [Decisioni residue E01–E11](B61_DECISIONI_ELIAN.md); L24 ed E01–E11 non chiuse. Nessuna migrazione o intervento produttivo. |

Evidenze B6.1: [casi sintetici mirati](../tests/lab/b61-accounting-cases.php), 634 asserzioni nella suite fiscale PHP/MariaDB, suite generale e regressione isolata B1–B6 (migrazioni, ripristino, HTTP, DATEV e stub) superate. Nessun esito Plesk né validazione fiscale. Le questioni senza un atteso approvato non sono marcate come risolte.

| Revisione successiva | Evidenza e residui |
|---|---|
| Chiusura tecnica B6.1 | [Schede E01–E11 aggiornate](B61_DECISIONI_ELIAN.md). Nessun riporto automatico di credito provvisorio con fonti sovrapposte (L24); ricezione nota successiva al mese della detrazione immediata impedisce un nuovo definitivo o riporto (L03); sottoconti non attribuiti esposti e righe definitive/chiuse protette (L04/L07). Restano le sole decisioni fiscali, di profilo e sui documenti rappresentativi dichiarate nelle schede. L24/E01 resta bloccante. |
| B6.2 Veicoli | Modulo autonomo, Noleggio subordinato nel menu ma attivabile indipendentemente. Migrazione 042 solo additiva senza backfill; documenti e revisioni conservati nel DB con isolamento e controllo di integrità. Nessuna AI integrata, nessun invio o contabilizzazione automatica. Collaudo Linux/Plesk ancora da eseguire; nessun mandato B7. |
| B6.2 estensione flotta | Candidato 6.13.0; migrazione additiva 043 e checkpoint 6.12.0 conservato. Agenda condivisa, scadenze/assegnazioni/verbali, OCR locale opt-in, bozza commerciale sul motore Luna2. Conservate le configurazioni e le funzioni del Noleggio precedente. B6.3 Linux/Plesk e L24/E01 restano aperti; nessun deploy o intervento SdI. |
