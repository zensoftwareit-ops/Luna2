# B6 · Blocchi effettivi per B7

Nessun profilo è autorizzato alla produzione. Una coorte mista deve soddisfare l’unione dei gate pertinenti.

| Profilo | Blocco | Evidenza da ottenere |
|---|---|---|
| **Tutti** | Mandato B7 assente; installazione reale non censita; collaudo Linux/Plesk non acquisito; dati post-update e arresto non convalidati per quella coorte (L01/L09/L10/L12/L15/L17/L22/L23/L27/L28). | Inventario sanitizzato, prove PHP CLI/FPM e policy, moduli/ruoli per profilo, benchmark/RTO-RPO concordati, restore con delta e firma del responsabile. Approvazione delle note distinta. |
| **Contabilità con fonti IVA native e DATEV parziali** | **L24/E01 è un blocco**: I14 riproduce 11 di IVA esclusa oltre i 22 DATEV. Il criterio condizionato di base 150 e IVA 33 non basta a identificare D1/D2 in esercizio. | Evidenza di completezza e chiave di riconciliazione, test senza duplicati/omissioni e validazione specialistica per periodo/registro. Niente eccezioni silenziose. |
| **Contabilità con regimi, ritenute, cespiti non solari o chiusure particolari** | E02–E10 e L02–L07/L16/L25, dove applicabili. Un test di quadratura o una stampa coerente non sono validazione fiscale. | Attesi firmati sui profili usati, campione dichiarato, evidenze di conservazione gestite separatamente. |
| **Logistica, commesse o valorizzazione collegata alla contabilità** | L08/E11 se la coorte dipende da raccordi di valore o da automatismi contabili non approvati. | Quadratura quantitativa e criterio di valorizzazione convalidato, nessuna nuova scrittura implicita. |
| **Veicoli e Noleggio, con o senza OCR** | L42/L43: l'upgrade sintetico non sostituisce il controllo di allegati, occupazioni e contratti della coorte. Con OCR attivo si aggiunge il gate sul worker Tesseract/Poppler. | Verificare su laboratorio FPM/CLI, upload/download, due fusi orari, recupero post-scritture e alternativa manuale. Se OCR richiesto, verificare lingua, risultati da documenti rappresentativi, revisione, isolamento, limiti e pulizia dei temporanei. |
| **SdI, incassi bancari o import automatici** | L05/L14/L21: esiti in transito, mTLS/DNS/FPM, recupero e assenza di doppio posting/ACK non provati sul profilo. | Smoke su Plesk isolato con stub, poi piano autorizzato con controllo di identità, scadenze, ricezione e watermark, senza toccare il gateway. |
| **E-commerce, posta, cron esterni e dipendenze condivise** | L14/L19/L20/L21: arretrati, transizioni di provider e worker con esito incerto. Il replay locale dimostrato non prova una garanzia del provider. | Inventario job e servizi condivisi, riconciliazione della coda prima della riattivazione, verifica TLS/runtime e approvazione separata per eventuali dismissioni. |

Se un profilo non usa un flusso, indicarlo esplicitamente con evidenza, anziché dichiararlo verificato.
