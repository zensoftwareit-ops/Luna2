# B6 · Aggiornamento, arresto e ripristino — procedura da approvare

**Stato: proposta operativa per B7, non autorizzazione.** In B6 si opera su sole copie sintetiche isolate. La versione stabile e il codice precedente restano separati, con dipendenze, istruzioni e checksum. La reinstallabilità non implica che si possa retrocedere lo schema.

| Fase | Responsabile e condizione per passare |
|---|---|
| Preflight per singola installazione | Ops inventaria PHP CLI/FPM e versione DB, migrazioni effettive, cron, moduli, personalizzazioni, storage, integrazioni, ruoli e profilo contabile. Concordare durata, RTO/RPO e sign-off. Controllare i [blocchi per profilo](B6_GATE_B7.md). |
| Congelamento e copia iniziale | Rendere impossibili nuove scritture da web, CLI, job e consumer; censire messaggi in transito e salvare watermark separati. Backup DB e storage coerenti, checkpoint pre-update e prova di leggibilità. Non registrare segreti nei log. |
| Aggiornamento isolato | Estrarre il candidato verificato accanto al codice corrente; preservare identità, chiave e storage del target. Verificare destinazione del migratore e diff atteso (040/041 dove mancanti); migrare una volta e verificare che la ripetizione applichi zero. Confrontare i dati prima di riattivare qualunque scrittura. |
| Arresto | Fermarsi su migrazione inattesa o incompleta, cambio di identità, perdita di dati, permessi incoerenti, origini IVA parziali non riconciliate, coda duplicata e watermark sconosciuto, backup non verificabile o superamento di un limite concordato. Conservare log sanitizzati e impedire ulteriori scritture. |
| Riattivazione | Non attivare tutti i job alla cieca: in B2 possono ripartire arretrati prima bloccati. Riabilitazione per modulo e coorte, check stato/code e autorizzazione nominativa. Nessuna coorte reale è autorizzata qui. |

## Ripristino dopo operazioni nuove

1. Congelare subito tutte le scritture e gli effetti esterni. Documentare esiti incerti e code SENDING/RUNNING; non reinviare alla cieca quando il provider potrebbe aver già accettato. Conservare separatamente watermark e ricevute esterne da riconciliare.
2. Acquisire database **e storage correnti** come frozen-reference, prima di sovrascrivere qualsiasi cosa. Se il riferimento manca, non usare il backup pre-update al suo posto: fermarsi e coinvolgere Ops/Zen.
3. Ricostruire in uno schema e in uno storage separati dal backup finale oppure da backup più delta verificabile. Applicare la [procedura B1 dei tre checkpoint](B1_RECOVERY.md). Il confronto non ricostruisce il delta e la cattura di laboratorio non è un raccoglitore di produzione.
4. Accettare solo parità di dati/schema/file con il riferimento finale, riconciliazione degli eventi esterni e prove su documenti, progressivi, partite, notifiche, code e ricevute di conversione. La parità tecnica non sostituisce la conferma del perimetro di Ops.
5. Se opportuno, provare il ritorno del **solo codice** sul clone con schema corrente, senza eliminare 040/041 e sospendendo i job. Per un rollback fino al branch stabile, verificare a parte le vecchie dipendenze e la compatibilità con i dati nuovi. In mancanza di prova valutare una correzione in avanti. Non promuovere copie senza mandato B7.
