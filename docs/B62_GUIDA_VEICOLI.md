# Luna2 6.13.0 · Guida pratica a Veicoli e Noleggio

## Installare solo sulla copia di collaudo

Usa lo ZIP completo con `vendor/` e verifica il checksum della consegna. Per l'istanza Linux/Plesk usa la [procedura della sottoscrizione isolata](COLLAUDO_MACRO_PLESK.md): radice web `public/`, DB e storage dedicati, dati sintetici, nessun servizio produttivo. Prima dell'aggiornamento della copia conserva DB, storage e chiave dell'istanza. Dalla radice del pacchetto esegui `php bin/luna migrate` con il PHP della sottoscrizione. La 6.12.0 applica la sola **043**; B6 applica **042 e 043**. Non eliminare le tabelle per tornare indietro: [arresto e ripristino](B6_AGGIORNAMENTO_ARRESTO_RIPRISTINO.md).

In **Moduli aziendali** attiva **Veicoli** e/o **Noleggio**. Noleggio aperto da solo permette di registrare i mezzi essenziali, prenotare e usare i verbali; non apre la scheda amministrativa del parco. Nessun interruttore viene attivato dalla migrazione. I contratti, gli SLA, i ticket, le letture e i documenti storici restano accessibili da **Noleggio e ticket**.

## Parco, documenti e scadenze

1. **Veicoli → Anagrafica veicoli → Nuovo veicolo**. Crea `ZZ123XY`, marca Forma, modello Campione, **49.800 km**. In **Profilo del veicolo** scegli *Leasing* e aggiungi i dati tecnici e il riferimento. La scheda non autorizza automaticamente un noleggio a terzi.
2. **Scheda → Documenti → Carica documento**. Allega PDF, JPEG o PNG, fino a 5 MB per file e 25 allegati per veicolo. Il download è protetto e verifica i byte. Anche gli allegati fanno parte del backup SQL. Modifica i dati a mano quando non serve OCR.
3. **Scheda → Scadenziario veicolo**. Registra una revisione, assicurazione, bollo, contratto o scadenza personalizzata con data scelta dall'operatore. Per il tagliando usa **50.000 km**, anticipo **300 km**: a 49.800 compare il promemoria, a 50.100 la scadenza è da gestire. Una manutenzione può avere solo la soglia km. Chiudi registrando l'esito e un costo di **123,45 €**; aggiungi una prossima scadenza o soglia per mantenere la catena dei rinnovi. Non viene creata una scrittura contabile.
4. **Veicoli → Agenda e scadenze**. Filtra targa e periodo; puoi esportare CSV, XLSX e PDF. Crea un'assegnazione interna oppure un fermo officina per bloccare il mezzo in quell'intervallo. I promemoria interni compaiono anche nelle notifiche Luna quando gira il processo di notifiche già esistente. Nessun invio esterno. Le attività B6.2 iniziali restano nella scheda storica.

[Agenda desktop](screenshots/b62-completo/01-agenda-veicoli.png) · [Scheda e rinnovi](screenshots/b62-completo/02-scheda-veicolo.png) · [Agenda mobile](screenshots/b62-completo/04-agenda-mobile.png)

## Carta di circolazione: OCR locale facoltativo

In **Scheda → Revisione carta di circolazione** scegli l'originale già caricato. Con OCR locale abilitato, **Analizza in locale** propone i campi riconosciuti. Per un PDF vengono elaborate le prime due pagine; immagini oscure, ritagliate o con campi sulla stessa riga possono richiedere revisione. Confronta targa, immatricolazione, marca, modello, telaio e dati tecnici. I codici derivano dall'[allegato I sui documenti di immatricolazione](https://eur-lex.europa.eu/legal-content/IT/TXT/?uri=CELEX%3A31999L0037). I campi mancanti, ambigui o con formato dubbio sono segnalati; la bozza non cambia l'anagrafica prima della conferma. Se la scheda è stata modificata, scarta la bozza e ricreala.

Se l'OCR non è configurato, usa l'anagrafica manuale o **Importa testo OCR**: ad esempio una riga `(A) ZZ123XY` e una `(B) 22/06/2022`. Il parser non trasferisce in anagrafica i dati personali dell'intestatario. L'originale può contenerli e rimane un allegato privato.

Per abilitare sulla sola copia B6.3, verifica la disponibilità di [Tesseract con lingua italiana](https://tesseract-ocr.github.io/tessdoc/Command-Line-Usage.html) e [pdftoppm](https://manpages.debian.org/trixie/poppler-utils/pdftoppm.1.en.html) sotto l'utente di esecuzione. Imposta i percorsi assoluti amministrativi `LUNA_VEHICLE_TESSERACT` e, per i PDF, `LUNA_VEHICLE_PDFTOPPM`; `LUNA_VEHICLE_OCR_LANG=ita`. Lascia i percorsi vuoti se non hai verificato isolamento, limiti CPU/memoria, egress e versione corretta dei binari. Il candidato usa comandi locali senza shell, in spazio temporaneo privato, e interrompe la prova dopo 25 secondi. Nessun servizio AI o Daria incluso. Il parser e la conversione Poppler del campione sono stati verificati; il binario Tesseract non era presente sul laboratorio Windows. Ripetere l'OCR effettivo in B6.3 con il [campione riproducibile](../tests/lab/fleet-ocr-input.php) e scansioni rappresentative.

## Preventivo, prenotazione e riconsegna

1. **Veicoli → Prenotazioni noleggio → Nuovo noleggio**. Seleziona un cliente già presente, veicolo, date/ore, unità e tariffa, cauzione, km inclusi e condizioni. Un preventivo è consultabile ma non impegna il veicolo. **Conferma prenotazione** verifica disponibilità e fermi; la fine è esclusiva. Per un contratto precedente senza targa o collegamento si chiede di identificare il mezzo: non si crea un'associazione automatica. Targa e date storiche rimangono nel contratto originale.
2. Le tariffe contano unità iniziate; per il mese si usa l'anniversario di calendario con adattamento a fine mese. È un calcolo commerciale modificabile nell'editor, non una regola fiscale. In **Scheda contrattuale** trovi il riepilogo stampabile: non equivale a firma o a conservazione legale.
3. **Consegna** e **Riconsegna** tracciano km, carburante/batteria, danni, accessori e una foto di riferimento per verbale. Carica la foto dalla pratica prima di selezionarla. La proroga richiede disponibilità; la riconsegna anticipata registra la data effettiva senza cancellare la fine pattuita. Esempio: 26 km percorsi, 20 inclusi, 6 in eccedenza a 0,50 € = **3,00 €** di stima, non addebito automatico. Cauzione: incasso 20, restituzione 5 → **15 €** residui; tracciamento operativo, non registrazione finanziaria.
4. **Documenti commerciali → Apri editor preventivo/fattura**. Si usa il motore documentale esistente, con cliente e prezzo proposto. Per fatturazione periodica seleziona ogni intervallo di competenza operativa; due intervalli sovrapposti per lo stesso noleggio non possono generare due bozze collegate. Verifica articolo IVA, prezzo ed extra, poi salva la bozza. Numerazione, pagamento, scadenze e registrazione seguono l'iter ordinario di Luna; nessun invio SdI e nessuna contabilizzazione automatica introdotti dal modulo. La periodicità indica preparazione per tranche, non un nuovo cron che emette fatture.

[Pratica Noleggio: condizioni, proroga e consegna](screenshots/b62-completo/03-pratica-noleggio.png)

## Checklist B6.3

Provare con due aziende sintetiche e un utente in sola lettura (consultazione ma non modifica). Provare contratti e automazioni storiche anche a Veicoli spento; verificare calendario, conflitti, upload/download, restore e ripetizione del migratore. Misurare risorse del worker OCR isolato e non abilitare collegamenti produttivi. Per i profili IVA misti rimane [il blocco L24/E01](B61_DECISIONI_ELIAN.md).
