# Importazione di nuovi POI da CSV

Dal backend si possono aggiungere POI in blocco caricando un file CSV.
File di esempio con tutte le colonne: [`esempio-import-poi.csv`](esempio-import-poi.csv). Si scarica anche dal backend, con il pulsante "Scarica il file di esempio".

Regole principali:

- **L'importazione aggiunge e basta.** Un POI già presente non viene mai modificato né sovrascritto: la riga corrispondente viene saltata e segnalata come duplicato.
- **Ogni importazione viene registrata** insieme al file originale e si può **annullare con un rollback**, che elimina definitivamente i POI creati da quell'importazione.
- Dopo il rollback lo stesso file, o una sua versione corretta, si può **reimportare**.

## Chi può importare

Serve il permesso **LiveMuseum → "Importazione POI da CSV"** (`quivi.poi.imports`). Il permesso copre l'importazione, il rollback e la reimportazione.

| Utente | Ha il permesso |
|---|---|
| Superuser | sempre |
| Ruolo Developer | di default |
| Altri ruoli e singoli utenti | solo se il permesso viene spuntato in *Impostazioni → Amministratori* |

Chi non ha il permesso non vede il menu "Importazioni CSV", il pulsante "Importa CSV" né il filtro "Importazione" nella lista dei POI.

## Procedura

1. **Prepara il file.** Parti dal file di esempio: la prima riga contiene i nomi delle colonne, ogni riga successiva è un nuovo POI. Le colonne che non servono si possono eliminare: è obbligatoria solo `title`. Le righe d'esempio, con titolo "[ESEMPIO] …", vanno cancellate.
2. **Salva come CSV.** In Excel scegli *File → Salva con nome → "CSV UTF-8 (delimitato da virgole)"*. Va bene anche il formato *"CSV (delimitato dal separatore di elenco)"*.
3. **Carica il file.** Vai in *LiveMuseum → Importazioni CSV → Nuova importazione*, oppure usa il pulsante **Importa CSV** nella lista dei POI.
   - Seleziona il file.
   - Indica la **fonte dei dati**, per esempio "Regione Lombardia – Musei 2026". Viene salvata in ogni POI creato.
   - Lascia il separatore su *Rilevamento automatico* e, se vuoi, aggiungi una nota.
4. **Avvia l'importazione.** Non chiudere la pagina finché non compare il riepilogo: servono circa 7 secondi ogni 20.000 righe.
5. **Controlla il riepilogo.** Mostra:
   - righe lette, POI creati, duplicati saltati, righe con errori, avvisi;
   - le colonne del file non riconosciute, che sono state ignorate;
   - l'elenco delle segnalazioni, con il numero di riga del file, scaricabile in CSV;
   - il pulsante **Vedi i POI importati**, che apre la lista dei POI filtrata su questa importazione.
6. **Correggi gli errori.** Correggi le righe segnalate nel file e ricaricalo **intero** come nuova importazione: le righe già importate risultano duplicati e vengono saltate, quindi vengono aggiunte solo quelle corrette.
7. **Se il dataset era sbagliato,** fai il **rollback** (vedi sotto), correggi il file e reimportalo.

## Formato del file

- **Intestazioni:** la prima riga contiene i nomi delle colonne. Non conta maiuscole/minuscole, accenti, spazi o trattini, quindi `Città`, `citta` e `CITTA` sono equivalenti. Ogni colonna accetta anche i nomi alternativi indicati nella tabella.
- **Separatore:** punto e virgola, virgola o tabulazione. Viene rilevato automaticamente dalla prima riga.
- **Codifica:** UTF-8, con o senza BOM, oppure Windows-1252, che è quella di Excel. Viene rilevata automaticamente.
- **Virgolette:** un testo che contiene il separatore, delle virgolette o un "a capo" va racchiuso tra virgolette doppie (`"…"`). Le virgolette interne si scrivono raddoppiate (`""`). Excel lo fa da solo.
- **Celle vuote** = valore non presente. Le righe completamente vuote vengono ignorate.
- **Dimensione massima:** 50 MB, circa 150.000 righe. Per file più grandi, dividili in più importazioni.

### Colonne

| Colonna | Nomi alternativi | Contenuto | Regole |
|---|---|---|---|
| `title` | titolo, nome, denominazione | Titolo del POI | **Obbligatoria**, max 255 caratteri |
| `category_app` | categoria, categoria_app | Categoria nell'app | Una delle categorie ammesse (sotto). Vuota = `Altro` |
| `type` | tipo, tipologia | Tipo, testo libero (es. "Museo, Galleria e/o raccolta") | Vuoto = uguale alla categoria |
| `scheda_type` | tipo_scheda, scheda | Tipo di scheda | `base`, `unlockable`, `livemuseum`, `community`. Vuoto = `base` |
| `address` | indirizzo, via | Via e numero civico | max 255 |
| `city` | citta, comune | Città | max 255. **Obbligatoria se mancano le coordinate** |
| `province` | provincia | Provincia, nome completo (es. "Milano", non "MI") | max 255 |
| `region` | regione | Regione (es. "Lombardia") | max 255 |
| `zipcode` | cap | CAP | max 45 |
| `fulladdress` | indirizzo_completo | Indirizzo completo | Vuoto = composto da via, città, provincia e regione |
| `lat` | latitudine, latitude | Latitudine in gradi decimali | Tra -90 e 90, punto o virgola (45,4642 o 45.4642) |
| `lng` | longitudine, longitude, lon | Longitudine in gradi decimali | Tra -180 e 180. Vanno indicate entrambe le coordinate o nessuna |
| `descr` | descrizione, description | Descrizione | Testo, anche su più righe |
| `phone` | telefono | Telefono | max 255 |
| `email` | e_mail, mail | Email | Indirizzo email valido |
| `website` | sito_web, sito | Sito web | Indirizzo web valido. `www.…` diventa `https://www.…` |
| `image_url` | immagine, url_immagine | URL di un'immagine | Indirizzo web valido |
| `source_url` | url_fonte, url_sorgente | Pagina della fonte del dato | Indirizzo web valido, max 512 |
| `license` | licenza | Licenza del dato (es. "CC BY 4.0") | max 255 |
| `tickets_info` | biglietti, info_biglietti | Informazioni sui biglietti | Testo |
| `booking_info` | prenotazione, info_prenotazione | Informazioni sulla prenotazione | Testo |
| `id_opendata` | identificativo, uri | Identificativo del POI nella fonte (es. URI Wikidata/BeWeb) | max 255. Se presente, serve a riconoscere i duplicati |
| `code` | codice | Codice del POI | max 255. Vuoto = ricavato dal titolo |

**Categorie ammesse.** Non conta maiuscole/minuscole:

Monumento, Museo, Sito Archeologico, Galleria, Chiesa, Palazzo, Architettura Civile, Villa, Architettura Fortificata, Infrastruttura Storica, Teatro, Giardino Storico, Archivio, Biblioteca, Sito UNESCO, Accademia, Altro.

Sono le stesse dell'app, definite in `Quivi\Poi\Classes\PoiCategories`.

Le colonne non in tabella vengono ignorate e segnalate nel riepilogo. Il loro contenuto resta comunque salvato nei dati originali del POI (`raw_data`).

## Come viene trattata ogni riga

Ogni riga ha uno di quattro esiti.

| Esito | Quando | Effetto |
|---|---|---|
| **Creato** | La riga è valida e il POI non esiste | Nuovo POI |
| **Errore** | Manca il titolo, la categoria non è ammessa, le coordinate non sono valide, mancano sia le coordinate sia la città, l'email o un URL non sono validi, un valore è troppo lungo, la riga ha più colonne dell'intestazione | Riga saltata |
| **Duplicato** | Il POI c'è già (vedi sotto) | Riga saltata: il POI esistente **non viene toccato** |
| **Avviso** | Regione o provincia scritte in un modo mai usato da altri POI (es. sigla "MI" invece di "Milano") | POI creato, ma conviene controllarlo: i filtri della lista usano il valore esatto |

Regione e provincia scritte con maiuscole diverse da quelle già presenti vengono uniformate automaticamente ("lombardia" diventa "Lombardia").

### Riconoscimento dei duplicati

Una riga è un duplicato se:

- ha un `id_opendata` già usato da un altro POI, anche se quel POI è stato eliminato; oppure
- esiste già un POI attivo con lo **stesso titolo e la stessa posizione**:
  - se la riga ha le coordinate, conta la posizione arrotondata al metro (5 decimali);
  - altrimenti conta la città.

  Il confronto ignora maiuscole, accenti e punteggiatura del titolo. È la stessa chiave (`dedupe_key`) usata dalla sincronizzazione `poi:sync`; oppure
- ripete una riga precedente dello stesso file.

Il confronto è esatto. Lo stesso luogo con un titolo scritto diversamente, o coordinate che differiscono di qualche metro, **non** viene riconosciuto come duplicato. Prima di importare dataset che si sovrappongono a quelli esistenti, controlla titoli e coordinate.

## Rollback

Dal riepilogo di un'importazione completata, **Rollback: rimuovi i POI importati** elimina **definitivamente** dal database tutti i POI creati da quell'importazione. Elimina anche le immagini scaricate in seguito per quei POI. L'importazione resta nello storico come "Annullata", con data, utente e numero di POI rimossi.

- **Modifiche perse.** Se alcuni POI sono stati modificati dopo l'importazione, la conferma lo segnala: le modifiche vanno perse insieme ai POI.
- **Rollback bloccato.** Il rollback non è possibile se ai POI dell'importazione sono collegati contenuti degli utenti dell'app:
  - commenti o recensioni;
  - bookmark;
  - foto;
  - tappe di itinerari.

  In questo caso la pagina indica quanti contenuti sono collegati. Si possono rimuovere prima quei contenuti, oppure eliminare singolarmente i POI sbagliati dalla lista dei POI. Questa eliminazione è "soft": il POI resta recuperabile.
- **Nessun residuo.** Dopo il rollback non rimane traccia dei POI, quindi le stesse righe si possono importare di nuovo senza che risultino duplicate.

## Reimportazione

- **Stesso file.** Un'importazione annullata, fallita o interrotta mostra il pulsante **Reimporta questo file**. Crea una nuova importazione con lo stesso file e le stesse opzioni; il collegamento a quella originale è indicato nel riepilogo.
- **File corretto.** Per reimportare una versione corretta del file, usa *Nuova importazione*.

## Importazione fallita o interrotta

- **Fallita.** Se il file non si può leggere, l'importazione risulta "Fallita" con il motivo e **nessun POI viene creato**. Per esempio, manca la colonna `title`, oppure il separatore scelto a mano è sbagliato: il messaggio mostra le intestazioni lette. Le righe valide vengono salvate tutte insieme alla fine, quindi un errore a metà non lascia importazioni parziali.
- **Interrotta.** Se il server si interrompe durante l'importazione, per esempio per un riavvio, l'importazione resta "In corso / interrotta" senza POI creati e si può reimportare.

## Note tecniche

- **Tabelle.** Lo storico delle importazioni è in `quivi_poi_imports`. Ogni POI creato ha:
  - `quivi_poi_pois.import_id` = id dell'importazione;
  - `source` = la fonte indicata;
  - `source_file` = `csv-import/{id}/{nome file}`;
  - `raw_data` = la riga originale del CSV, con il suo numero di riga;
  - `imported_at`.
- **File originali.** Sono salvati sul disco del server in `platform/storage/app/poi-imports/{id}/`, non sullo storage S3 degli allegati, e vanno inclusi nei backup. Le importazioni non si eliminano: lo storico resta anche dopo un rollback.
- **Codice:**
  - `Quivi\Poi\Classes\PoiCsvImporter`: lettura, validazione e inserimento. Le colonne accettate sono definite in `FIELDS`, il file di esempio in `EXAMPLE_ROWS`.
  - `Quivi\Poi\Models\PoiImport`: rollback e reimportazione.
  - `Quivi\Poi\Controllers\PoiImports`: le pagine del backend.

  Se cambiano le colonne, aggiorna questa pagina e rigenera `esempio-import-poi.csv` dal pulsante "Scarica il file di esempio".
- **Interazione con `poi:sync`.** La sincronizzazione aggiorna i POI che hanno la stessa `dedupe_key`. Se in seguito sincronizza un record che coincide con un POI importato da CSV, quel POI viene aggiornato e risulterà "modificato dopo l'importazione". Un rollback lo elimina comunque; la sincronizzazione successiva lo ricrea dalla sua fonte.
