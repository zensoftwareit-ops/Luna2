# B5 · Perimetro selezionato e prove

Baseline a28436e, versione 6.11.0-php. L’ambito è limitato a due evoluzioni indipendenti dai criteri ancora da approvare.

- **O05 — Controllo delle anagrafiche in sola lettura.** Confronto esatto nel singolo archivio dell’azienda, loro partita IVA o codice fiscale separatamente. Ignora maiuscole, spazi, punti e trattini; il Paese è mostrato per la verifica, non usato per inferire identità. Include record inattivi, non propone un’anagrafica prevalente e non scrive associazioni. Risposta paginata (20 gruppi e al massimo 20 schede per gruppo; limite di 500 pagine), nessun identificativo nell’URL, nessuna telemetria esterna. Il report è un indizio, non una deduplicazione.
- **O12 — Anteprima e conferma della conversione esistente.** Le quantità devono essere rappresentate tutte: zero esclude una riga. Piano condiviso tra anteprima e conferma con regole, numerazione e arrotondamenti invariati; niente posting, emissione o movimenti di stock. La sessione conserva per un tempo limitato il piano revisionato. La transazione conferma allo stesso tempo bozza, righe, progressivi e ricevuta di idempotenza; il lock sul sorgente serializza le richieste. Un piano superato deve essere ripetuto e la stessa conferma non consuma un altro numero. La 041 è additiva e non ricostruisce ricevute storiche. I due interruttori locali non disabilitano i moduli esistenti.

Confermati come fuori perimetro: fusioni irreversibili e associazioni anagrafiche automatiche (O05 residuo), O06 e O07 per resi/valorizzazioni/SAL, O08 per nuovi contratti o scope API, ricorrenze e prenotazioni automatiche (O12 residuo). Non cambia il gateway SdI né la contabilizzazione. Restano da verificare Linux/Plesk, prestazioni con archivi voluminosi e procedure di adozione nelle aziende.

## Evidenze

Il runner MariaDB/HTTP tests/lab/run-b1-regression.ps1 esegue tests/lab/b5-http-cases.php: isolamento azienda e archivio, nessuna mutazione nel report, ruolo sola lettura, disabilitazioni, CSRF, sorgente corretta, righe sconosciute/omesse, anteprima senza scritture, accettazione vendita/acquisto, replay, piano superato, errore tardivo con rollback e retry, e fallback senza 041. Passati anche 14.422 controlli generali, 615 asserzioni della suite fiscale e le regressioni DATEV e B1–B4, senza promuovere gli esiti sintetici a esiti fiscali.

## Indicazioni preliminari di Elian recepite come vincoli

| Caso | Atteso preliminare / limite conservato |
|---|---|
| E01 | D1 duplicato, D2 distinto: 150 e 33 condizionati all’identificazione; nessuna modifica della precedenza senza prova della completezza. |
| E02 | Quattro date distinte; nessuna nuova anticipazione automatica della detrazione rispetto alla ricezione. |
| E03 | Residui 122 → 72 → 0; casi non attribuibili da verificare. |
| E04 | Distinzione fornitore/Erario; parziali da validare. |
| E05 | Fixture 88/132, rettifiche separate e tracciabili. |
| E06 | Niente duplicazioni d’integrazione; profilo da definire prima di cambiare calcoli. |
| E07 | Nessun nuovo automatismo per regimi speciali non verificati. |
| E08 | Separare esercizio e periodo fiscale nel disegno futuro; quota e regole da validare. |
| E09 | Tracciabilità di assestamenti, riaperture e sezionali. |
| E10 | Evidenze protette, senza attestazione di conservazione. |
| E11 | La quantità finale è 7 nello scenario discusso; nessuna scrittura o valorizzazione automatica nuova. |

[Guida pratica](B5_GUIDA_PRATICA.md) · [Schede E01–E11](B4_CASI_ELIAN.md) · [Registro cumulativo](MACRO_UPDATE_REGISTRO.md).
