# Luna2 B4 · Collaudo contabile su una copia isolata

B4 usa lo schema di B3. **Da B3 non ci sono nuove migrazioni né cron da configurare.** Segui la [guida al laboratorio Linux/Plesk](COLLAUDO_MACRO_PLESK.md): duplica solo la demo sintetica, conserva un backup coerente di DB e storage, estrai lo ZIP B4 in una directory distinta e mantieni configurazione e dati della copia. Nessun servizio esterno va attivato. Per reinstallazione da zero, usa il normale comando di migrazione della guida.

| Percorso | Verifica pratica sulla demo |
|---|---|
| **Centro professionale → Stampe numerate e validate → Tipo registro: Libro giornale** | Genera e valida la stampa con un riferimento sintetico. In **Contabilità → Prima nota** registra una nuova scrittura sintetica Dare/Avere 100 nello stesso periodo, ancora aperto. Torna alla stampa precedente e premi **Blocca**: Luna deve chiedere di rigenerare, mantenere la stampa validata e non chiudere il periodo. Genera, valida e blocca una stampa aggiornata per completare la prova. |
| **Centro professionale → Stampe numerate e validate → PDF / Fascicolo ZIP** | Scarica PDF e ZIP. Nel fascicolo confronta manifest, PDF e dati dello snapshot. Il PDF nello ZIP deve coincidere con il PDF scaricato. Non interpretare il blocco, le impronte o lo ZIP come attestazione di conservazione. |
| **Contabilità → Adempimenti e chiusure → IVA → Prospetto annuale IVA** | Usa un esercizio sintetico con liquidazioni già calcolate. Genera, verifica e blocca l’annuale. Ripremi **Genera annuale**: Luna deve rifiutare senza cambiare stato, dettaglio o importi. I prospetti di raccordo non sono file telematici. |
| **Contabilità → Tesoreria e partite → Riconciliazione** | Su dati sintetici, abbina 40 a un incasso di 100. Un secondo abbinamento di 70 deve essere respinto; 60 è il residuo da usare nella prova. Premi **Annulla** sul primo collegamento: il movimento torna non abbinato e il pagamento resta registrato. |

Se un giornale non è più attuale, confronta anzitutto periodo, riporto e scritture con la stampa precedente. Non correggere importi o date solo per fare passare il blocco. Se due operatori lavorano sulla stessa riconciliazione, ricarica prima di riprovare e verifica il residuo.

Per un rollback del codice da B4 a B3, conserva DB e storage correnti e segui il [runbook di ripristino](RIPRISTINO_COMPLETO.md). Non ripristinare il dump precedente sopra scritture aggiunte nel frattempo. B3 può leggere i fascicoli B4, ma perde le nuove protezioni finché non viene reinstallato B4.

I [casi E01–E11](B4_CASI_ELIAN.md) sono il materiale per la revisione specialistica. Non vanno usati per impostare l’IVA o i conti di un’azienda reale.
