# B6.3 · Checklist per il successivo aggiornamento clienti

Nessun profilo è autorizzato alla produzione. Una coorte mista deve soddisfare l’unione dei gate pertinenti.

## Condizioni comuni

- [ ] Autorizzazione B7 separata per coorte, referente e finestra concordata. Annotare release di partenza, schema, moduli, ruoli e integrazioni; verificare il candidato con SHA-256 e tenere disponibile il pacchetto stabile.
- [ ] Verificare PHP CLI e FPM, estensioni, spazio, storage, sessioni e permessi effettivi per quella installazione. Confermare che i soli moduli e privilegi attesi restino attivi. Per installazioni multi-azienda, usare due profili e controllare anche l'accesso diretto a dati e allegati di un'altra azienda.
- [ ] Concordare condizioni di arresto, RTO/RPO e responsabilità. Congelare scritture e processi, acquisire DB e storage coerenti e verificare su copia separata il ripristino; includere il delta delle operazioni successive all'aggiornamento. Non sovrascrivere dati correnti con un backup precedente senza gestire il delta. Seguire la [procedura di aggiornamento, arresto e ripristino](B6_AGGIORNAMENTO_ARRESTO_RIPRISTINO.md).
- [ ] Eseguire le sole [migrazioni attese](B6_GUIDA_COLLAUDO.md) per la versione di partenza. Prima della riapertura, verificare identità, storico, progressivi, allegati, login e flusso principale della coorte; annotare esito e decisione. Registrare «non applicabile» con motivazione, non come prova superata.

## Condizioni specifiche per profilo

| Profilo | Blocco | Evidenza da ottenere |
|---|---|---|
| **Contabilità con fonti IVA native e DATEV parziali** | **L24/E01 è un blocco**: I14 riproduce 11 di IVA esclusa oltre i 22 DATEV. Il criterio condizionato di base 150 e IVA 33 non basta a identificare D1/D2 in esercizio. | Evidenza di completezza e chiave di riconciliazione, test senza duplicati/omissioni e validazione specialistica per periodo/registro. Niente eccezioni silenziose. |
| **Contabilità con regimi, ritenute, cespiti non solari o chiusure particolari** | E02–E10 e L02–L07/L16/L25, dove applicabili. Un test di quadratura o una stampa coerente non sono validazione fiscale. | Attesi firmati sui profili usati, campione dichiarato, evidenze di conservazione gestite separatamente. |
| **Logistica, commesse o valorizzazione collegata alla contabilità** | L08/E11 se la coorte dipende da raccordi di valore o da automatismi contabili non approvati. | Quadratura quantitativa e criterio di valorizzazione convalidato, nessuna nuova scrittura implicita. |
| **Veicoli e Noleggio, con o senza OCR** | L42/L43: il collaudo funzionale sintetico su Plesk non sostituisce il controllo di allegati, occupazioni e contratti della coorte. | Verificare upload/download, fuso applicativo e DB, ripristino e alternativa manuale. Lasciare OCR disattivato finché non sono verificati Tesseract/Poppler, lingua, revisione, isolamento, limiti e pulizia dei temporanei. |
| **SdI, incassi bancari o import automatici** | L05/L14/L21: esiti in transito, mTLS/DNS/FPM, recupero e assenza di doppio posting/ACK non provati sul profilo. | Smoke su Plesk isolato con stub, poi piano autorizzato con controllo di identità, scadenze, ricezione e watermark, senza toccare il gateway. |
| **E-commerce, posta, cron esterni e dipendenze condivise** | L14/L19/L20/L21/L27: egress/MTA e worker esterni non verificati sulla demo. Il replay locale non prova una garanzia del provider. | Lasciare i processi spenti fino a inventario verificato, prova con simulatori isolati, riconciliazione coda/arretrati e via libera per canale. Nessuna riattivazione implicita dopo l'upgrade. |

Se un profilo non usa un flusso, indicarlo esplicitamente con evidenza, anziché dichiararlo verificato.
