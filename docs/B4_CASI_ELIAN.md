# B4 · E01–E11: casi sintetici per Elian

Anno di prova 2031 salvo indicazione. Le percentuali e gli importi sono input inventati per il collaudo, non istruzioni fiscali. «Oggi» distingue l’esito riprodotto dal comportamento dedotto dal codice. Per ogni caso Elian deve restituire: profilo applicabile, eventi/date, righe e conti attesi, quadratura e criterio di blocco; se non applicabile, indicare il motivo. La validazione fiscale professionale finale resta una fase separata.

### E01 — Due fonti IVA nello stesso registro

**Input:** gennaio, vendite: DATEV 100 + 22 per D1; nativo D1 100 + 22 e D2 50 + 11, non presente nel PDF. **Oggi (I14):** la precedenza per mese/registro mantiene 22 e scarta anche gli 11 di D2; la diagnostica riporta le quote escluse. Riferimenti: VatService, VatComplianceService, LipeArticleSummary. **Da decidere:** quali fonti sono complete o parziali, chi lo dichiara e con quale evidenza; chiave e fallback per distinguere duplicato da operazione unica. **Alternative:** prevalenza esplicita solo per fonte dichiarata completa, riconciliazione per documento validato, sospensione quando mancano chiavi. Se D1 è realmente duplicato e D2 pertinente, la sola quadratura aritmetica è 150 di base e 33 d’imposta: non è un atteso fiscale approvato. Restituire VP2–VP5 e dettaglio delle esclusioni.

### E02 — Date di una passiva a cavallo di periodo

**Input:** documento 30/09, ricezione SdI 02/10, registrazione 05/10, competenza 30/09, 100 + 22, settembre chiuso. Varianti: metadata SdI assente e rettifica dopo chiusura. **Oggi (codice):** data documento e ricezione distinte; il movimento usa la registrazione quando c’è, altrimenti il documento, con controlli sul periodo. Riferimenti: ImportService, AccountingService, VatService. **Da decidere:** data per prima nota, registro, detrazione e competenza nei singoli scenari. **Alternative:** richiedere evidenza/data prima di confermare, sospendere per verifica, gestire in un periodo ammesso con traccia. Consegnare quattro date per variante e motivo dell’eventuale rifiuto.

### E03 — Partitario, due pagamenti e storico DATEV

**Input:** debito 122, pagamenti 50 e 72; movimenti banca distinti, più una riga DATEV da 122 senza sottoconto univoco. **Oggi:** con imputazione certa i residui aritmetici sono 122 → 72 → 0; scollegare un movimento non storna il pagamento. B4 verifica che due abbinamenti non eccedano l’importo e che il disabbinamento non tocchi il pagamento; non cambia i criteri di attribuzione (PartyLedgerService, BankingService, ReceivablesService). **Da decidere:** trattamento delle righe storiche non attribuibili e soglia di evidenza. **Alternative:** revisione manuale, regola esplicita per identificativi univoci, riga separata «non attribuita». Restituire riconciliazione tra collettivo, sottoconto, partite e banca prima/dopo lo storno.

### E04 — Ritenuta e pagamento parziale

**Input:** compenso 300, IVA 66, ritenuta di prova 60, netto 306; versamento fornitore 100; ripetere senza mapping WITHHOLDING_PAYABLE. **Oggi:** posting e mapping distinguono fornitore ed Erario; la sottrazione lascia 206 al fornitore. Il momento di maturazione della ritenuta non si deduce da questo saldo (AccountingService, WithholdingService, ImportService). **Da decidere:** scrittura iniziale, maturazione al parziale, storno e versamento, incluse importazioni storiche. **Alternative da confrontare:** intera, proporzionale o differita secondo il profilo approvato. Restituire eventi e saldi distinti; tecnico: mapping mancante non deve lasciare una scrittura incompleta.

### E05 — Detraibilità e rettifica, senza riscrivere lo storico

**Input:** imponibile 1.000, imposta 220, detraibilità sintetica 40%, rettifica separata 20; confrontare DRAFT, APPROVED e periodo bloccato. **Oggi:** la fixture verifica importi detraibili distinti anche a parità di aliquota; aritmetica 88/132. La rettifica segue lo stato previsto dal motore, senza modifica retroattiva di uno snapshot definitivo (VatService, VatComplianceService). **Da decidere:** segno, periodo e rigo del pro-rata definitivo, spesa promiscua e variazioni. **Alternative:** delta separato nel periodo ammesso o conguaglio a consuntivo. Restituire registro, liquidazione e annuale, con evidenza per lo stato della rettifica.

### E06 — Integrazione, split, estero ed esigibilità

**Input:** acquisto 100 + 22 e integrazione gemella; fattura indipendente con IVA 22 pagata a metà, più variante senza abbinamento. **Oggi:** fixture LIPE separa la base delle integrazioni tecniche; VatService usa eventi di cassa dove previsti. 11 è solo metà aritmetica di 22. **Da decidere:** righe per TD16–TD19, split e periodi effettivi, incluse integrazioni orfane. **Alternative:** abbinamento esplicito, segnalazione e revisione, esclusione soltanto su criterio convalidato. Restituire base, IVA debito/credito, esigibilità e trattamento dell’orfano, separati per profilo.

### E07 — Regimi speciali

**Input:** bene acquistato 800, ceduto a 1.000, eventuali spese accessorie 30. **Oggi (codice):** i flag disponibili non dimostrano un flusso completo per margine o contabilità semplificata; 200 è una differenza aritmetica, non una base. Riferimenti: VatService, vat_codes, accounting_settings. **Da decidere:** quali profili usano davvero ciascun regime e metodo. **Alternative:** flusso supportato con evidenza, processo esterno documentato, non applicabile motivato. Restituire output e controlli obbligatori solo dopo analisi specialistica.

### E08 — Cespite in esercizio non solare

**Input:** esercizio 01/07/2030–30/06/2031, costo 1.000, residuale 0, tasso sintetico 10%, entrata in funzione 01/11/2030; variante dismissione prima del 30/06. **Oggi (codice):** il calcolo quota usa intervalli solari mentre il flusso di chiusura legge l’esercizio; 100 è una quota annua aritmetica prima dei correttivi. Riferimenti: AssetService, ClosingService. **Da decidere:** criterio di quota, limiti civilistico/fiscale, date e fondi. **Alternative:** separare calcolo in esercizio e prospetto solare, usare calcolo assistito con attestazione finché manca una regola. Restituire scheda cespite e scritture attese; nessun cambio B4 sul calcolo.

### E09 — Risconto, chiusura e sezionali

**Input:** costo 1.200 su 12 mesi, 3 nel primo esercizio, ultimo FPR 18/26 nel solo sezionale FPR. **Oggi (codice):** ClosingService genera assestamenti e riaperture, la sequenza dipende dal tipo/serie; 300/900 vale solo nell’ipotesi mensile lineare. **Da decidere:** criterio temporale e arrotondamenti, conti di riapertura, residui e sezionale ammesso. **Alternative:** riparto mensile, giornaliero o manuale con evidenza; gestione operativa della sequenza distinta dal calcolo. Restituire Dare/Avere pre/post, CE/SP e progressivo approvato senza riscrivere lo storico.

### E10 — Evidenze di stampa e conservazione

**Input:** due sezioni da 122 per lato; PDF e ZIP di una stampa validata, poi variazione di una scrittura o del riporto. **Oggi (B4):** le somme aritmetiche sono 244 integrale, 122 con una sola sezione; byte e hash sono verificati e un giornale superato non può bloccare il periodo. Riferimenti: OfficialPrintService, TrialBalanceService, ComplianceWorkspaceService. **Da decidere:** quali prospetti e processi servono per ciascun profilo e dove avviene la conservazione. **Alternative:** evidenza per controllo interno o consegna al conservatore incaricato. Restituire format, responsabilità e reference di verifica; il blocco applicativo non sostituisce la validazione fiscale.

### E11 — Magazzino, resi, SAL e raccordo

**Input:** 10 unità a costo 5, uscita 4, reso 1, costo tardivo 10, fattura collegata. **Oggi (codice):** quantità e consuntivo operativo sono separati dal motore contabile; 7 unità è l’identità quantitativa, 35 è solo il valore a costo invariato. Riferimenti: InventoryService, ProjectService, DocumentWorkflowService, AccountingService. **Da decidere:** metodo di valorizzazione, trattamento del costo tardivo e causali che generano contabilità. **Alternative:** solo tracciamento fisico, contabilizzazione esplicita controllata o raccordo esterno. Restituire quantità e valore prima/dopo ogni evento, scritture e controllo di non duplicazione.

**Stato:** tutte le decisioni E01–E11 restano aperte. Le evidenze B4 dimostrano coerenza tecnica e casi di regressione, non autorizzano nuove regole contabili o fiscali.
