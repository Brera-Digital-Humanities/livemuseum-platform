#!/usr/bin/env python3
"""
Export of the WordPress blog "Explorer" posts into LiveMuseum editorial sheets.

Reads the WordPress database and uploads folder (local copy of the blog) and the
platform database (to find each post's POI), and writes:

- the data file imported by the plugin migration
  (platform/plugins/quivi/poi/updates/data/wp_explorer_stories.json);
- the images, in <media-out>/stories/<story-slug>/, to copy into the media
  library on S3 (see upload_media.php);
- report.md: what was imported and which POI each post got.

See README.md for the whole procedure.
"""
import argparse
import datetime
import html
import json
import os
import re
import shutil
import subprocess
import unicodedata
from urllib.parse import quote

from convert import PostConverter
from match import PoiMatcher

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.abspath(os.path.join(HERE, '..', '..'))

STATUS_RANK = {'publish': 3, 'future': 2, 'pending': 2, 'private': 1, 'draft': 1}
AUTO_MIN_SIMILARITY = 0.9
AUTO_MIN_SCORE = 1.1
AUTO_MAX_DISTANCE_M = 1500


# ------------------------------------------------------------------ databases

def read_wp_config(path):
    text = open(path, encoding='utf-8').read()
    cfg = {k: re.search(r"define\(\s*'%s'\s*,\s*'([^']*)'" % k, text).group(1) for k in ('DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST')}
    cfg['prefix'] = re.search(r"\$table_prefix\s*=\s*'([^']*)'", text).group(1)
    cfg['uploads'] = os.path.join(os.path.dirname(path), 'wp-content', 'uploads')
    return cfg


def wp_query(cfg, sql):
    env = dict(os.environ, MYSQL_PWD=cfg['DB_PASSWORD'])
    out = subprocess.run(
        ['mysql', '-h', cfg['DB_HOST'], '-u', cfg['DB_USER'], '--default-character-set=utf8mb4', '-N', '-B', '--raw', cfg['DB_NAME']],
        input=sql, capture_output=True, text=True, check=True, env=env,
    ).stdout
    return [json.loads(line) for line in out.splitlines() if line.strip()]


def wp_datetime(value):
    if not value or value.startswith('0000'):
        return None
    return value[:19]


def slugify(text):
    text = unicodedata.normalize('NFKD', text or '').encode('ascii', 'ignore').decode().lower()
    return re.sub(r'[^a-z0-9]+', '-', text).strip('-')


def size_note(copies):
    """' (267 MB)' when the images are local files, '' when they are URLs."""
    if copies and all(os.path.exists(p) for p in copies.values()):
        return f' ({sum(os.path.getsize(p) for p in copies.values()) // 1048576} MB)'
    return ''


def media_filename(path):
    base, ext = os.path.splitext(os.path.basename(path))
    return (slugify(base) or 'image')[:120] + ext.lower()


# --------------------------------------------------------------------- export

def load_posts(cfg, category_slug):
    p = cfg['prefix']
    cat = wp_query(cfg, f"SELECT JSON_OBJECT('id', t.term_id) FROM {p}terms t JOIN {p}term_taxonomy tt ON tt.term_id = t.term_id "
                        f"AND tt.taxonomy = 'category' WHERE t.slug = '{category_slug}';")[0]['id']
    posts = wp_query(cfg, f"""
        SELECT JSON_OBJECT(
            'id', p.ID, 'status', p.post_status, 'title', p.post_title, 'name', p.post_name,
            'date_gmt', DATE_FORMAT(p.post_date_gmt, '%Y-%m-%d %H:%i:%s'),
            'modified_gmt', DATE_FORMAT(p.post_modified_gmt, '%Y-%m-%d %H:%i:%s'),
            'content', p.post_content,
            'thumbnail_id', (SELECT CAST(meta_value AS UNSIGNED) FROM {p}postmeta
                             WHERE post_id = p.ID AND meta_key = '_thumbnail_id' LIMIT 1),
            'tags', (SELECT JSON_ARRAYAGG(JSON_OBJECT('name', t.name, 'slug', t.slug))
                     FROM {p}term_relationships r2
                     JOIN {p}term_taxonomy tt2 ON tt2.term_taxonomy_id = r2.term_taxonomy_id AND tt2.taxonomy = 'post_tag'
                     JOIN {p}terms t ON t.term_id = tt2.term_id
                     WHERE r2.object_id = p.ID))
        FROM {p}posts p
        JOIN {p}term_relationships r ON r.object_id = p.ID
        JOIN {p}term_taxonomy tt ON tt.term_taxonomy_id = r.term_taxonomy_id AND tt.taxonomy = 'category' AND tt.term_id = {cat}
        WHERE p.post_type = 'post' AND p.post_status IN ('publish', 'future', 'pending', 'draft', 'private')
        ORDER BY p.post_date, p.ID;""")
    attachments = {}
    for row in wp_query(cfg, f"""
        SELECT JSON_OBJECT('id', p.ID, 'file', MAX(CASE WHEN m.meta_key = '_wp_attached_file' THEN m.meta_value END))
        FROM {p}posts p LEFT JOIN {p}postmeta m ON m.post_id = p.ID AND m.meta_key = '_wp_attached_file'
        WHERE p.post_type = 'attachment' GROUP BY p.ID;"""):
        attachments[row['id']] = row['file']
    return cat, posts, attachments


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('--wp-config', default='/var/www/livemuseum-blog/public/wp-config.php')
    ap.add_argument('--category', default='explorer')
    ap.add_argument('--site-url', default='https://livemuseum.it', help='Base of the legacy post URLs')
    ap.add_argument('--out', default=os.path.join(REPO, 'platform/plugins/quivi/poi/updates/data/wp_explorer_stories.json'))
    ap.add_argument('--media-out', default=os.path.join(REPO, 'platform/storage/temp/wp-explorer-media'))
    ap.add_argument('--report', default=os.path.join(HERE, 'report.md'))
    ap.add_argument('--no-media', action='store_true', help='Do not (re)copy the images into --media-out')
    ap.add_argument('--uploads-url', help='Read the images from this URL (e.g. https://mag.livemuseum.it/wp-content/uploads) '
                                          'instead of the local uploads folder: nothing is copied, --manifest lists them '
                                          'for upload_media.php, which streams them to S3')
    ap.add_argument('--manifest', default=os.path.join(REPO, 'platform/storage/temp/wp-explorer-media.json'))
    ap.add_argument('--platform-mysql', default="docker exec -i mysql-lm sh -c 'mysql -uroot -p\"$MYSQL_ROOT_PASSWORD\" "
                                                "--default-character-set=utf8mb4 livemuseum_dev -N -B --raw 2>/dev/null'",
                    help='Shell command reading SQL from stdin on the platform database')
    args = ap.parse_args()

    cfg = read_wp_config(args.wp_config)
    category_id, posts, attachments = load_posts(cfg, args.category)
    overrides = {k: v for k, v in json.load(open(os.path.join(HERE, 'poi_overrides.json'))).items() if not k.startswith('_')}
    matcher = PoiMatcher(['bash', '-c', args.platform_mysql])

    stories, copies, used_slugs = [], {}, set()
    for post in posts:
        title = html.unescape(post['title']).strip()
        slug = post['name'] if post['name'] and not post['name'].startswith('__') else slugify(title)
        slug = slugify(slug) or f"post-{post['id']}"
        base, n = slug, 2
        while slug in used_slugs:
            slug, n = f'{base}-{n}', n + 1
        used_slugs.add(slug)

        files = {}  # media file name -> source path, for this story

        def media(attachment_id, src_url, slug=slug, files=files):
            relative = None
            if attachment_id and attachments.get(int(attachment_id)):
                relative = attachments[int(attachment_id)]
            elif src_url:
                m = re.search(r'/wp-content/uploads/(.+?)(?:\?.*)?$', src_url)
                relative = m.group(1) if m else None
            if not relative:
                raise FileNotFoundError(f"post {post['id']}: image {attachment_id} {src_url}")
            if args.uploads_url:
                # Remote source: same file name as the local one, so the media paths don't change
                path = args.uploads_url.rstrip('/') + '/' + '/'.join(quote(part) for part in relative.split('/'))
            else:
                path = os.path.join(cfg['uploads'], relative)
                if not os.path.exists(path):
                    raise FileNotFoundError(f"post {post['id']}: image {attachment_id} {src_url} "
                                            f"(no local uploads folder? use --uploads-url)")
            name = media_filename(relative)
            stem, ext = os.path.splitext(name)
            k = 2
            while name in files and files[name] != path:
                name, k = f'{stem}-{k}{ext}', k + 1
            files[name] = path
            return f'/stories/{slug}/{name}'

        conv = PostConverter(post, media).convert().result()
        # WordPress "immagine in evidenza": the image of cards and lists, often not the cover
        featured = media(post['thumbnail_id'], None) if post.get('thumbnail_id') and attachments.get(post['thumbnail_id']) else None
        for name, path in files.items():
            copies[f'stories/{slug}/{name}'] = path

        status = post['status']
        published = status == 'publish'
        stories.append({
            'wp_id': post['id'],
            'wp_status': status,
            'legacy_url': f"{args.site_url}/blog/{post['name']}/" if published and post['name'] else None,
            'title': title,
            'slug': slug,
            'author': conv['author'],
            'abstract': conv['abstract'],
            'cover_image': conv['cover_image'],
            'cover_caption': conv['cover_caption'],
            'featured_image': featured,
            'content': conv['content'],
            'sources': conv['sources'],
            'photo_sources': conv['photo_sources'],
            'tags': [{'name': html.unescape(t['name']), 'slug': t['slug']} for t in (post['tags'] or [])],
            'is_published': published,
            'published_at': wp_datetime(post['date_gmt']) if published else None,
            'created_at': wp_datetime(post['date_gmt']) or wp_datetime(post['modified_gmt']),
            'updated_at': wp_datetime(post['modified_gmt']),
            'place': conv['place'],
            'poi_data': conv['poi_data'],
            'warnings': conv['warnings'],
        })

    # --------------------------------------------------------- POI matching
    for story in stories:
        key = str(story['wp_id'])
        candidates = matcher.match(story['place'], story['title'])
        best = candidates[0] if candidates else None
        story['_candidates'] = candidates[:3]
        if key in overrides:
            story['_poi_id'], story['_match'] = overrides[key]['poi_id'], 'manuale: ' + overrides[key]['reason']
        elif best and best['similarity'] >= AUTO_MIN_SIMILARITY and best['score'] >= AUTO_MIN_SCORE \
                and (best['distance_m'] is None or best['distance_m'] <= AUTO_MAX_DISTANCE_M):
            dist = f", {best['distance_m']} m" if best['distance_m'] is not None else ''
            story['_poi_id'], story['_match'] = best['poi']['id'], f"automatico (somiglianza {best['similarity']:.2f}{dist})"
        else:
            story['_poi_id'], story['_match'] = None, 'nessun POI abbastanza simile'

    # One sheet per POI: the published post (then the most recent) keeps it
    by_poi = {}
    for story in stories:
        if story['_poi_id']:
            by_poi.setdefault(story['_poi_id'], []).append(story)
    for poi_id, group in by_poi.items():
        group.sort(key=lambda s: (STATUS_RANK.get(s['wp_status'], 0), s['created_at'] or ''), reverse=True)
        for other in group[1:]:
            other['_poi_id'] = None
            other['_match'] = f"stesso luogo del post {group[0]['wp_id']} ({group[0]['wp_status']}), che ha il POI"

    ids = sorted({s['_poi_id'] for s in stories if s['_poi_id']})
    pois = {}
    if ids:
        for row in matcher.query(
            "SELECT JSON_OBJECT('id', id, 'title', title, 'city', city, 'id_opendata', id_opendata, 'dedupe_key', dedupe_key, "
            "'website', website, 'phone', phone, 'email', email, 'tickets_info', tickets_info, 'booking_info', booking_info, "
            "'address', address) FROM quivi_poi_pois WHERE id IN (" + ','.join(map(str, ids)) + ');'
        ):
            pois[row['id']] = row
    for story in stories:
        poi = pois.get(story['_poi_id'])
        story['poi'] = {
            'id_opendata': poi['id_opendata'], 'dedupe_key': poi['dedupe_key'],
            'title': poi['title'], 'city': poi['city'], 'local_id': poi['id'],
        } if poi else None
        story['poi_match'] = story['_match']

    # ---------------------------------------------------------------- media
    if args.uploads_url:
        with open(args.manifest, 'w', encoding='utf-8') as fh:
            json.dump({'source': args.uploads_url, 'files': copies}, fh, ensure_ascii=False, indent=1)
    elif not args.no_media and os.path.isdir(args.media_out):
        shutil.rmtree(args.media_out)
    for dest, src in ({} if args.no_media or args.uploads_url else copies).items():
        target = os.path.join(args.media_out, dest)
        os.makedirs(os.path.dirname(target), exist_ok=True)
        shutil.copy2(src, target)

    # ----------------------------------------------------------------- data
    data = {
        'generated_at': datetime.datetime.now(datetime.timezone.utc).strftime('%Y-%m-%d %H:%M:%S'),
        'source': f"WordPress {cfg['DB_NAME']}, category '{args.category}' ({category_id})",
        'media_root': '/stories',
        'stories': [{k: v for k, v in s.items() if not k.startswith('_') and k not in ('place', 'warnings')} for s in stories],
    }
    os.makedirs(os.path.dirname(args.out), exist_ok=True)
    with open(args.out, 'w', encoding='utf-8') as fh:
        json.dump(data, fh, ensure_ascii=False, indent=1)
        fh.write('\n')

    write_report(args.report, stories, pois, copies, args)
    print(f"{len(stories)} stories, {sum(1 for s in stories if s['poi'])} with POI, {len(copies)} images "
          f"{size_note(copies)} -> {args.out}")


# ---------------------------------------------------------------------- report

POI_FIELDS = ['website', 'phone', 'email', 'tickets_info', 'booking_info', 'address']
# Must match Quivi\Poi\Updates\ImportWpExplorerStories: a POI value that is only a
# price ("12,00") is replaced by the blog's description of tickets/booking.
REPLACEABLE_FIELDS = ('tickets_info', 'booking_info')
PLACEHOLDER_RE = re.compile(r'^[\s\d.,€$-]*$')


def replaced_by_blog(field, current):
    return not (current or '').strip() or (field in REPLACEABLE_FIELDS and PLACEHOLDER_RE.match(current))


def write_report(path, stories, pois, copies, args):
    lines = ['# Import schede Explorer dal blog WordPress', '',
             f"Generato il {datetime.date.today().isoformat()} da `tools/wp-explorer-export/export.py`. "
             'Per ogni post: la scheda creata e il POI associato. I POI scelti a mano sono in `poi_overrides.json`.', '']
    published = sum(1 for s in stories if s['is_published'])
    with_poi = sum(1 for s in stories if s['poi'])
    lines += [f"- Post importati: **{len(stories)}** ({published} pubblicati, {len(stories) - published} bozze o in revisione)",
              f"- Con POI: **{with_poi}**, senza POI: **{len(stories) - with_poi}**",
              f"- Immagini: **{len(copies)}**{size_note(copies)}", '']

    # Place data already on the POI with a different value: not overwritten by the migration
    conflicts = []
    for s in stories:
        poi = pois.get(s['poi']['local_id']) if s['poi'] else None
        if not poi:
            continue
        for field in POI_FIELDS:
            new, old = s['poi_data'].get(field), poi.get(field)
            if new and old and str(new).strip() != str(old).strip() and not replaced_by_blog(field, str(old)):
                conflicts.append((s, field, old, new))
    lines += ['## Abbinamento ai POI', '', '| Post | Stato | Titolo | Luogo nel post | POI | Come |', '|---|---|---|---|---|---|']
    for s in stories:
        place = ', '.join(filter(None, [s['place'].get('name'), s['place'].get('city')])) or '—'
        poi = f"#{s['poi']['local_id']} {s['poi']['title']} ({s['poi']['city'] or '—'})" if s['poi'] else '—'
        lines.append(f"| {s['wp_id']} | {s['wp_status']} | {s['title'].replace('|', '/')} | {place.replace('|', '/')} | "
                     f"{poi.replace('|', '/')} | {s['poi_match'].replace('|', '/')} |")
    lines += ['', '## Dati del luogo già presenti sul POI con un valore diverso', '',
              'La migrazione scrive i dati del blog sul POI così: link, social, giorni e orari di apertura e visita guidata '
              'sempre (sono campi nuovi, vuoti); biglietti e prenotazione anche quando sul POI c\'è solo un prezzo (es. "12,00"); '
              'sito web, telefono, email e indirizzo solo se vuoti. Qui sotto i valori del blog **non** applicati perché il POI '
              'ne ha già uno diverso: da rivedere a mano se serve.', '']
    if conflicts:
        lines += ['| Post | POI | Campo | Valore sul POI | Valore nel blog |', '|---|---|---|---|---|']
        for s, field, old, new in conflicts:
            fmt = lambda v: str(v).replace('\n', ' ').replace('|', '/')[:120]
            lines.append(f"| {s['wp_id']} | #{s['poi']['local_id']} | {field} | {fmt(old)} | {fmt(new)} |")
    else:
        lines.append('Nessuno.')
    warnings = [(s['wp_id'], w) for s in stories for w in s['warnings']]
    if warnings:
        lines += ['', '## Avvisi di conversione', ''] + [f'- post {pid}: {w}' for pid, w in warnings]
    open(path, 'w', encoding='utf-8').write('\n'.join(lines) + '\n')


if __name__ == '__main__':
    main()
