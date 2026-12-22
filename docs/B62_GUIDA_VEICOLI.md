# Luna2 6.12.0 · Guida pratica a Veicoli

## Preparare la copia di collaudo

Usare il pacchetto completo B6.2 con `vendor/`, un database dedicato e dati sintetici. Verificare lo SHA-256 consegnato, puntare il sito di prova alla cartella `public/` del pacchetto e seguire le istruzioni della [sottoscrizione isolata](COLLAUDO_MACRO_PLESK.md). Prima di aggiornare una copia B6/B6.1, salvare database e storage insieme; mantenere chiave e identità della **copia**. Non collegare SdI, posta o marketplace reali.

Dalla radice del pacchetto, con il binario PHP scelto per l'istanza e l'utente di sottoscrizione, controllare la destinazione e lanciare `php bin/luna migrate`. Da B6/B6.1 si applica **042**, additiva; ripetendo il comando non si applica nulla. Non eseguire un downgrade SQL. Per arresto e ripristino usare [la procedura B6](B6_AGGIORNAMENTO_ARRESTO_RIPRISTINO.md): dopo l'uso del nuovo modulo anche il database contiene nuovi allegati da preservare; un backup preso prima dell'uso non basta.

Da **Moduli aziendali** abilitare **Veicoli** e, se serve, **Noleggio**. Noleggio già attivo resta accessibile senza Veicoli; nessun interruttore esistente viene modificato dalla migrazione. Veicoli non richiede Noleggio.

## Provare i flussi

1. **Veicoli → Anagrafica veicoli → Nuovo veicolo**. Crea un record con targa `AB123CD`, marca e modello sintetici e **49.800 km**. Cerca per targa e apri la scheda. Un secondo veicolo con targa equivalente non deve essere creato nella stessa azienda. Archivia e riattiva dalla scheda: lo storico rimane.
2. **Scheda → Documenti → Carica documento**. Allega un PDF, JPG o PNG sintetico. Scaricalo dalla scheda e confronta i byte con l'originale. I file sono privati, scaricati come allegati e verificati al download. Limiti: 5 MB per file, 25 documenti per veicolo. Verificare anche i limiti upload del runtime e includere i binari nel backup del DB.
3. **Scheda → Revisione OCR → Importa testo OCR**. Scegli il documento e incolla righe come `TARGA: AB123CG`, `MARCA: Esempio`, `KM: 50100`. Sono riconosciuti anche `TELAIO`, `MODELLO` e `IMMATRICOLAZIONE` (data `AAAA-MM-GG` alla conferma). Una chiave ripetuta non viene proposta. Controlla la bozza, correggi la targa in `AB123CD` e applica. Prima della conferma nulla cambia nella scheda; se la scheda cambia nel frattempo, la proposta precedente va scartata. **Nessun OCR da immagine, AI o chiamata remota è integrato in Luna2**: qui si rivede un risultato ottenuto fuori dal gestionale. L'eventuale estrazione con API Daria è un'integrazione futura, separata e opzionale.
4. **Scheda → Scadenze e manutenzioni → Pianifica attività**. Aggiungi un tagliando con data futura e soglia **50.000 km**. A **49.800** resta pianificato; aggiornando il veicolo a **50.100** passa in scadenza. Registra data ed esito dell'intervento. Ripetendo il completamento, lo storico originario non cambia. Nessun invio o scrittura contabile automatica.
5. **Scheda → Noleggio → Collega contratto**. Seleziona un contratto di prova. Targa e dati del contratto non vengono riscritti, anche se la targa differisce dall'anagrafica. Non c'è abbinamento automatico e uno stesso contratto non può essere collegato a più veicoli. Apri **Veicoli → Noleggio e ticket** e verifica i flussi legacy: contratto, lettura km, ticket/SLA, scadenze ed eventuali bozze ricorrenti. Disattiva Veicoli e ripeti il controllo sul vecchio URL `/operations/rental`.
6. Prova con un utente in sola lettura e con una seconda azienda: il primo consulta ma non modifica; la seconda non vede schede, allegati o contratti altrui. Disattivare Veicoli nega anche l'accesso diretto ai suoi documenti.

Il pacchetto non è un via libera per produzione. Restano il collaudo Linux/Plesk isolato, i controlli documentali e di capacità sul runtime e i gate contabili in [E01–E11](B61_DECISIONI_ELIAN.md).
