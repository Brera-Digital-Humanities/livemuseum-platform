<?php
/*
 * Preview of an editorial sheet (Quivi\Poi\Classes\StoryPreview).
 * $story: the model; $data: Story::toApiArray(); $poi: POI as in the API detail, or null.
 * HTML fields (paragraph text, captions) come from the backend editors and are output as they are.
 */
$h = function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$multiline = function ($value) use ($h) {
    return nl2br($h($value));
};
$day = function ($iso) {
    return $iso ? date('d/m/Y', strtotime($iso)) : null;
};
$link = function ($url, $label = null) use ($h) {
    return '<a href="' . $h($url) . '" target="_blank" rel="noopener">' . $h($label ?: $url) . '</a>';
};
$img = function ($url, $alt = null, $class = '') use ($h) {
    if (!$url) {
        return '<div class="pv-missing ' . $h($class) . '">Immagine mancante</div>';
    }
    return '<img class="' . $h($class) . '" src="' . $h($url) . '" alt="' . $h($alt) . '" loading="lazy">';
};

$visibleInApp = $story->is_published && $poi;
if (!$story->is_published) {
    $status = ['draft', 'Bozza', 'Non visibile nell\'app finché non viene pubblicata.'];
} elseif (!$poi) {
    $status = ['warning', 'Pubblicata, ma senza POI', 'Non visibile nell\'app: le schede si leggono dal dettaglio del POI.'];
} else {
    $status = ['published', 'Pubblicata il ' . $day($data['published_at']), 'Visibile nell\'app nel dettaglio del POI.'];
}
$networks = ['instagram' => 'Instagram', 'facebook' => 'Facebook', 'x' => 'X', 'youtube' => 'YouTube', 'tiktok' => 'TikTok', 'linkedin' => 'LinkedIn', 'threads' => 'Threads', 'other' => 'Social'];
$cardImage = $data['featured_image_url'];
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Anteprima · <?= $h($data['title']) ?></title>
<style>
    :root {
        --pink: #ec5f9d;
        --pink-soft: #fdeaf2;
        --ink: #1d1d1f;
        --muted: #6b6b70;
        --line: #e6e6ea;
        --page: #faf7f8;
        --panel: #ffffff;
        --bar: #1f2430;
        --draft: #f0ad4e;
        --ok: #2e9d5b;
    }
    * { box-sizing: border-box; }
    body { margin: 0; background: var(--page); color: var(--ink); font: 17px/1.65 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Noto Sans", sans-serif; }
    a { color: var(--pink); }
    img { max-width: 100%; display: block; }

    .pv-bar { position: sticky; top: 0; z-index: 10; background: var(--bar); color: #fff; font-size: 14px; }
    .pv-bar-in { max-width: 1160px; margin: 0 auto; padding: 10px 16px; display: flex; flex-wrap: wrap; gap: 8px 16px; align-items: center; }
    .pv-tag { background: var(--pink); color: #fff; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; font-size: 12px; padding: 3px 8px; border-radius: 3px; }
    .pv-status { display: inline-flex; align-items: center; gap: 6px; }
    .pv-status::before { content: ""; width: 9px; height: 9px; border-radius: 50%; background: var(--draft); }
    .pv-status-published::before { background: var(--ok); }
    .pv-bar small { color: #b9bccb; }
    .pv-bar-actions { margin-left: auto; display: flex; gap: 8px; }
    .pv-btn { color: #fff; text-decoration: none; border: 1px solid #5b6275; padding: 5px 10px; border-radius: 4px; font-size: 13px; }
    .pv-btn:hover { border-color: #fff; }

    .pv-wrap { max-width: 1160px; margin: 0 auto; padding: 24px 16px 80px; }
    .pv-section-label { font-size: 12px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--muted); margin: 0 0 10px; }

    .pv-card-row { margin-bottom: 36px; }
    .pv-card { width: 320px; max-width: 100%; background: var(--panel); border-radius: 12px; overflow: hidden; box-shadow: 0 2px 10px rgba(0,0,0,.08); }
    .pv-card img, .pv-card .pv-missing { width: 100%; aspect-ratio: 4 / 3; object-fit: cover; }
    .pv-card-body { padding: 12px 14px 14px; }
    .pv-card-body h3 { margin: 0 0 4px; font-size: 17px; line-height: 1.3; }
    .pv-card-body p { margin: 0; font-size: 14px; color: var(--muted); display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; }

    .pv-article { background: var(--panel); border-radius: 12px; box-shadow: 0 2px 14px rgba(0,0,0,.06); padding: 0 0 48px; overflow: hidden; }
    .pv-cover { margin: 0 0 28px; }
    .pv-cover img, .pv-cover .pv-missing { width: 100%; max-height: 560px; object-fit: cover; }
    .pv-col { max-width: 760px; margin: 0 auto; padding: 0 20px; }
    .pv-wide { max-width: 1040px; margin: 28px auto; padding: 0 20px; }
    figcaption, .pv-caption { font-size: 13px; color: var(--muted); line-height: 1.45; margin-top: 6px; }
    figcaption p, .pv-caption p { margin: 0; }
    .pv-cover figcaption { max-width: 760px; margin: 8px auto 0; padding: 0 20px; }

    h1.pv-title { font-size: clamp(28px, 4vw, 40px); line-height: 1.15; margin: 0 0 10px; }
    .pv-meta { color: var(--muted); font-size: 15px; margin: 0 0 18px; }
    .pv-abstract { font-size: 20px; line-height: 1.5; margin: 0 0 28px; }
    h2.pv-h2 { color: var(--pink); font-size: 28px; font-weight: 500; margin: 40px 0 10px; }
    h3.pv-h3 { color: var(--pink); font-size: 21px; font-weight: 500; margin: 28px 0 8px; }
    .pv-text p { margin: 0 0 16px; }

    .pv-image { margin: 26px auto; }
    .pv-image.pv-size-small { max-width: 460px; }
    .pv-image img, .pv-image .pv-missing { width: 100%; }

    .pv-grid { display: grid; grid-template-columns: repeat(var(--cols, 3), 1fr); gap: 14px; }
    .pv-gitem { margin: 0; }
    .pv-gimg { position: relative; overflow: hidden; border-radius: 4px; }
    .pv-gimg img, .pv-gimg .pv-missing { width: 100%; aspect-ratio: 4 / 5; object-fit: cover; }
    .pv-credit { position: absolute; left: 0; right: 0; bottom: 0; padding: 24px 8px 8px; text-align: center; color: #fff; font-size: 14px; background: linear-gradient(transparent, rgba(0,0,0,.55)); }
    .pv-credit a { color: #fff; text-decoration: none; }

    .pv-mt { display: flex; gap: 24px; align-items: flex-start; margin: 28px auto; }
    .pv-mt-right { flex-direction: row-reverse; }
    .pv-mt figure { margin: 0; flex: 0 0 33%; }
    .pv-mt-half figure { flex-basis: 50%; }
    .pv-mt .pv-text { flex: 1; }

    blockquote { margin: 28px 0; padding: 4px 0 4px 20px; border-left: 4px solid var(--pink); font-style: italic; font-size: 19px; }
    blockquote cite { display: block; font-style: normal; font-size: 14px; color: var(--muted); margin-top: 6px; }
    .pv-table { width: 100%; border-collapse: collapse; margin: 24px 0; font-size: 15px; }
    .pv-table caption { text-align: left; font-weight: 600; margin-bottom: 6px; }
    .pv-table th, .pv-table td { text-align: left; padding: 8px 10px; border-bottom: 1px solid var(--line); vertical-align: top; }
    .pv-table th { width: 35%; color: var(--muted); font-weight: 500; }

    .pv-info { margin-top: 44px; background: var(--pink-soft); border-radius: 10px; padding: 22px; }
    .pv-info h2 { margin: 0 0 14px; font-size: 22px; }
    .pv-info-grid { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 20px; }
    .pv-map { width: 100%; aspect-ratio: 4 / 3; border: 0; border-radius: 6px; background: #eee; }
    .pv-dl { margin: 0; font-size: 15px; }
    .pv-dl dt { font-weight: 700; margin-top: 10px; }
    .pv-dl dt:first-child { margin-top: 0; }
    .pv-dl dd { margin: 2px 0 0; overflow-wrap: anywhere; }
    .pv-navigate { display: inline-block; margin-top: 14px; background: var(--pink); color: #fff; text-decoration: none; padding: 7px 14px; border-radius: 4px; font-weight: 600; }

    .pv-notes { margin-top: 36px; font-size: 14px; color: var(--muted); }
    .pv-notes h4 { color: var(--ink); margin: 18px 0 6px; font-size: 14px; text-transform: uppercase; letter-spacing: .05em; }
    .pv-notes ul { margin: 0; padding-left: 18px; }
    .pv-tags { display: flex; flex-wrap: wrap; gap: 6px; }
    .pv-tags span { background: #f1f1f4; border-radius: 12px; padding: 2px 10px; font-size: 13px; color: var(--ink); }

    .pv-missing { display: flex; align-items: center; justify-content: center; min-height: 120px; background: repeating-linear-gradient(45deg, #f3f3f5, #f3f3f5 10px, #ebebee 10px, #ebebee 20px); color: var(--muted); font-size: 13px; }
    .pv-unknown { border: 1px dashed var(--line); padding: 10px; color: var(--muted); font-size: 14px; margin: 16px 0; }
    .pv-alert { background: #fff6e5; border: 1px solid #f3d9a4; border-radius: 6px; padding: 10px 14px; font-size: 15px; }

    @media (max-width: 720px) {
        body { font-size: 16px; }
        .pv-grid { grid-template-columns: repeat(2, 1fr); }
        .pv-mt, .pv-mt-right { flex-direction: column; }
        .pv-mt figure { flex-basis: auto; width: 100%; }
        .pv-info-grid { grid-template-columns: 1fr; }
        .pv-bar-actions { margin-left: 0; }
    }
</style>
</head>
<body>

<div class="pv-bar">
    <div class="pv-bar-in">
        <span class="pv-tag">Anteprima</span>
        <span class="pv-status pv-status-<?= $h($status[0]) ?>"><strong><?= $h($status[1]) ?></strong></span>
        <small><?= $h($status[2]) ?> Mostra l'ultima versione salvata (<?= $h(date('d/m/Y H:i', strtotime((string) $story->updated_at))) ?>).</small>
        <span class="pv-bar-actions">
            <a class="pv-btn" href="<?= $h($editUrl) ?>">Modifica la scheda</a>
            <?php if ($poiUrl): ?><a class="pv-btn" href="<?= $h($poiUrl) ?>">Apri il POI</a><?php endif ?>
        </span>
    </div>
</div>

<div class="pv-wrap">

    <section class="pv-card-row">
        <p class="pv-section-label">Negli elenchi dell'app</p>
        <div class="pv-card">
            <?= $img($cardImage, $data['title']) ?>
            <div class="pv-card-body">
                <h3><?= $h($data['title']) ?></h3>
                <?php if ($data['abstract']): ?><p><?= $h($data['abstract']) ?></p><?php endif ?>
            </div>
        </div>
    </section>

    <p class="pv-section-label">Scheda</p>
    <article class="pv-article">

        <figure class="pv-cover">
            <?= $img($data['cover_image_url'], $data['title']) ?>
            <?php if ($data['cover_caption']): ?><figcaption><?= $data['cover_caption'] ?></figcaption><?php endif ?>
        </figure>

        <div class="pv-col">
            <h1 class="pv-title"><?= $h($data['title']) ?></h1>
            <p class="pv-meta">
                <?= $data['author'] ? 'di ' . $h($data['author']) : 'Autore non indicato' ?>
                <?php if ($data['published_at']): ?> · <?= $h($day($data['published_at'])) ?><?php endif ?>
                <?php if ($poi): ?> · <?= $h($poi['title']) ?><?= $poi['city'] ? ', ' . $h($poi['city']) : '' ?><?php endif ?>
            </p>
            <?php if ($data['abstract']): ?><p class="pv-abstract"><?= $h($data['abstract']) ?></p><?php endif ?>
        </div>

        <?php foreach ($data['blocks'] as $block): ?>
            <?php switch ($block['type']):
                case 'heading': ?>
                    <div class="pv-col"><h2 class="pv-h2"><?= $h($block['text']) ?></h2></div>
                <?php break; case 'subheading': ?>
                    <div class="pv-col"><h3 class="pv-h3"><?= $h($block['text']) ?></h3></div>
                <?php break; case 'paragraph': ?>
                    <div class="pv-col pv-text"><?= $block['text'] ?></div>
                <?php break; case 'image': ?>
                    <figure class="pv-image pv-size-<?= $h($block['size']) ?> <?= $block['size'] === 'full' ? 'pv-wide' : 'pv-col' ?>">
                        <?= $img($block['image_url'], $block['alt']) ?>
                        <?php if ($block['caption']): ?><figcaption><?= $block['caption'] ?></figcaption><?php endif ?>
                    </figure>
                <?php break; case 'gallery': ?>
                    <figure class="pv-wide" style="margin-left:auto;margin-right:auto">
                        <div class="pv-grid" style="--cols: <?= (int) ($block['columns'] ?: 3) ?>">
                            <?php foreach ($block['images'] as $image): ?>
                                <figure class="pv-gitem">
                                    <div class="pv-gimg">
                                        <?= $img($image['image_url'], $image['alt']) ?>
                                        <?php if ($image['credit']): ?>
                                            <span class="pv-credit"><?= $image['credit_url'] ? $link($image['credit_url'], $image['credit']) : $h($image['credit']) ?></span>
                                        <?php endif ?>
                                    </div>
                                    <?php if ($image['caption']): ?><figcaption><?= $image['caption'] ?></figcaption><?php endif ?>
                                </figure>
                            <?php endforeach ?>
                        </div>
                        <?php if ($block['caption']): ?><figcaption><?= $block['caption'] ?></figcaption><?php endif ?>
                    </figure>
                <?php break; case 'media_text': ?>
                    <div class="pv-col pv-mt pv-mt-<?= $h($block['image_position']) ?> pv-mt-<?= $h($block['image_width']) ?>">
                        <figure>
                            <?= $img($block['image_url'], $block['alt']) ?>
                            <?php if ($block['caption']): ?><figcaption><?= $block['caption'] ?></figcaption><?php endif ?>
                        </figure>
                        <div class="pv-text"><?= $block['text'] ?></div>
                    </div>
                <?php break; case 'quote': ?>
                    <div class="pv-col">
                        <blockquote><?= $multiline($block['text']) ?><?php if ($block['cite']): ?><cite><?= $h($block['cite']) ?></cite><?php endif ?></blockquote>
                    </div>
                <?php break; case 'table': ?>
                    <div class="pv-col">
                        <table class="pv-table">
                            <?php if ($block['caption']): ?><caption><?= $h($block['caption']) ?></caption><?php endif ?>
                            <?php foreach ($block['rows'] as $row): ?>
                                <tr><th><?= $h($row['label']) ?></th><td><?= $multiline($row['value']) ?></td></tr>
                            <?php endforeach ?>
                        </table>
                    </div>
                <?php break; default: ?>
                    <div class="pv-col"><div class="pv-unknown">Blocco "<?= $h($block['type']) ?>" non visualizzabile in anteprima.</div></div>
            <?php endswitch ?>
        <?php endforeach ?>

        <div class="pv-col">
            <section class="pv-info">
                <h2>Informazioni sul luogo</h2>
                <?php if (!$poi): ?>
                    <p class="pv-alert">Nessun POI associato: questi dati vengono dal POI della scheda. Senza POI la scheda non è visibile nell'app.</p>
                <?php else: ?>
                    <div class="pv-info-grid">
                        <div>
                            <?php if ($poi['lat'] !== null && $poi['lng'] !== null): ?>
                                <iframe class="pv-map" loading="lazy" title="Mappa"
                                    src="https://www.openstreetmap.org/export/embed.html?bbox=<?= $h(($poi['lng'] - 0.006) . ',' . ($poi['lat'] - 0.004) . ',' . ($poi['lng'] + 0.006) . ',' . ($poi['lat'] + 0.004)) ?>&amp;layer=mapnik&amp;marker=<?= $h($poi['lat'] . ',' . $poi['lng']) ?>"></iframe>
                                <a class="pv-navigate" target="_blank" rel="noopener" href="https://www.google.com/maps/search/?api=1&amp;query=<?= $h($poi['lat'] . ',' . $poi['lng']) ?>">Naviga</a>
                            <?php else: ?>
                                <div class="pv-missing pv-map">Il POI non ha coordinate</div>
                            <?php endif ?>
                        </div>
                        <dl class="pv-dl">
                            <dt>Luogo</dt><dd><?= $h($poi['title']) ?></dd>
                            <?php if ($poi['fulladdress']): ?><dt>Indirizzo</dt><dd><?= $h($poi['fulladdress']) ?></dd><?php endif ?>
                            <?php if ($poi['website']): ?><dt>Sito ufficiale</dt><dd><?= $link($poi['website']) ?></dd><?php endif ?>
                            <?php if ($poi['social_links']): ?>
                                <dt>Social</dt>
                                <dd><?= implode(' · ', array_map(function ($s) use ($link, $networks) { return $link($s['url'], $networks[$s['network']] ?? $s['network']); }, $poi['social_links'])) ?></dd>
                            <?php endif ?>
                            <?php foreach (['related_links' => 'Siti correlati', 'external_links' => 'Collegamenti esterni'] as $key => $label): ?>
                                <?php if ($poi[$key]): ?>
                                    <dt><?= $h($label) ?></dt>
                                    <dd><?= implode('<br>', array_map(function ($l) use ($link) { return $link($l['url'], $l['label']); }, $poi[$key])) ?></dd>
                                <?php endif ?>
                            <?php endforeach ?>
                            <?php foreach (['opening_days_info' => 'Giorni di apertura', 'opening_hours_info' => 'Orari di apertura', 'tickets_info' => 'Biglietti', 'booking_info' => 'Prenotazione', 'guided_tour_info' => 'Visita guidata', 'phone' => 'Telefono', 'email' => 'Email'] as $key => $label): ?>
                                <?php if (!empty($poi[$key])): ?><dt><?= $h($label) ?></dt><dd><?= $multiline($poi[$key]) ?></dd><?php endif ?>
                            <?php endforeach ?>
                        </dl>
                    </div>
                <?php endif ?>
            </section>

            <div class="pv-notes">
                <?php if ($data['sources']): ?>
                    <h4>Fonti</h4>
                    <ul><?php foreach ($data['sources'] as $s): ?><li><?= $s['url'] ? $link($s['url'], $s['label']) : $h($s['label']) ?></li><?php endforeach ?></ul>
                <?php endif ?>
                <?php if ($data['photo_sources']): ?>
                    <h4>Fonti fotografiche</h4>
                    <ul><?php foreach ($data['photo_sources'] as $s): ?><li><?= $s['url'] ? $link($s['url'], $s['label']) : $h($s['label']) ?></li><?php endforeach ?></ul>
                <?php endif ?>
                <?php if ($data['tags']): ?>
                    <h4>Tag</h4>
                    <div class="pv-tags"><?php foreach ($data['tags'] as $t): ?><span><?= $h($t['name']) ?></span><?php endforeach ?></div>
                <?php endif ?>
            </div>
        </div>
    </article>
</div>
</body>
</html>
