# B1 · Verifica del ripristino con operazioni successive

Non usare **Azzera i dati Luna2** e non ripristinare un dump precedente sopra un database già modificato. La procedura B1 lavora su copie **isolate**, non modifica i dati verificati, non riapre il servizio e non valuta da sola la compatibilità dello schema con un eseguibile precedente.

## Tre copie, non due

| Fase | Significato |
|---|---|
| `before-update` | Checkpoint verificato prima dell’aggiornamento. Serve a evidenziare quale perimetro è cambiato, non è il risultato atteso del ripristino. |
| `frozen-reference` | Riferimento finale autentico: database **e storage** congelati dopo le operazioni da salvaguardare. Prima di acquisirlo, fermare ogni processo che può scrivere e conservare separatamente il watermark di richieste/code esterne da riconciliare. |
| `restored-candidate` | Risultato ricostruito in isolamento. Deve coincidere con il riferimento finale, oppure l’esito è bloccante. Non si autorizza un ripristino con differenze non risolte. |

`bin/recovery compare PRIMA.json RIFERIMENTO_FERMO.json CANDIDATO.json` legge soltanto file. Codice di uscita **0** = impronte uguali alla copia finale; **1** = dati, schema o file differenti; **2** = input/cattura non validi o non confrontabili. `capture-lab` è limitato a schemi di test su loopback MariaDB/porta 33329 e controlla che il processo DB e lo storage appartengano al laboratorio creato dal runner. Nessun ambiente applicativo, gateway, provider o destinazione esterna viene avviato da questo comando.

Il confronto include identità dell’installazione, definizione delle tabelle, contatori incorporati nel DDL, righe intere in ordine di chiave primaria e contenuto dei file. Non basta confrontare conteggi, totali o nomi. Oggetti schema non supportati ma visibili, tabella non InnoDB, chiave primaria assente o copia incompleta bloccano la cattura. L’inventario dei file include directory vuote e file nascosti; non segue symlink. Non pubblicare checkpoint e impronte: sono evidenze tecniche riservate. Acquisizione su engine/versione e visibilità equivalenti, senza mutazioni o correzioni concorrenti; una parità di impronte non dimostra che il riferimento fosse completo, che avesse tutti i permessi di lettura o che una risorsa esterna sia stata inclusa. Conservare checkpoint e manifest sotto controllo accessi e verificare a parte eventuali archivi esterni.

## Procedura consentita qui e limite operativo

1. **Backup pre-update**: conservare insieme dump, versione e storage verificato. Non sovrascrivere il checkpoint originario.
2. **Operazioni successive**: prima di un ripristino creare un riferimento finale congelato. Se questo manca o si è perduto il delta, **fermarsi**. Non marcare il vecchio dump come riferimento finale per aggirare il controllo.
3. **Ricostruzione**: su una copia isolata ripristinare il backup finale oppure applicare un replay verificabile del delta al backup precedente, conservando identità, progressivi, partite, file, notifiche e audit. Il tool confronta ma non ricostruisce il delta e non rispedisce documenti, email o notifiche. Non effettua restore o promozione.
4. **Verifica**: confrontare tutti e tre i checkpoint. Controllare anche eventi esterni in transito, IAM, secrets e configurazioni, RTO/RPO e capacità. Se il ripristino finale è esatto ma il vecchio codice non legge lo schema, valutare correzione in avanti o rollback del solo codice **dopo** test di compatibilità; non usare un vecchio schema per eliminare il delta.
5. **Promozione eventuale**: fuori da B1 e soggetta a mandato esplicito, con trasferimento dal clone immutato, controlli al cutover e possibilità di tornare indietro. `MATCH_FROZEN_REFERENCE` è un esito tecnico su quella coppia SQL/file, **non** un via libera operativo.

Il runner `tests/lab/run-b1-regression.ps1` usa dump e ripristini reali MariaDB su DB usa-e-getta. Dimostra il rifiuto della copia precedente dopo documento, pagamento, progressivo, notifica e allegato; rifiuta il ripristino SQL senza file e la modifica dell'importo con lo stesso numero di righe; accetta la copia finale esatta. Dimostra inoltre che l’azzeramento distruttivo non cancella `migration_steps` e si ferma prima dei DML su schemi con tabelle non riconosciute. Non prova rete SdI, tempi/volume delle installazioni, PITR/binlog o recupero di un riferimento finale distrutto.
