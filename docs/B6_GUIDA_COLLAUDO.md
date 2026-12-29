# B6.3 · Collaudo del candidato completo

Usare una sottoscrizione Linux/Plesk di laboratorio con database, storage, sessione e configurazione distinti. Applicare prima i blocchi di rete e recapito MTA, lasciare spenti i cron e puntare la radice web alla sola directory public. Seguire la [guida al laboratorio](COLLAUDO_MACRO_PLESK.md). Non copiare token, certificati o dati reali.

Su una demo già installata, fermarsi al preflight in sola lettura finché Ops non può confermare per quella sottoscrizione: database e account confinati allo schema sintetico, storage e sessioni FPM distinti, radice web su `public`, accesso limitato ai collaudatori, cron/worker fermi, blocco egress e blocco del recapito SMTP/MTA. Verificare che non siano configurate credenziali di posta reale; per il collaudo delle code usare soltanto un simulatore isolato. Se la shell è confinata e non espone PHP o i cron, acquisire la versione CLI/FPM e lo stato delle attività dalla sola sottoscrizione in Plesk, senza chiedere accesso amministrativo al server. Un nome di schema o di cookie dedicato non prova da solo l’isolamento.

Su autorizzazione esplicita, il sottoinsieme funzionale sincrono può essere svolto senza il gate rete/MTA completo: usare account QA applicativi già predisposti, dati sintetici con prefisso `B63-QA-` e soltanto percorsi verificati che non accodano lavori, non inviano e non interrogano fornitori esterni. Per Anagrafiche inserire i dati a mano, senza lookup IVA; per Vendite fermarsi a una bozza da conversione; per Importazioni usare **Da file → Carica e analizza** con un CSV sintetico, mai «Ricevi nuove fatture»; per Veicoli verificare allegati e agenda senza processi OCR o promemoria esterni; per Contabilità limitarsi a consultazione, quadratura ed export senza registrare chiusure definitive. Non eseguire prove distruttive sulla demo né usare account o sessioni altrui per aggirare il login.

1. Verificare lo SHA-256 dello ZIP ed estrarlo in una directory distinta. Preservare la baseline. A installazione nuova inizializzare chiave e storage secondo la guida; in upgrade conservare chiave, identità, storage e schema della **copia**.
2. Controllare il database di destinazione e lanciare il migratore con il PHP del sito, come utente della sottoscrizione:

   ```bash
   /opt/plesk/php/8.4/bin/php bin/luna migrate
   ```

   Dal tag stabile `8123ee2` si applicano 040–043; da B6 `e5dee69` e B6.1 `45427d1` si applicano 042 e 043; da 6.12.0 `5d4c5c6` solo 043. Su schema nuovo si applicano tutte le 43 migrazioni. Ripetendo il comando non si devono applicare nuove migrazioni. Non eseguire file SQL singoli.
3. Eseguire i controlli seguenti con profili distinti. Partire da due aziende sintetiche e due sessioni browser separate (titolare e sola lettura). Annotare release, runtime, moduli, dataset, atteso, ottenuto e durata, senza dati o credenziali reali. Su una demo già al candidato, verificare prima lo stato delle migrazioni: le prove distruttive di installazione, upgrade e ripristino vanno eseguite su copie distinte, non sovrascrivendo la demo.

| Area | Percorso e prova minima |
|---|---|
| Anagrafiche e isolamento | **Anagrafiche → Clienti → Verifica duplicati**: due schede coincidenti, una inattiva; altra azienda esclusa. Sola lettura non deve mostrare l’azione di modifica. Disattivare il modulo sulla copia e verificare anche la rotta diretta. |
| Vendite/acquisti | **Vendite → Ordini clienti** e **Acquisti → Ordini fornitori → Conversione guidata**: anteprima parziale, annulla, conferma e ripeti. Una bozza, nessuna emissione, progressivo e residui coerenti. Da **Fatture attive → Esporta risultati** confrontare elenco, filtri e CSV/PDF/XLSX. |
| Importazioni e storico | **Importazioni → Da file → Carica e analizza**: prima anteprima, poi conferma solo del lotto sintetico. Ripetere il ciclo DATEV, verificare gli originali, isolamento e rollback selettivo. SdI solo con stub autorizzato. |
| Contabilità | **Contabilità → Prima nota / Mastrini / Adempimenti e chiusure** e **Centro professionale → Stampe numerate e validate**: giornale da rigenerare, quadrature, protezione del prospetto bloccato e fascicoli. Il profilo IVA misto DATEV non è candidabile finché L24 non è risolta per quel profilo. |
| Code | **Canali e-commerce**: due consegne identiche e un aggiornamento distinto da simulatore. Controllare coda prima/dopo cron, ritardi e stati terminali; niente invio o polling reale. Lo stesso vale per il simulatore SMTP. |
| Veicoli/Noleggio | Dalla [guida Veicoli](B62_GUIDA_VEICOLI.md) provare rinnovo, storico, allegato, contratto legacy, consegna/riconsegna, conflitti (anche con un rientro in ritardo) e bozza non duplicata. Ripetere Noleggio con Veicoli spento. Provare due sessioni e configurazioni PHP/DB con fuso orario distinto. |
| OCR facoltativo | Eseguire il [campione riproducibile](../tests/lab/fleet-ocr-input.php) sul worker isolato con Tesseract e Poppler, poi confrontare documenti rappresentativi: campi corretti, mancanti ed errati, proposta non applicata senza revisione. Rilevare limiti e temporanei; ripetere con OCR disattivato. |
| Tastiera e dispositivi | **Menu → Trova nel menu** e **Aiuto → Novità di Luna**: Tab, Invio, Esc, ripristino focus, conferma tra schede, archivio senza JavaScript, tablet e mobile. Provare anche zoom 200% e lettore di schermo prima del giudizio di adozione. |
| Ripristino | Creare una bozza e aggiungere un file sulla copia; congelare SQL e storage, ripristinarli in isolamento e confrontare le tre evidenze. La copia senza il file deve essere rifiutata. Vedi [procedura di aggiornamento e arresto](B6_AGGIORNAMENTO_ARRESTO_RIPRISTINO.md). |

I risultati Windows/MariaDB non sostituiscono il collaudo Linux/Plesk. Sulla demo si eseguono soltanto i flussi sincroni autorizzati; prove su code, worker, OCR e servizi di simulazione richiedono l’isolamento pertinente. Aggiornamento da altri checkpoint e ripristino si provano su copie separate. Nessun mandato B7.

## Note di rilascio 6.13.0 · Novità e percorsi

| Novità | Dove provarla |
|---|---|
| Veicoli separato da Noleggio, con parco, scadenze, manutenzioni e agenda in comune. Contratti storici preservati; documenti e verbali accessibili dalla scheda. | **Moduli aziendali → Veicoli / Noleggio**, poi [parco, agenda e contratti](B62_GUIDA_VEICOLI.md). L’OCR locale è facoltativo e richiede revisione; l’inserimento manuale resta disponibile. |
| Navigazione, filtri ed export più coerenti; archivio delle novità. Anagrafiche e Noleggio storico non mostrano comandi di modifica a chi è in sola lettura. | **Aiuto → Novità di Luna**, **Anagrafiche → Clienti → Esporta risultati**, **Noleggio e assistenza**. [Guida a navigazione e accessibilità](B3_GUIDA_PRATICA.md). |
| Ricerca dei duplicati e conversione guidata degli ordini: controllare il risultato prima di salvare una bozza. | **Anagrafiche → Clienti → Verifica duplicati** e **Vendite → Ordini clienti → Conversione guidata**. [Guida operativa B5](B5_GUIDA_PRATICA.md). |
| Maggiore tracciabilità e protezione nella contabilità. Le fonti IVA miste non riconciliate non possono passare a definitivo nei profili interessati. | [Percorsi contabili B4](B4_GUIDA_PRATICA.md) e [condizioni E01–E11](B61_DECISIONI_ELIAN.md); le prove tecniche non costituiscono validazione fiscale. |
| Moduli amministrabili localmente, senza licensing commerciale né limiti commerciali su utenti e aziende. | **Moduli aziendali** e **Azienda e utenti**. Ruoli, isolamento, identità dell’installazione e storico restano in vigore. |

Correzioni chiuse nel collaudo: in **Anagrafiche → Clienti/Fornitori** lasciare vuoti i giorni di pagamento usa il valore predefinito già previsto (30 giorni); lo zero esplicito resta zero. Un fornitore senza ritenuta attiva si salva anche senza compilare i relativi campi. Nella creazione di una bozza fattura, una riga senza articolo IVA mostra un messaggio di validazione e non crea un documento: scegliere l’articolo e riprovare. Nessuna nuova migrazione per queste correzioni.
