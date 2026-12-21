# B4 · Consolidamento tecnico contabile e fiscale

Base B3: 44838b1. Versione 6.10.0-php. Nessuna migrazione, ricalcolo storico, cambio di criteri IVA o modifica al gateway SdI.

- **Libro giornale:** lo snapshot comprende gli identificativi delle scritture. Prima di chiudere, Luna confronta righe e progressivi correnti, incluso il riporto, e blocca solo gli ID effettivamente rappresentati. Le stampe precedenti senza gli ID aggiuntivi usano il confronto delle righe, senza riscrivere il file storico. Nuove bozze e scritture senza righe stampabili sono segnalate.
- **Evidenze:** PDF ufficiali e JSON dei fascicoli sono letti dall’archivio privato dell’azienda e verificati prima di essere consegnati. Il PDF nel fascicolo ZIP è costituito dagli stessi byte verificati, senza riaprire l’originale. Il file incompleto non è pubblicato come stampa generata.
- **IVA:** rigenerazione e cambio di stato dell’annuale non sovrascrivono un prospetto bloccato o esportato. La transizione usa lo stesso snapshot che è stato verificato, anche per la LIPE. Non cambiano formule, classificazioni, date o precedenze tra fonti.
- **Riconciliazione:** lettura corrente dei collegamenti dopo aver acquisito i lock sul movimento e sul pagamento. Gli importi eccedenti non vengono salvati; in caso di conflitto sullo snapshot Luna chiede di ricaricare. Il disabbinamento non è uno storno del pagamento.

Riproduzione: tests/lab/run-b4-fiscal.ps1 crea un MariaDB effimero su loopback, rifiuta porte già occupate e mette i PDF/ZIP sintetici nella directory temporanea. **615 asserzioni** superate: fonti IVA miste, quadrature per articolo, bilanci, cespiti, due connessioni per la riconciliazione, giornale modificato e riporto, rifiuto di file corrotti e immutabilità dell’annuale. Passati anche i **14.264 controlli generali**, la suite MariaDB/HTTP di regressione (DATEV, ACL, ripristino, B2, L29) e la validazione delle due release del catalogo.

[Guida operativa](B4_GUIDA_PRATICA.md) · [Schede per Elian](B4_CASI_ELIAN.md) · [Registro](MACRO_UPDATE_REGISTRO.md).

Restano aperte le decisioni E01–E11, la prova su Linux/Plesk e le prestazioni/finestre di lock su volumi reali. Lo scope locale non dimostra l’assenza di tutti i conflitti concorrenti tra flussi esterni: nessuna prova di produzione o di conservazione fiscale. Le note utente incluse sono candidate all’approvazione Zen, non un’autorizzazione alla distribuzione.
