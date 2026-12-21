# B6 · Collaudo del candidato completo

Usare una sottoscrizione Linux/Plesk di laboratorio con database, storage, sessione e configurazione distinti. Applicare prima i blocchi di rete e recapito MTA, lasciare spenti i cron e puntare la radice web alla sola directory public. Seguire la [guida al laboratorio](COLLAUDO_MACRO_PLESK.md). Non copiare token, certificati o dati reali.

1. Verificare lo SHA-256 dello ZIP ed estrarlo in una directory distinta. Preservare la baseline. A installazione nuova inizializzare chiave e storage secondo la guida; in upgrade conservare chiave, identità, storage e schema della **copia**.
2. Controllare il database di destinazione e lanciare il migratore con il PHP del sito, come utente della sottoscrizione:

   ```bash
   /opt/plesk/php/8.4/bin/php bin/luna migrate
   ```

   Da B5 non vi sono nuove migrazioni; da B4 si applica 041, dal tag stabile 040 e 041. Ripetendo il comando non si devono applicare nuove migrazioni. Non eseguire file SQL singoli.
3. Eseguire i controlli seguenti con profili distinti. Annotare release, runtime, moduli, dataset, atteso, ottenuto e durata, senza dati o credenziali reali.

| Area | Percorso e prova minima |
|---|---|
| Anagrafiche e isolamento | **Anagrafiche → Clienti → Verifica duplicati**: due schede coincidenti, una inattiva; altra azienda esclusa. Sola lettura non deve mostrare l’azione di modifica. Disattivare il modulo sulla copia e verificare anche la rotta diretta. |
| Vendite/acquisti | **Vendite → Ordini clienti** e **Acquisti → Ordini fornitori → Conversione guidata**: anteprima parziale, annulla, conferma e ripeti. Una bozza, nessuna emissione, progressivo e residui coerenti. Da **Fatture attive → Esporta risultati** confrontare elenco, filtri e CSV/PDF/XLSX. |
| Importazioni e storico | **Importazioni → Da file → Carica e analizza**: prima anteprima, poi conferma solo del lotto sintetico. Ripetere il ciclo DATEV, verificare gli originali, isolamento e rollback selettivo. SdI solo con stub autorizzato. |
| Contabilità | **Contabilità → Prima nota / Mastrini / Adempimenti e chiusure** e **Centro professionale → Stampe numerate e validate**: giornale da rigenerare, quadrature, protezione del prospetto bloccato e fascicoli. Il profilo IVA misto DATEV non è candidabile finché L24 non è risolta per quel profilo. |
| Code | **Canali e-commerce**: due consegne identiche e un aggiornamento distinto da simulatore. Controllare coda prima/dopo cron, ritardi e stati terminali; niente invio o polling reale. Lo stesso vale per il simulatore SMTP. |
| Tastiera e dispositivi | **Menu → Trova nel menu** e **Aiuto → Novità di Luna**: Tab, Invio, Esc, ripristino focus, conferma tra schede, archivio senza JavaScript, tablet e mobile. Provare anche zoom 200% e lettore di schermo prima del giudizio di adozione. |
| Ripristino | Creare una bozza e aggiungere un file sulla copia; congelare SQL e storage, ripristinarli in isolamento e confrontare le tre evidenze. La copia senza il file deve essere rifiutata. Vedi [procedura di aggiornamento e arresto](B6_AGGIORNAMENTO_ARRESTO_RIPRISTINO.md). |

Le note 6.11.1 sono candidate all’approvazione Zen. I risultati Windows/MariaDB di laboratorio non sostituiscono il collaudo Linux/Plesk.
