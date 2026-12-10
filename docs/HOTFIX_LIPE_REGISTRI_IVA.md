# Hotfix LIPE e registri IVA

## Evidenze e perimetro

- Prima: `VatComplianceService::monthSummary()` sommava le basi per tipo di registro. Rispettava l’esclusione già memorizzata sul movimento e la prevalenza DATEV su DOCUMENT, ma non una classificazione dell’articolo. Mancava anche il raccordo con le rettifiche approvate del mese.
- I riepiloghi dei registri già distinguevano codice, descrizione, aliquota, natura e riferimento: non è confermata un’aggregazione per sola aliquota o sola Natura XML. Mancavano però la separazione per detraibilità effettiva, classificazione acquisto, operazione ed esigibilità e l’evidenza di indetraibile e totale operazione.
- L’anagrafica `vat_codes` include ambito vendite/acquisti, detraibilità indicativa, natura, taxability, territorialità, reverse, split e informazioni sul regime. Taxability e territorialità possono arrivare come testo dal catalogo importato: non sono decisioni VP2/VP3. Il movimento conserva codice, dati descrittivi, profilo applicato e importi IVA. Il riepilogo usa i dati del movimento, non la percentuale corrente nell’anagrafica.

## Matrice di raccordo (da validare con il commercialista)

Riferimenti: [istruzioni ufficiali VP2–VP5](https://def.finanze.it/DocTribFrontend/getContent.do?id=%7B3F69162E-B900-4A41-AB7A-8C24785B35B5%7D#page=16), [provvedimento AdE 125654/2024](https://www.dirittobancario.it/wp-content/uploads/2024/03/Provvedimento-AE-14-marzo-2024-LIPE.pdf#page=1), [FAQ AdE sui registri e sulle integrazioni](https://assistenzafe.agenziaentrate.gov.it/FatturazioneUIKIT/fatture-e-corrispettiviassistenza-on-line-9.html).

| Operazione | Base VP2/VP3 | Imposta VP4/VP5 |
|---|---|---|
| Imponibile, esente rilevante, non imponibile rilevante | Inclusione da confermare per i righi applicabili | Importi del movimento, se dovuti/detraibili |
| Art. 15 o fuori campo effettivamente non rilevante | Esclusione esplicita sul codice e sul lato interessato, con motivazione | Nessuna esclusione automatica nel calcolo dell’imposta |
| Non soggetta territoriale art. 21 c.6-bis | Verificare inclusione VP2 nei casi con obbligo di fattura; non inferire VP3 dalla Natura | Secondo gli importi applicati |
| Acquisto indetraibile 0% o parziale | La detraibilità non decide l’inclusione VP3 | VP5 usa l’effettivo detraibile registrato, non l’aliquota nominale |
| Reverse charge, intra-UE e importazione | Acquisto rilevante in VP3; l’integrazione tecnica TD16–TD19 nel registro vendite non crea VP2; una vendita soggetta a reverse reale può concorrere a VP2 | Rilevare imposta esigibile e detratta una sola volta; abbinamenti assenti o doppio debito riconoscibile segnalati |
| Split payment | Valutare VP2/VP3 in base all’operazione sottostante | Usare l’esigibile e il detraibile registrati; verificare i casi in cui lo split partecipa alla liquidazione del cessionario |
| Differita e per cassa | Imponibile al periodo pertinente, non ripetuto a pagamento | Seguire esigibilità/detrazione e gli eventi di riconoscimento attualmente registrati |
| Note e rettifiche | TD04/TD08 in diminuzione nel dettaglio; altri movimenti conservano il segno | Raccordo con la liquidazione esistente, evidenziando rettifiche che possono appartenere a righi diversi |
| Storico DATEV e codici personalizzati | Conservare la precedenza DATEV e separare registrato/incluso/escluso/da classificare. Nessuna mappatura presunta | Nessuna rettifica automatica ai dati storici |

Il nuovo raccordo distingue: **imponibile registrato = incluso + escluso + da classificare**. Le integrazioni non abbinabili e i codici irrisolti bloccano la validazione interna. Il prospetto non è trasmissibile. I criteri sono espliciti per azienda, esercizio, codice e lato del registro. Se uno stesso codice è usato per casistiche con criteri incompatibili sullo stesso lato, non classificarlo in blocco: segnalarlo al commercialista. Non inferire da descrizione, aliquota o Natura XML. Le decisioni vengono incorporate nel raccordo quando lo si genera; un cambio di classificazione non riscrive gli snapshot esistenti.

## Collaudo contabile indipendente

Fixture sintetica MariaDB in `tests/fiscal_prints.php`, senza credenziali applicative. Tre acquisti da 1.000,00 con IVA 220,00 ciascuno: aliquota comune, detraibilità 100/40/0%; imponibile 3.000,00, IVA 660,00, detratta 308,00, indetraibile 352,00. Una nota da 100,00 riduce base e detrazione di 100,00 e 22,00. Altri acquisti rilevanti: esenti 201,00, non imponibile 300,00, intra-UE 400,00, reverse 100,00, differita 80,00. Sono registrati a parte art. 15 di 50,00 e articolo non ancora classificato da 0,01. Vendite effettive 2.000,00 + 100,00 split; integrazioni tecniche 500,00. Movimento DOCUMENT duplicato da DATEV: 2.000,00 non sommati di nuovo.

| Controllo gennaio | Prima | Atteso dopo | Ottenuto |
|---|---:|---:|---:|
| VP2 | 2.600,00 | 2.100,00 | 2.100,00 |
| VP3 prima della classificazione del centesimo | 4.031,01 | 3.981,00 (incompleto) | 3.981,00 |
| VP4 | 550,00 | 550,00 | 550,00 |
| VP5 | 396,00 | 396,00 | 396,00 |
| VP3 dopo classificazione del centesimo | 4.031,01 | 3.981,01 | 3.981,01 |

Il fixture verifica anche separazione dello stesso articolo con percentuali diverse e di due articoli con la stessa Natura, arrotondamento approvato di 0,02 nel mese successivo (VP4 trimestre 550,02), blocco per codice ignoto, periodicità mensile e trimestrale, isolamento aziendale, fonte storica DATEV, PDF, liquidazione già definitiva e preservazione del prospetto bloccato. Rimane il collaudo con estratti reali autorizzati su più articoli nella stessa fattura, bollette doganali, eventi effettivi per cassa, reverse/split e rettifiche complesse; gli importi dei regimi speciali non sono certificati da questo fixture. Si raccomanda di ripetere il confronto tra schermo e PDF/XLSX/CSV per il campione reale.

## Componenti, aggiornamento e ritorno

- Raccordo: `VatComplianceService`, `LipeArticleSummary`, `ComplianceController`, viste di compliance e `TabularExportService`.
- Registri e stampe: `VatRegisterSummary`, `AccountingController`, vista di registro, `OfficialPrintService`.
- Migrazione additiva e rieseguibile `039_lipe_article_classification.sql`: crea solo la tabella di mapping. Non aggiorna anagrafiche, movimenti, liquidazioni, XML o rilascio SdI.
- Dopo approvazione tecnica e fiscale: backup; applicare il commit e `php bin/luna migrate` prima di riaprire l’applicazione. In **Adempimenti → IVA → Classificazione articoli per LIPE** configurare i codici del periodo con il commercialista, poi rigenerare soltanto la bozza, verificare VP2–VP5 e confrontare gli export. Non rigenerare o forzare prospetti definitivi/esportati.
- Rollback: ripristinare il rilascio applicativo precedente e lasciare la tabella additiva intatta, con le classificazioni già raccolte. Archiviare gli export nuovi prima del rollback. Per recuperare una precedente bozza sovrascritta da una rigenerazione esplicita, usare una copia del backup e un ripristino selettivo concordato: non ripristinare indiscriminatamente il database di produzione.
