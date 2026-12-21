# Documentazione Luna2

Stato verificato sul branch `luna2-php` il **14 ottobre 2026**. Questo indice distingue le procedure operative correnti dai documenti storici o progettuali.

## Procedure operative correnti

| Documento | Quando usarlo |
|---|---|
| [GUIDA_OPERATIVA_CLIENTE.md](GUIDA_OPERATIVA_CLIENTE.md) | Manuale completo da consegnare agli utenti aziendali per l'uso quotidiano del software |
| [PLESK_DEPLOY.md](PLESK_DEPLOY.md) | Prima installazione, aggiornamento, cron, backup e rollback del codice |
| [GUIDA_ACCREDITAMENTO_CANALE_SDI.md](GUIDA_ACCREDITAMENTO_CANALE_SDI.md) | Endpoint SdI di test/produzione, certificati del canale e collegamento delle istanze Luna2 |
| [FATTURAZIONE_ELETTRONICA_GO_LIVE.md](FATTURAZIONE_ELETTRONICA_GO_LIVE.md) | Checklist sintetica per il rilascio operativo della fatturazione elettronica |
| [PROCEDURA_IMPORT_DATEV_2025_2026.md](PROCEDURA_IMPORT_DATEV_2025_2026.md) | Migrazione specifica BASIC da DATEV, file per file e con quadrature attese |
| [PROCEDURA_OPERATIVA_MENSILE.md](PROCEDURA_OPERATIVA_MENSILE.md) | Fatture XML, registri IVA e controlli contabili dei mesi successivi al cutover |
| [PARTITARI_CLIENTI_FORNITORI.md](PARTITARI_CLIENTI_FORNITORI.md) | Sottoconti analitici, associazione automatica e riconciliazione dello storico |
| [DOMINI_PERSONALIZZATI_PLESK.md](DOMINI_PERSONALIZZATI_PLESK.md) | CNAME cliente, alias Plesk, certificato e diagnostica HTTPS |
| [STAMPE_FISCALI_SETUP.md](STAMPE_FISCALI_SETUP.md) | Stampe ufficiali, numerazione, validazione e fascicolo di evidenza |
| [RIPRISTINO_COMPLETO.md](RIPRISTINO_COMPLETO.md) | Azzeramento controllato dei dati applicativi |
| [AUDIT_FUNZIONALE_DATEV_2026.md](AUDIT_FUNZIONALE_DATEV_2026.md) | Perimetro professionale, copertura rispetto a DATEV e gate obbligatorio di rilascio |
| [EMAIL_RISPOSTA_CONTABILE_2026-10-14.md](EMAIL_RISPOSTA_CONTABILE_2026-10-14.md) | Modello sintetico di risposta sulle correzioni operative |

## Riferimenti tecnici e di collaudo

- [ARCHITECTURE.md](ARCHITECTURE.md): architettura e invarianti applicativi.
- [ACCOUNTING_PARITY.md](ACCOUNTING_PARITY.md): copertura contabile e gate prima del cutover.
- [DATEV_KOINOS_MIGRATION.md](DATEV_KOINOS_MIGRATION.md): requisiti generali di una migrazione DATEV.
- [IMPORTAZIONE_ORIGINALI_KOINOS.md](IMPORTAZIONE_ORIGINALI_KOINOS.md): comportamento dell’acquisizione probatoria degli originali.
- [FUNCTIONAL_PARITY.md](FUNCTIONAL_PARITY.md): matrice generale delle funzioni.
- [ERP_PARITY_RELEASE.md](ERP_PARITY_RELEASE.md): collaudo applicativo esteso.
- [SECURITY.md](SECURITY.md): sicurezza operativa e attività prima della produzione.
- [COLLAUDO_MACRO_PLESK.md](COLLAUDO_MACRO_PLESK.md) e [B2_IMPLEMENTAZIONE.md](B2_IMPLEMENTAZIONE.md): installazione isolata dei candidati Macro e dismissione lato Luna2.
- [B3_GUIDA_PRATICA.md](B3_GUIDA_PRATICA.md), [B3_IMPLEMENTAZIONE.md](B3_IMPLEMENTAZIONE.md) e [B3_RELEASE_NOTES.md](B3_RELEASE_NOTES.md): confronto visivo, collaudo, readiness e procedura ordinaria delle note utente.
- [B4_GUIDA_PRATICA.md](B4_GUIDA_PRATICA.md), [B4_IMPLEMENTAZIONE.md](B4_IMPLEMENTAZIONE.md) e [B4_CASI_ELIAN.md](B4_CASI_ELIAN.md): prove contabili sintetiche, hardening del motore esistente e schede specialistiche aperte.
- [B5_GUIDA_PRATICA.md](B5_GUIDA_PRATICA.md) e [B5_IMPLEMENTAZIONE.md](B5_IMPLEMENTAZIONE.md): controllo anagrafiche, conversione con anteprima e prove di compatibilità.
- [B6_GUIDA_COLLAUDO.md](B6_GUIDA_COLLAUDO.md), [B6_EVIDENZE.md](B6_EVIDENZE.md) e [B6_GATE_B7.md](B6_GATE_B7.md): collaudo del candidato completo, evidenze e blocchi di adozione.
- [LICENSE_API_CONTRACT.md](LICENSE_API_CONTRACT.md) e [LICENSING_IMPLEMENTATION.md](LICENSING_IMPLEMENTATION.md): archivio del vecchio licensing, non configurazione di B2.

## Documenti progettuali

`ROADMAP_LICENZE_RUOLI_SETUP.md` e `REVISIONE_INTERFACCIA.md` descrivono decisioni e fasi di realizzazione. Non sostituiscono le procedure operative sopra elencate.

## Regola di aggiornamento

Ogni modifica che cambia menu, comandi Plesk, ordine di importazione, automatismi contabili o responsabilità dell’operatore deve aggiornare nello stesso commit almeno il documento operativo interessato. I numeri di migrazione citati nei documenti indicano l’origine della funzione: in produzione va sempre eseguito `php bin/luna migrate`, senza tentare una singola migrazione manualmente.
