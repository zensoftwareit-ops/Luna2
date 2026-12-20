# Luna2 B3 · Guida pratica alle novità

Per Gabriele e per chi collauda la demo. Gli esempi e le schermate sono stati preparati su aziende sintetiche. Confronto: **B2 6f299d2 → B3 6.9.0**.

## 1. Preparare una copia della demo B2

1. Lascia intatta la demo attuale come riferimento. Crea una copia indipendente della sola demo sintetica con sottoscrizione, directory, sessione e database dedicati. Verifica prima l’isolamento secondo la [guida Linux/Plesk](COLLAUDO_MACRO_PLESK.md). Non collegare SdI live, posta effettiva, API Plesk o marketplace.
2. Salva uno snapshot coerente del **database e dello storage** della copia, dopo avere fermato i processi schedulati. Estrai lo ZIP B3 in una directory distinta; conserva .env, APP_KEY e storage della copia di collaudo con i permessi corretti. Non sovrascrivere codice o configurazioni della demo B2. Lo ZIP contiene già vendor.
3. Verifica che il database indicato da .env e dall’ambiente del processo sia **solo quello della copia**. Da directory B3, come utente della sottoscrizione e con lo stesso runtime PHP del sito:

   ```bash
   /opt/plesk/php/8.4/bin/php bin/luna migrate
   ```

   Su B2 si applica solo 040_release_acknowledgements.sql. Ripetendo il comando non deve risultare alcuna nuova migrazione. Punta la radice web del sito di collaudo alla directory public/ di B3.
4. Prova con un titolare e un utente di sola lettura. Non attivare cron o servizi esterni per il test. Se devi tornare al solo codice B2, conserva la tabella additiva e le prese visioni: non sovrascrivere il database corrente con un dump pre-B3. Se occorre ripristinare dati, applica il [runbook di ripristino](RIPRISTINO_COMPLETO.md).

## 2. Cosa provare nell’interfaccia

| Percorso | Prova e risultato atteso |
|---|---|
| **Menu laterale → Trova nel menu** | Scrivi «fatture attive» o «prima nota». Compaiono le voci corrispondenti senza cambiare moduli o permessi. Invio porta il focus alla prima corrispondenza; Esc pulisce la ricerca. Su mobile, apri il menu con il pulsante in alto a sinistra; Esc chiude e restituisce il focus. |
| **Vendite → Fatture attive** o **Acquisti → Fatture passive** | Imposta date, stato o controparte e premi **Applica filtri**. Controlla il riepilogo, poi apri **Esporta risultati** e scegli PDF, XLSX o CSV. L’export usa i filtri applicati e non dipende dalla pagina corrente. Con oltre 25 elementi, usa **Righe per pagina → Aggiorna** e verifica che i filtri restino impostati. |
| **Vendite → Fatture attive → Nuova fattura** | Verifica l’intestazione, il campo cliente e i campi obbligatori. Salva un documento sintetico solo in bozza. Non usare il tasto di invio SdI. |
| **Anagrafiche → Clienti** | In **Filtri** imposta un criterio, spunta alcune righe e prova **Azzera selezione**. Ripeti, scegli **Esporta selezione** e verifica il CSV. Per **Disattiva**, prova prima **Annulla** nel dialogo e controlla che nessuno stato cambi. |
| **Importazioni → Da file → Carica e analizza** | Carica un CSV sintetico di clienti. Verifica i messaggi durante il caricamento, poi stato e righe del lotto. Prima di **Conferma importazione**, verifica che l’anagrafica sintetica non sia ancora stata scritta. La scheda **Fatture passive da SdI** resta separata: non usarla nel collaudo senza uno stub autorizzato. |
| **Aiuto → Guida rapida** | Apri i percorsi per navigazione, elenchi e importazioni. I link non abilitano moduli o permessi. |
| **Dashboard → modale Novità di Luna** | Al primo caricamento utile premi Esc o **Più tardi**: nella sessione non viene riproposta. Esci e accedi di nuovo; prova **Ho letto questa versione**. La presa visione vale anche su un altro browser per lo stesso utente, ma non per un secondo utente. |
| **Aiuto → Novità di Luna** | Cambia i filtri **Versione** e **Categoria**. L’archivio rimane disponibile dopo la presa visione e senza JavaScript. Confronta titolare e sola lettura: le note relative a funzioni non consentite non devono comparire. |

## 3. Confronto visivo

**Fatture attive — filtri applicati ed export.** [B2](b3-screenshots/01-b2-fatture-desktop.png) · [B3](b3-screenshots/02-b3-fatture-desktop.png)

![B3 — fatture attive, riepilogo dei filtri e formati di esportazione](b3-screenshots/02-b3-fatture-desktop.png)

**Importazioni — due flussi distinti e lotti recenti.** Desktop: [B2](b3-screenshots/03-b2-importazioni-desktop.png) · [B3](b3-screenshots/04-b3-importazioni-desktop.png). Mobile: [B2](b3-screenshots/05-b2-importazioni-mobile.png) · [B3](b3-screenshots/06-b3-importazioni-mobile.png).

![B3 — importazioni da file e ricezione SdI con schede distinte](b3-screenshots/04-b3-importazioni-desktop.png)

**Novità di Luna.** [Modale su desktop](b3-screenshots/07-b3-novita-modale.png) · [Archivio filtrato su mobile](b3-screenshots/08-b3-archivio-mobile.png).

![B3 — modale delle novità al primo accesso utile](b3-screenshots/07-b3-novita-modale.png)
