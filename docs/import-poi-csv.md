# Import/Export dei POI in CSV

Dalla sezione *LiveMuseum → Import/Export* del backend si può:

| Funzione | A cosa serve | Si annulla? |
|---|---|---|
| **Aggiungere nuovi POI** | Caricare un CSV di luoghi che non ci sono ancora. I POI esistenti non vengono mai toccati | Sì, con il rollback |
| **Esportare tutti i POI** | Scaricare l'intero archivio in CSV | – |
| **Revisione massiva** | Modificare il CSV esportato e ricaricarlo: ogni riga sovrascrive il POI con quell'`id` | **No** (ma restano scaricabili i valori precedenti) |

Il formato del file è lo stesso per tutte e tre. File di esempio con tutte le colonne: [`esempio-import-poi.csv`](esempio-import-poi.csv). Si scarica anche dal backend, con il pulsante "Scarica il file di esempio".

Ogni importazione viene registrata insieme al file originale, con il suo riepilogo.

## Chi può importare ed esportare

Serve il permesso **LiveMuseum → "Import/Export POI da CSV"** (`quivi.poi.imports`). Il permesso copre esportazione, importazione, revisione massiva, rollback e reimportazione.

| Utente | Ha il permesso |
|---|---|
| Superuser | sempre |
| Ruolo Developer | di default |
| Altri ruoli e singoli utenti | solo se il permesso viene spuntato in *Impostazioni → Amministratori* |

Chi non ha il permesso non vede il menu "Import/Export", il pulsante "Importa CSV" né il filtro "Importazione" nella lista dei POI.

## Aggiungere nuovi POI

1. **Prepara il file.** Parti dal file di esempio: la prima riga contiene i nomi delle colonne, ogni riga successiva è un nuovo POI. Le colonne che non servono si possono eliminare: è obbligatoria solo `title`. Le righe d'esempio, con titolo "[ESEMPIO] …", vanno cancellate.
2. **Salva come CSV.** In Excel scegli *File → Salva con nome → "CSV UTF-8 (delimitato da virgole)"*. Va bene anche il formato *"CSV (delimitato dal separatore di elenco)"*.
3. **Carica il file.** Vai in *LiveMuseum → Import/Export → Nuova importazione*, oppure usa il pulsante **Importa CSV** nella lista dei POI.
   - Lascia il tipo su **Aggiungi nuovi POI**.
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

In questa modalità la colonna `id` deve essere vuota o assente: se è valorizzata, l'importazione si ferma senza creare nulla. Se il tuo dataset ha una colonna `id` sua, rinominala in `id_opendata` oppure toglila.

## Revisione massiva dei POI esistenti

1. **Esporta.** Vai in *LiveMuseum → Import/Export* e premi **Esporta tutti i POI**. In circa 10 secondi parte il download di uno ZIP (circa 30 MB) con un solo CSV (circa 130 MB, 156.000 righe). Estrai il CSV prima di aprirlo.
2. **Modifica il file** con Excel, LibreOffice o uno script. Puoi tenere solo le righe e le colonne che ti servono, ma la colonna `id` è obbligatoria. È bene lasciare anche `updated_at` (vedi sotto).
3. **Salva in UTF-8.** In Excel scegli *"CSV UTF-8 (delimitato da virgole)"*. Le altre codifiche vengono rifiutate, perché perderebbero alcuni caratteri dei testi.
4. **Carica il file.** *Nuova importazione* → tipo **Revisione massiva: sovrascrivi i POI con id**. Se il file supera i 50 MB, comprimilo in ZIP oppure togli le righe che non hai modificato.
5. **Controlla il riepilogo:** POI sovrascritti, POI senza differenze, POI creati, errori e avvisi.

### Cosa succede a ogni riga

| Nel file | Effetto |
|---|---|
| `id` di un POI esistente | Il POI viene **sovrascritto** con i valori della riga |
| `id` vuoto | Viene creato un **nuovo POI**, con le stesse regole dell'aggiunta |
| `id` inesistente, eliminato o ripetuto nel file | Errore, riga saltata |
| **Cella vuota** | Il campo viene **cancellato**. Fanno eccezione il titolo (errore), la categoria (diventa `Altro`), `scheda_type` (diventa `base`) e l'indirizzo completo (viene ricomposto) |
| **Colonna assente dal file** | Il campo non viene toccato |
| Riga tolta dal file | Nessun effetto: i POI **non si eliminano** dal CSV |

- **Solo le differenze.** Si controllano e si salvano solo le celle diverse dal POI attuale. Ricaricare l'esportazione senza modifiche non cambia nulla, e un vecchio valore fuori regola non blocca le altre modifiche della riga.
- **Campi ricalcolati.** Se cambiano via, città, provincia o regione si aggiorna l'indirizzo completo, tranne quando era stato scritto a mano. Se cambiano le coordinate si aggiorna la posizione sulla mappa.
- **Campi che restano.** Fonte, importazione di origine, slug (l'indirizzo della pagina) e dati originali del POI non cambiano.
- **Tipo scheda.** `livemuseum` (scheda valorizzata) non si può assegnare né togliere dal CSV: dipende dalla scheda editoriale pubblicata. Un tentativo viene segnalato come avviso.

### Modifiche fatte nel frattempo

La colonna `updated_at` contiene l'ultima modifica del POI al momento dell'esportazione. Se il POI è stato modificato dopo, dal backend o da un'altra importazione, la sua riga viene saltata con un errore: così un file vecchio non cancella un lavoro più recente.

- Le righe senza differenze non vengono mai segnalate. Dopo aver corretto gli errori puoi quindi ricaricare il file intero.
- Se vuoi cambiare di nuovo un POI già modificato con lo stesso file, riesporta i dati oppure togli la colonna `updated_at`: senza quella colonna il POI viene sovrascritto sempre.

### Tornare indietro

Un'importazione che ha sovrascritto dei POI **non si può annullare con il rollback**, nemmeno per i POI nuovi che ha creato. Dal riepilogo si può però scaricare **i valori precedenti**: un CSV con i soli POI modificati, com'erano prima. Ricaricandolo come *Revisione massiva* quei POI tornano ai valori di prima, perdendo anche le eventuali modifiche successive.

### Attenzione a Excel

Excel trasforma alcuni valori appena apre un CSV, anche senza toccarli. Per questo:

- **Apostrofo.** I testi a rischio sono esportati con un apostrofo davanti: CAP e telefoni con lo zero iniziale (`'00184`), telefoni con il prefisso (`'+39 06…`), testi che iniziano con `-` o `=`, numeri e date (`'12/3`). Lascialo: viene tolto durante l'importazione.
- **Coordinate.** Sono scritte con la virgola decimale, come in Excel italiano.
- **Testi lunghissimi.** Una cella di Excel contiene al massimo 32.767 caratteri. Sei POI hanno una descrizione più lunga (id 21250, 21710, 28804, 28884, 29062, 29239). Se Excel la tronca, la riga viene saltata con un errore: quei POI vanno modificati dal backend.
- **Nuovi valori.** Se scrivi a mano un CAP o un telefono che inizia con zero, imposta prima la cella come *Testo*.

### Dopo una revisione: `poi:sync`

La sincronizzazione con gli open data non sovrascrive i valori presenti, ma **riempie i campi vuoti**, sostituisce la descrizione se la sua è **più lunga** e cambia la categoria dei POI in `Altro`. Un campo svuotato o una descrizione accorciata dal CSV possono quindi tornare come prima alla sincronizzazione successiva.

## Formato del file

- **Intestazioni:** la prima riga contiene i nomi delle colonne. Non conta maiuscole/minuscole, accenti, spazi o trattini, quindi `Città`, `citta` e `CITTA` sono equivalenti. Ogni colonna accetta anche i nomi alternativi indicati nella tabella.
- **Separatore:** punto e virgola, virgola o tabulazione. Viene rilevato automaticamente dalla prima riga.
- **Codifica:** UTF-8, con o senza BOM. Per aggiungere nuovi POI va bene anche Windows-1252, quella predefinita di Excel: viene rilevata automaticamente.
- **Virgolette:** un testo che contiene il separatore, delle virgolette o un "a capo" va racchiuso tra virgolette doppie (`"…"`). Le virgolette interne si scrivono raddoppiate (`""`). Excel lo fa da solo.
- **Celle vuote** = valore non presente; nella revisione massiva cancellano il valore del POI. Le righe completamente vuote vengono ignorate.
- **Dimensione massima:** 50 MB. Un file più grande si può comprimere in uno ZIP che contenga solo quel CSV (fino a 500 MB da estratto).

### Colonne

| Colonna | Nomi alternativi | Contenuto | Regole |
|---|---|---|---|
| `id` | id_poi | ID del POI da sovrascrivere | Solo nella revisione massiva. Vuoto = nuovo POI |
| `title` | titolo, nome, denominazione | Titolo del POI | **Obbligatoria**, max 255 caratteri |
| `category_app` | categoria, categoria_app | Categoria nell'app | Una delle categorie ammesse (sotto). Vuota = `Altro` |
| `type` | tipo, tipologia | Tipo, testo libero (es. "Museo, Galleria e/o raccolta") | Vuoto = uguale alla categoria |
| `scheda_type` | tipo_scheda, scheda | Tipo di scheda | `base`, `unlockable`, `community`. Vuoto = `base`. `livemuseum` (scheda valorizzata) non si assegna dal CSV: si imposta da solo quando si pubblica la scheda editoriale |
| `address` | indirizzo, via | Via e numero civico | max 255 |
| `city` | citta, comune | Città | max 255. **Obbligatoria se mancano le coordinate** |
| `province` | provincia | Provincia, nome completo (es. "Milano", non "MI") | max 255 |
| `region` | regione | Regione (es. "Lombardia") | max 255 |
| `zipcode` | cap | CAP | max 45 |
| `fulladdress` | indirizzo_completo | Indirizzo completo | Vuoto = composto da via, città, provincia e regione. L'esportazione lo scrive solo se è diverso da quello composto |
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
| `opening_days_info` | giorni_apertura, giorni_di_apertura | Giorni di apertura | Testo |
| `opening_hours_info` | orari_apertura, orari_di_apertura | Orari di apertura | Testo |
| `guided_tour_info` | visita_guidata | Visita guidata | Testo |
| `social_links` | social | Profili social | Uno per riga, social e indirizzo: `instagram https://www.instagram.com/…`. Social ammessi: instagram, facebook, x, youtube, tiktok, linkedin, threads, other |
| `related_links` | siti_correlati | Siti correlati | Uno per riga, titolo e indirizzo: `Sito del Comune https://…` |
| `external_links` | collegamenti_esterni | Collegamenti esterni | Come sopra: `Wikipedia https://it.wikipedia.org/wiki/…` |
| `id_opendata` | identificativo, uri | Identificativo del POI nella fonte (es. URI Wikidata/BeWeb) | max 255. Se presente, serve a riconoscere i duplicati |
| `code` | codice | Codice del POI | max 255. Vuoto = ricavato dal titolo (solo per i nuovi POI) |
| `updated_at` | – | Ultima modifica del POI, scritta dall'esportazione | Solo nella revisione massiva: va lasciata com'è |

**Categorie ammesse.** Non conta maiuscole/minuscole:

Monumento, Museo, Sito Archeologico, Galleria, Chiesa, Palazzo, Architettura Civile, Villa, Architettura Fortificata, Infrastruttura Storica, Teatro, Giardino Storico, Archivio, Biblioteca, Sito UNESCO, Accademia, Altro.

Sono le stesse dell'app, definite in `Quivi\Poi\Classes\PoiCategories`.

Le colonne non in tabella vengono ignorate e segnalate nel riepilogo. Il loro contenuto resta comunque salvato nei dati originali del POI (`raw_data`).

Non sono nel CSV, perché non si modificano in massa: slug, fonte, orari strutturati degli open data (`opening_hours`), immagine caricata dal backend, commenti, foto e scheda editoriale.

## Come viene trattata ogni riga di un nuovo POI

Ogni riga senza `id` ha uno di quattro esiti.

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

Vale per le importazioni che hanno solo aggiunto POI. Dal riepilogo di un'importazione completata, **Rollback: rimuovi i POI importati** elimina **definitivamente** dal database tutti i POI creati da quell'importazione. Elimina anche le immagini scaricate in seguito per quei POI. L'importazione resta nello storico come "Annullata", con data, utente e numero di POI rimossi.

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

## Importazione in corso, fallita o interrotta

- **In corso.** Si può eseguire una sola importazione alla volta. Servono circa 10 secondi per controllare tutto l'archivio, più circa 40 secondi ogni 100.000 POI modificati (il doppio se cambiano i titoli): sono tempi misurati in locale. Se il browser smette di aspettare, l'importazione prosegue sul server: la trovi nella lista, e la pagina del riepilogo dice se è ancora in corso.
- **Fallita.** Se il file non si può leggere, l'importazione risulta "Fallita" con il motivo e **nessun POI viene creato o modificato**. Per esempio, manca la colonna `title`, oppure il separatore scelto a mano è sbagliato: il messaggio mostra le intestazioni lette. Le righe valide vengono salvate tutte insieme alla fine, quindi un errore a metà non lascia importazioni parziali.
- **Interrotta.** Se il server si interrompe durante l'importazione, per esempio per un riavvio, l'importazione resta "In corso / interrotta", non cambia nessun POI e si può reimportare.

## Note tecniche

- **Tabelle.** Lo storico delle importazioni è in `quivi_poi_imports`. Ogni POI creato ha:
  - `quivi_poi_pois.import_id` = id dell'importazione;
  - `source` = la fonte indicata;
  - `source_file` = `csv-import/{id}/{nome file}`;
  - `raw_data` = la riga originale del CSV, con il suo numero di riga;
  - `imported_at`.
- **Tipo e contatori.** `quivi_poi_imports.mode` vale `insert` (nuovi POI) o `update` (revisione massiva); `updated_count` e `unchanged_count` contano i POI sovrascritti e quelli senza differenze.
- **File originali.** Sono salvati sul disco del server in `platform/storage/app/poi-imports/{id}/`, insieme a `valori-precedenti.csv` per le revisioni massive, non sullo storage S3 degli allegati, e vanno inclusi nei backup. Le importazioni non si eliminano: lo storico resta anche dopo un rollback.
- **Codice:**
  - `Quivi\Poi\Classes\PoiCsvExporter`: esportazione, e forma di ogni valore nel file (apostrofi, link, coordinate).
  - `Quivi\Poi\Classes\PoiCsvImporter`: lettura, validazione, inserimento e sovrascrittura. Le colonne accettate sono definite in `FIELDS`, il file di esempio in `EXAMPLE_ROWS`.
  - `Quivi\Poi\Models\PoiImport`: rollback e reimportazione.
  - `Quivi\Poi\Controllers\PoiImports`: le pagine del backend.

  Se cambiano le colonne, aggiorna questa pagina e rigenera `esempio-import-poi.csv` dal pulsante "Scarica il file di esempio".
- **Interazione con `poi:sync`.** La sincronizzazione aggiorna i POI che hanno la stessa `dedupe_key`. Se in seguito sincronizza un record che coincide con un POI importato da CSV, quel POI viene aggiornato e risulterà "modificato dopo l'importazione". Un rollback lo elimina comunque; la sincronizzazione successiva lo ricrea dalla sua fonte.
