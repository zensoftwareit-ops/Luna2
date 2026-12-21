# Luna2 B5 · Controllo anagrafiche e conversioni

Per una prova, usa una copia isolata della demo B4 con database e storage separati. Segui la [guida Linux/Plesk](COLLAUDO_MACRO_PLESK.md) per snapshot, runtime ed egress. Estrai lo ZIP B5 in una directory distinta; conserva configurazione e dati della **copia**, senza collegarla a SdI live, posta o marketplace.

Da B4 serve eseguire il comando ordinario di migrazione nel solo ambiente di collaudo:

```bash
/opt/plesk/php/8.4/bin/php bin/luna migrate
```

Il risultato atteso è solo **041_document_conversion_requests.sql**; al secondo passaggio zero nuove migrazioni. Non serve un nuovo cron. Con i permessi del modulo, trovi le note anche in **Aiuto → Novità di Luna**.

### Verificare le anagrafiche

1. Apri **Anagrafiche → Clienti → Verifica duplicati**. Per i fornitori usa **Anagrafiche → Fornitori → Verifica duplicati**.
2. Nella demo crea due schede sintetiche con lo stesso identificativo, anche con spazi o trattini diversi. Mantienine una inattiva. Scegli **Partita IVA** o **Codice fiscale**, quindi **Verifica**: le due schede devono comparire nello stesso gruppo. Il **Paese** è esposto per il controllo, non dedotto dal numero. Schede omonime con identificativi diversi o assenti non sono considerate coincidenti.
3. Confronta codice, denominazione e stato. **Apri scheda** è disponibile solo a chi ha diritto di modifica; il report non unisce né disattiva record, non cambia documenti collegati e non dichiara valido un identificativo.

### Convertire quantità parziali

1. Apri **Vendite → Ordini clienti → un ordine sintetico** con 10 unità. In **Conversione guidata** scegli **Fattura**, data e 4 unità; usa zero per escludere una riga. Premi **Rivedi conversione**.
2. Verifica origine, destinazione e quantità. Con **Annulla** non vengono creati documenti né consumati numeri. Con **Conferma e crea bozza** viene creata la bozza da 4 e il documento sorgente conserva 6 unità residue. La **Catena documentale** consente di riaprire il collegamento se il tuo profilo può consultarlo.
3. Ripeti la stessa conferma: Luna riapre la bozza già creata. Se in un’altra scheda avevi aperto una diversa anteprima sullo stesso sorgente, questa va rigenerata dopo la prima conversione. Le anteprime valgono nella sessione corrente per un massimo di 20 minuti; Luna mantiene al massimo le ultime otto.
4. Ripeti in **Acquisti → Ordini fornitori → Conversione guidata**, scegliendo **Fattura passiva**. La conversione non emette, non contabilizza, non scarica stock e non trasmette allo SdI.

Per sospendere separatamente le nuove funzioni, imposta nella configurazione dell’istanza locale rispettivamente **LUNA_B5_PARTY_REVIEW=false** o **LUNA_B5_CONVERSION_PREVIEW=false**. Se manca la 041, Luna mantiene la conversione precedente, senza offrire anteprime che non potrebbe registrare.

Per un rollback del solo codice conserva database, storage e tabella delle richieste. Le bozze create nel frattempo non vanno cancellate o perdute per ripristinare il codice: usa il [runbook di ripristino](RIPRISTINO_COMPLETO.md) se serve un recupero dati. Le anteprime B5 non sono confermabili col codice B4.
