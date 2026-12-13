# Import delle schede "Explorer" dal blog WordPress

Converte i post della categoria **Explorer** del vecchio blog WordPress in schede editoriali LiveMuseum (`Quivi\Poi\Models\Story`). I dati del luogo vanno sul POI.

L'import in produzione è una **migrazione del plugin** (`quivi/poi`, versione 1.0.25, `updates/import_wp_explorer_stories.php`). Legge il file dati generato da questo strumento (`updates/data/wp_explorer_stories.json`). Le immagini sono già sul bucket S3 condiviso tra gli ambienti, nella Media Library in `stories/<slug-scheda>/`, quindi in produzione basta eseguire le migrazioni.

## Rigenerare l'export

Serve solo se cambiano i post o le regole di conversione.

1. Requisiti:
   - la copia locale del blog (`/var/www/livemuseum-blog`, con database e cartella `wp-content/uploads`);
   - Python 3 con BeautifulSoup (`bs4`);
   - il container MySQL della piattaforma (`mysql-lm`), da cui si cercano i POI.
2. Esegui l'export:

   ```bash
   cd tools/wp-explorer-export
   python3 export.py
   ```

   Lo script scrive:
   - `platform/plugins/quivi/poi/updates/data/wp_explorer_stories.json`: i dati della migrazione;
   - `platform/storage/temp/wp-explorer-media/stories/<slug>/`: le immagini;
   - `report.md`: l'esito, cioè il POI scelto per ogni post e i dati del luogo non applicati.
3. Carica le immagini nella Media Library su S3. I file già presenti vengono saltati:

   ```bash
   docker exec -i -e MEDIA_DIR=temp/wp-explorer-media livemuseum-platform \
       php artisan tinker < tools/wp-explorer-export/upload_media.php
   ```

4. Riapplica la migrazione. La migrazione salta le schede già importate (stesso `legacy_wp_id`); per reimportarle da capo:

   ```bash
   docker exec livemuseum-platform php artisan plugin:rollback Quivi.Poi 1.0.24
   docker exec livemuseum-platform php artisan winter:up
   ```

   Il rollback elimina le schede importate e i loro tag. I dati scritti sui POI restano.

### Immagine in evidenza

`export.py` legge anche l'immagine in evidenza di WordPress (`_thumbnail_id`) e la mette in `featured_image` nel file dati, copiandola nella cartella della scheda. Nel blog era l'immagine delle card: in 105 post su 108 è diversa dalla copertina.

La assegna alle schede importate la migrazione 1.0.28 (`updates/import_wp_explorer_featured_images.php`), solo dove il campo è vuoto.

### Senza la cartella uploads locale

La cartella `wp-content/uploads` della copia locale è stata rimossa (dicembre 2026). Le immagini si leggono allora dal blog ancora online e passano direttamente su S3, senza occupare il disco:

```bash
cd tools/wp-explorer-export
python3 export.py --uploads-url https://mag.livemuseum.it/wp-content/uploads
docker exec -i -e MANIFEST=temp/wp-explorer-media.json livemuseum-platform \
    php artisan tinker < tools/wp-explorer-export/upload_media.php
```

- `export.py` non copia nulla: scrive in `platform/storage/temp/wp-explorer-media.json` l'elenco *percorso nella Media Library → URL*.
- `upload_media.php` scarica in memoria e carica su S3 solo le immagini che non ci sono già.
- I nomi dei file sono gli stessi dell'export da cartella locale, quindi i percorsi nel file dati non cambiano.

## Regole di conversione

Sono in `convert.py`.

| Nel post WordPress | Diventa |
|---|---|
| Prima immagine (o prima immagine di una galleria o di colonne) | Copertina e sua didascalia |
| Paragrafo prima di "Leggi tutto": `Nome // Città // Provincia // Regione // testo` | Abstract (solo il testo); nome e città servono a trovare il POI |
| Titolo h2 / h3 | Blocco Titolo / Sottotitolo |
| Titolo h4 "di Nome Cognome" | Autore della scheda |
| Paragrafi consecutivi | Un blocco Testo, HTML ripulito (grassetto, corsivo, link, elenchi) |
| Immagine | Blocco Immagine, con didascalia HTML |
| Galleria, oppure colonne di sole immagini | Blocco Galleria. Le didascalie che sono un credito (`@utente`, "Credits …", un nome e cognome) vanno in *credit*, le altre in *didascalia* |
| Citazione | Blocco Citazione |
| Paragrafi "Fonti" / "Fonti fotografiche" | Fonti / fonti fotografiche della scheda |
| Sezione "info": mappa, Sito ufficiale, Social, Siti correlati, Collegamenti esterni, Indirizzo, pulsante Naviga | Dati del POI. Il pulsante Naviga fornisce le coordinate per trovare il POI; la mappa non viene importata |
| Tabella orari/biglietti (blocco HTML o tabella) | Dati del POI: giorni e orari di apertura, biglietti, prenotazione, visita guidata, telefono, email |
| Spaziature, "Leggi tutto", pulsanti, blocchi di codice | Non importati |
| Colonne e gruppi usati come contenitori | Il contenuto viene messo nel flusso del testo |

Stato e date restano quelli del blog:
- post pubblicati → scheda pubblicata, con la data di pubblicazione di WordPress e l'indirizzo del post (`legacy_url`);
- bozze e post in revisione → bozze.

Nota: il dominio `livemuseum.it` ora serve il nuovo sito, quindi il blog di produzione non è più consultabile. Stato e date vengono dalla copia locale del database (aggiornata a maggio 2026).

## Abbinamento ai POI

L'abbinamento è in `match.py`.

- **Candidati:** i POI entro circa 2 km dalle coordinate del pulsante "Naviga", più i POI trovati dalla ricerca full-text sul nome del luogo.
- **Ordinamento:** somiglianza del nome (ignorando articoli e abbreviazioni, es. "S." = "San"), poi distanza e città.
- **Abbinamento automatico:** solo se somiglianza ≥ 0,9 e distanza ≤ 1,5 km.
- **Casi incerti o sbagliati:** decisi a mano in `poi_overrides.json` (POI scelto oppure `null`, con il motivo).
- **Una scheda per POI:** se più post parlano dello stesso luogo, il POI va a quello pubblicato (poi al più recente); gli altri restano senza POI.
- **Schede senza POI:** restano nel backend, filtro "Senza POI", e non sono visibili nell'app finché non si sceglie un POI.

Nel file dati il POI è indicato con `id_opendata` (o `dedupe_key`), così la migrazione lo trova anche dove gli ID numerici sono diversi.

## Dati del luogo sul POI

La migrazione scrive i dati del blog sul POI in base al tipo di campo:

| Campi | Quando vengono scritti |
|---|---|
| Social, siti correlati, collegamenti esterni, giorni e orari di apertura, visita guidata | Se vuoti; oggi lo sono tutti |
| Biglietti e prenotazione | Se vuoti, oppure se sul POI c'è solo un prezzo (es. "12,00") |
| Sito web, telefono, email, indirizzo | Solo se vuoti |

I valori del blog non applicati perché il POI ne ha già uno diverso sono elencati in `report.md`.
