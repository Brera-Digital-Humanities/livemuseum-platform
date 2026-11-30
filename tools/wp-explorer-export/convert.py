"""
Conversion of a WordPress "Explorer" post (Gutenberg blocks) into a LiveMuseum
editorial sheet (Quivi\\Poi\\Models\\Story) plus the data that belongs to its POI.

Mapping (see models/story/blocks.yaml for the target block types):
- first image (or first image of a gallery/columns) -> cover_image + cover_caption
- intro paragraph before <!--more--> "Name // City // Province // Region // text"
  -> abstract = text; name/city/... -> place (used to find the POI)
- h2 -> heading, h3 -> subheading, h4 "di Nome" -> author, h6 "info" -> dropped
- paragraphs -> paragraph (consecutive ones merged, HTML cleaned)
- image -> image; gallery and columns of images -> gallery
  (captions that look like credits, e.g. "@user" / "Credits X", -> credit)
- quote -> quote
- "Fonti" / "Fonti fotografiche" paragraphs -> sources / photo_sources
- info columns (map screenshot + Sito Ufficiale, Social, Siti correlati,
  Collegamenti esterni, Indirizzo, Naviga) -> POI data, not in the sheet
- html/table blocks with opening days, hours, tickets... -> POI data
- spacer, more, buttons, code -> dropped
- columns/groups used as containers -> flattened
"""
import html as htmllib
import re
import warnings
from urllib.parse import unquote

from bs4 import BeautifulSoup, MarkupResemblesLocatorWarning

warnings.filterwarnings('ignore', category=MarkupResemblesLocatorWarning)

from gutenberg import parse_blocks

INFO_LABELS = {
    'sito ufficiale': 'website',
    'social': 'social',
    'social correlati': 'social',
    'siti correlati': 'related',
    'collegamenti esterni': 'external',
    'indirizzo': 'address',
    'luogo': 'address',
    'orari': 'opening_hours_info',
    'sito acquisto biglietti': 'tickets_info',
}

# Rows of the "practical info" tables, matched by prefix of the label
TABLE_LABELS = [
    ('giorni di apertura', 'opening_days_info'),
    ('giorni di visita', 'opening_days_info'),
    ('calendario visite', 'opening_days_info'),
    ('orari di apertura', 'opening_hours_info'),
    ('orari di visita', 'opening_hours_info'),
    ('orari', 'opening_hours_info'),
    ('biglietti', 'tickets_info'),
    ('costo', 'tickets_info'),
    ('prenotazione', 'booking_info'),
    ('visita guidata', 'guided_tour_info'),
    ('visite guidate', 'guided_tour_info'),
    ('telefono', 'phone'),
    ('e-mail', 'email'),
    ('email', 'email'),
]

SOCIAL_NETWORKS = [
    ('instagram.', 'instagram'), ('facebook.', 'facebook'), ('fb.com', 'facebook'),
    ('twitter.', 'x'), ('x.com', 'x'), ('youtube.', 'youtube'), ('youtu.be', 'youtube'),
    ('tiktok.', 'tiktok'), ('linkedin.', 'linkedin'), ('threads.', 'threads'),
]

CREDIT_RE = re.compile(r'^\s*(@|cred\w*\b|foto\b|ph\.?\s|photo\b|©)', re.I)
NOT_A_NAME = {'licenza', 'creative', 'commons', 'courtesy', 'dettaglio', 'interno', 'esterno'}

ALLOWED_TAGS = {'p', 'br', 'strong', 'em', 'u', 'a', 'ul', 'ol', 'li', 'sub', 'sup'}
RENAMED_TAGS = {'b': 'strong', 'i': 'em'}


# ---------------------------------------------------------------- text helpers

def squash(text):
    return re.sub(r'\s+', ' ', (text or '').replace('\xa0', ' ')).strip()


def plain_text(fragment):
    """Text of an HTML fragment, <br> as newline, no spaces added around inline tags."""
    fragment = re.sub(r'<br\s*/?>', '\n', fragment or '', flags=re.I)
    text = BeautifulSoup(fragment, 'html.parser').get_text('')
    lines = [squash(line) for line in text.split('\n')]
    return '\n'.join(line for line in lines if line).strip()


def clean_html(fragment):
    """Rich text limited to what the backend editor produces: p, br, strong, em, u, a, lists."""
    soup = BeautifulSoup(fragment or '', 'html.parser')
    for tag in list(soup.find_all(True)):
        if tag.parent is None and tag is not soup:
            continue
        name = RENAMED_TAGS.get(tag.name, tag.name)
        if name not in ALLOWED_TAGS:
            tag.unwrap()
            continue
        tag.name = name
        href = tag.get('href') if name == 'a' else None
        tag.attrs = {}
        if name == 'a':
            if not tag.get_text(strip=True):
                tag.decompose()
            elif not href:
                tag.unwrap()
            else:
                tag['href'] = href.strip()
    out = str(soup).replace('\xa0', ' ')
    out = re.sub(r'<br\s*/?>', '<br>', out)
    out = re.sub(r'[ \t\r\n]+', ' ', out)
    out = re.sub(r'(\s*<br>\s*)+</p>', '</p>', out)
    out = re.sub(r'<p>(\s*<br>\s*)+', '<p>', out)
    out = re.sub(r'\s+</p>', '</p>', out)
    out = re.sub(r'<p>\s+', '<p>', out)
    out = re.sub(r'<p>\s*</p>', '', out)
    return out.strip() or None


def as_paragraph_html(fragment):
    fragment = (fragment or '').strip()
    if not re.match(r'^<(p|ul|ol)\b', fragment, re.I):
        fragment = '<p>' + fragment + '</p>'
    return clean_html(fragment)


KNOWN_TLDS = ('it', 'com', 'org', 'net', 'eu', 'info', 'gov', 'edu', 'int', 'museum', 'art', 'travel', 'ch', 'fr', 'de', 'uk', 'va', 'sm')


def looks_like_url(token):
    """URL or bare domain with a known TLD ("lucia.caligara" is an Instagram handle, not a site)."""
    token = token.strip().strip('.,;')
    if re.match(r'^(https?://|www\.)\S+$', token, re.I):
        return True
    m = re.match(r'^[\w-]+(?:\.[\w-]+)*\.([a-z]{2,})(/\S*)?$', token, re.I)
    return bool(m and m.group(1).lower() in KNOWN_TLDS)


def normalize_url(token):
    token = token.strip().strip(',;')
    if not re.match(r'^https?://', token, re.I):
        token = 'https://' + token
    return token


def social_network(url):
    lower = url.lower()
    for needle, network in SOCIAL_NETWORKS:
        if needle in lower:
            return network
    return 'other'


def maps_coordinates(url):
    """Coordinates of a Google Maps link (place pin preferred over the viewport centre)."""
    url = unquote(htmllib.unescape(url or ''))
    for pattern in (r'!3d(-?\d+\.\d+)!4d(-?\d+\.\d+)', r'[?&]q=(-?\d+\.\d+),\s*(-?\d+\.\d+)', r'@(-?\d+\.\d+),(-?\d+\.\d+)'):
        m = re.search(pattern, url)
        if m:
            return float(m.group(1)), float(m.group(2))
    return None


def is_credit(text):
    """Gallery captions that are just the photo credit: "@user", "Credits X", "Mario Rossi ©"."""
    text = squash(text)
    if not text:
        return False
    if CREDIT_RE.match(text) or re.fullmatch(r'@?[\w.\-]+', text) or ('@' in text and len(text.split()) <= 6):
        return True
    # A person's name: 2-4 capitalised words, optional "©", no articles/prepositions
    words = text.replace('©', '').split()
    return (2 <= len(words) <= 4
            and all(re.fullmatch(r"[A-ZÀ-Ý][\w'’.\-]*", w) for w in words)
            and not any(w.lower() in NOT_A_NAME for w in words))


# ------------------------------------------------------------------- converter

class PostConverter:
    """
    Converts one post. `media` is a callable (attachment_id, src_url) -> media path
    ("/stories/<slug>/<file>") that also registers the file to copy.
    """

    def __init__(self, post, media):
        self.post = post
        self.media = media
        self.blocks = []          # story content blocks (repeater format)
        self.poi = {}             # data for the POI
        self.place = {}           # name/city/province/region/lat/lng, to find the POI
        self.sources = []
        self.photo_sources = []
        self.author = None
        self.abstract = None
        self.cover_image = None
        self.cover_caption = None
        self.warnings = []

    # ---------------------------------------------------------------- entry
    def convert(self):
        blocks = [b for b in parse_blocks(self.post['content']) if b['name']]
        more_index = next((i for i, b in enumerate(blocks) if b['name'] == 'more'), None)

        # Cover: first media block at the top
        if blocks and blocks[0]['name'] in ('image', 'gallery', 'columns'):
            images = self.collect_images(blocks[0])
            if images:
                cover = images.pop(0)
                self.cover_image = cover['image']
                self.cover_caption = cover['caption_html']
                if images:
                    self.add_gallery(images, len(images))
                blocks = blocks[1:]
                if more_index is not None:
                    more_index -= 1

        # Abstract: the intro paragraph before <!--more-->
        if more_index is not None and more_index >= 1 and blocks[0]['name'] == 'paragraph' and more_index == 1:
            self.parse_intro(blocks[0])
            blocks = blocks[1:]

        self.convert_list(blocks)
        self.flush()
        return self

    # --------------------------------------------------------------- blocks
    def convert_list(self, blocks):
        for b in blocks:
            if b['name']:
                self.convert_block(b)

    def convert_block(self, b):
        name = b['name']
        if name == 'paragraph':
            self.paragraph(b)
        elif name == 'heading':
            self.heading(b)
        elif name == 'image':
            images = self.collect_images(b)
            if images:
                img = images[0]
                self.push({'_group': 'image', 'image': img['image'], 'size': img['size'], 'alt': img['alt'], 'caption': img['caption_html']})
        elif name == 'gallery':
            images = self.collect_images(b)
            if images:
                self.add_gallery(images, int(b['attrs'].get('columns') or min(3, len(images))))
        elif name == 'columns':
            self.columns(b)
        elif name in ('group', 'column'):
            self.convert_list(b['inner'])
        elif name == 'quote':
            soup = BeautifulSoup(b['html'], 'html.parser')
            cite = soup.find('cite')
            cite_text = plain_text(cite.decode_contents()) if cite else None
            if cite:
                cite.decompose()
            text = plain_text(soup.decode_contents())
            if text:
                self.push({'_group': 'quote', 'text': text, 'cite': cite_text})
        elif name == 'html':
            if '<table' in b['html'].lower():
                self.practical_table(b['html'])
            elif plain_text(b['html']):
                self.warnings.append('html block ignored: ' + plain_text(b['html'])[:80])
        elif name == 'table':
            self.practical_table(b['html'])
        elif name in ('spacer', 'more', 'buttons', 'button', 'code', 'separator'):
            pass
        else:
            self.warnings.append('unknown block ignored: ' + name)

    def push(self, block):
        if block['_group'] == 'paragraph' and self.blocks and self.blocks[-1]['_group'] == 'paragraph':
            self.blocks[-1]['text'] += block['text']
        else:
            self.blocks.append(block)

    def flush(self):
        pass

    # ------------------------------------------------------------ paragraph
    def paragraph(self, b):
        label, rest_html = self.split_label(b['html'])
        if label in ('fonti', 'fonte'):
            self.sources.extend(self.parse_links(rest_html))
            return
        if label in ('fonti fotografiche', 'fonte fotografica', 'crediti fotografici'):
            self.photo_sources.extend(self.parse_links(rest_html))
            return
        if label in INFO_LABELS:
            self.info_value(INFO_LABELS[label], rest_html)
            return
        text = as_paragraph_html(b['html'])
        if text:
            self.push({'_group': 'paragraph', 'text': text})

    def heading(self, b):
        level = int(b['attrs'].get('level', 2))
        text = squash(plain_text(b['html']))
        if not text:
            return
        if level == 6:
            return  # "info" marker of the POI data section
        if level == 4 and re.match(r'^di\s+', text, re.I):
            self.author = re.sub(r'^di\s+', '', text, flags=re.I).strip()
            return
        self.push({'_group': 'heading' if level <= 2 else 'subheading', 'text': text})

    # --------------------------------------------------------------- media
    def collect_images(self, b):
        """[{image, caption_html, caption_text, alt, size, links}] of an image/gallery/columns block."""
        out = []
        if b['name'] == 'image':
            soup = BeautifulSoup(b['html'], 'html.parser')
            img = soup.find('img')
            if not img:
                return out
            m = re.search(r'wp-image-(\d+)', ' '.join(img.get('class', [])))
            aid = b['attrs'].get('id') or (int(m.group(1)) if m else None)
            cap = soup.find('figcaption')
            width = b['attrs'].get('width')
            size = 'full' if b['attrs'].get('align') in ('full', 'wide') else ('small' if isinstance(width, int) and width < 600 else 'standard')
            out.append(self.image_entry(aid, img, cap, size))
        elif b['name'] == 'gallery':
            nested = [x for x in b['inner'] if x['name'] == 'image']
            if nested:
                for x in nested:
                    out.extend(self.collect_images(x))
            else:
                soup = BeautifulSoup(b['html'], 'html.parser')
                for fig in soup.select('li.blocks-gallery-item figure') or soup.find_all('figure'):
                    img = fig.find('img')
                    if not img:
                        continue
                    did = img.get('data-id') or (re.search(r'wp-image-(\d+)', ' '.join(img.get('class', []))) or [None, None])[1]
                    out.append(self.image_entry(int(did) if did else None, img, fig.find('figcaption'), 'standard'))
        elif b['name'] in ('columns', 'column', 'group'):
            for x in b['inner']:
                if x['name']:
                    out.extend(self.collect_images(x))
        return out

    def image_entry(self, aid, img, cap, size):
        src = img.get('data-full-url') or img.get('src')
        caption_html = as_paragraph_html(cap.decode_contents()) if cap is not None and cap.get_text(strip=True) else None
        links = [a.get('href') for a in (cap.find_all('a') if cap is not None else []) if a.get('href') and a.get_text(strip=True)]
        return {
            'image': self.media(aid, src),
            'caption_html': caption_html,
            'caption_text': squash(plain_text(cap.decode_contents())) if caption_html else None,
            'links': links,
            'alt': squash(img.get('alt')) or None,
            'size': size,
        }

    def add_gallery(self, images, columns):
        items = []
        for img in images:
            credit = img['caption_text'] if img['caption_text'] and is_credit(img['caption_text']) else None
            items.append({
                'image': img['image'],
                'credit': credit,
                'credit_url': img['links'][0] if credit and len(img['links']) == 1 else None,
                'caption': None if credit else img['caption_html'],
                'alt': img['alt'],
            })
        self.push({'_group': 'gallery', 'columns': str(max(2, min(4, columns))), 'caption': None, 'images': items})

    def columns(self, b):
        if self.is_info_section(b):
            self.info_section(b)
            return
        cols = [c for c in b['inner'] if c['name'] == 'column']
        if len(cols) <= 1:
            self.convert_list(cols[0]['inner'] if cols else b['inner'])
            return
        media_only = all(
            all(x['name'] in ('image', 'gallery') or (x['name'] == 'paragraph' and not plain_text(x['html'])) for x in c['inner'] if x['name'])
            for c in cols
        )
        if media_only:
            images = self.collect_images(b)
            if images:
                self.add_gallery(images, len(images) if len(images) <= 4 else 3)
            return
        for c in cols:
            self.convert_list(c['inner'])

    # ------------------------------------------------------------ POI data
    def descendants(self, b):
        for x in b['inner']:
            if x['name']:
                yield x
                yield from self.descendants(x)

    def is_info_section(self, b):
        for x in self.descendants(b):
            if x['name'] == 'button' and 'naviga' in plain_text(x['html']).lower():
                return True
            if x['name'] == 'paragraph' and self.split_label(x['html'])[0] in INFO_LABELS:
                return True
        return False

    def info_section(self, b):
        for x in self.descendants(b):
            if x['name'] == 'paragraph':
                label, rest_html = self.split_label(x['html'])
                if label in INFO_LABELS:
                    self.info_value(INFO_LABELS[label], rest_html)
                elif label in ('fonti', 'fonte'):
                    self.sources.extend(self.parse_links(rest_html))
            elif x['name'] == 'button':
                a = BeautifulSoup(x['html'], 'html.parser').find('a')
                coords = maps_coordinates(a.get('href')) if a else None
                if coords and 'lat' not in self.place:
                    self.place['lat'], self.place['lng'] = coords
                    self.place['maps_url'] = htmllib.unescape(a.get('href'))
            elif x['name'] in ('html', 'table'):
                self.practical_table(x['html'])

    def info_value(self, field, rest_html):
        links = self.parse_links(rest_html)
        if field == 'website':
            if links and links[0]['url']:
                self.poi.setdefault('website', links[0]['url'])
        elif field == 'social':
            for link in links:
                if link['url']:
                    self.poi.setdefault('social_links', []).append({'network': social_network(link['url']), 'url': link['url']})
        elif field in ('related', 'external'):
            key = 'related_links' if field == 'related' else 'external_links'
            for link in links:
                if link['url']:
                    self.poi.setdefault(key, []).append({'label': link['label'] or link['url'], 'url': link['url']})
        elif field == 'address':
            text = squash(plain_text(rest_html).replace('\n', ', '))
            if text:
                self.poi.setdefault('address', text)
        else:
            text = plain_text(rest_html)
            if text:
                self.add_poi_text(field, text)

    def add_poi_text(self, field, text, label=None):
        line = (label + ': ' + text) if label else text
        if self.poi.get(field):
            self.poi[field] += '\n' + line
        else:
            self.poi[field] = line

    def practical_table(self, table_html):
        soup = BeautifulSoup(table_html, 'html.parser')
        for tr in soup.find_all('tr'):
            cells = tr.find_all(['td', 'th'])
            if len(cells) < 2:
                continue
            label = squash(plain_text(cells[0].decode_contents())).rstrip(':')
            value = plain_text(' '.join(c.decode_contents() for c in cells[1:]))
            if not label or not value:
                continue
            lower = label.lower()
            field = next((f for prefix, f in TABLE_LABELS if lower.startswith(prefix)), None)
            if field is None:
                self.add_poi_text('opening_hours_info', value, label)
                self.warnings.append('practical info row kept in opening_hours_info: ' + label)
                continue
            canonical = next(p for p, f in TABLE_LABELS if f == field)
            if field in ('phone', 'email'):
                first = value.split('\n')[0]
                first = re.sub(r'^(tel\.?|telefono|e-?mail)\s*:?\s*', '', first, flags=re.I).strip().rstrip(';')
                if field == 'phone' and '@' in first and not re.search(r'\d{5}', first):
                    field = 'email'  # e-mail written in the phone row
                self.poi.setdefault(field, first)
            else:
                # Variants ("Orari S. Messe") keep their label
                self.add_poi_text(field, value, None if lower.startswith(canonical) and len(lower) <= len(canonical) + 2 else label)

    # -------------------------------------------------------------- parsing
    def split_label(self, para_html):
        """('sito ufficiale', '<rest html>') for "<p><strong>Sito Ufficiale</strong><br>..." paragraphs."""
        inner = re.sub(r'^\s*<p[^>]*>|</p>\s*$', '', para_html.strip(), flags=re.I)
        text = plain_text(inner)
        first_line = text.split('\n', 1)[0] if text else ''
        label = re.sub(r'^[\s.\-–:]+|[\s:.]+$', '', first_line).lower()
        if label in INFO_LABELS or label in ('fonti', 'fonte', 'fonti fotografiche', 'fonte fotografica', 'crediti fotografici'):
            # remove the label (first text occurrence) from the html
            rest = re.sub(r'^(\s|<[^>]+>)*?' + re.escape(first_line.strip()).replace(r'\ ', r'\s*'), '', inner, count=1, flags=re.I | re.S)
            return label, rest
        # labels on the same line: "Fonti: a, b" / "Indirizzo Via Roma 1"
        for known in sorted(list(INFO_LABELS) + ['fonti fotografiche', 'fonti'], key=len, reverse=True):
            if re.match(r'^[\s.]*' + re.escape(known) + r'\b[\s:]*', text, re.I) and known in ('fonti fotografiche', 'fonti'):
                rest = re.sub(r'^(\s|<[^>]+>)*?' + re.escape(known) + r'[\s:]*', '', inner, count=1, flags=re.I | re.S)
                return known, rest
        return None, inner

    def parse_links(self, fragment):
        """[{label, url}] from anchors and from bare domains/URLs in the text."""
        soup = BeautifulSoup(fragment or '', 'html.parser')
        links = []
        for a in list(soup.find_all('a')):
            if a.decomposed:  # nested in an anchor already removed
                continue
            href = (a.get('href') or '').strip()
            label = squash(a.get_text(''))
            if href and label:
                links.append({'label': label, 'url': href})
            a.decompose()
        rest = plain_text(str(soup))
        for token in re.split(r'[\n;,]|\s{2,}|\s[–-]\s', rest):
            token = squash(token).strip('.;, ')
            if len(token) < 3:
                continue
            if looks_like_url(token):
                links.append({'label': token, 'url': normalize_url(token)})
            else:
                links.append({'label': token, 'url': None})
        return links

    def parse_intro(self, b):
        text = squash(plain_text(b['html']).replace('\n', ' '))
        parts = [p.strip() for p in text.split('//')]
        if len(parts) < 3:
            self.abstract = text or None
            return
        # "Name // City // [Province //] Region // text", or "... // Region - text"
        name, city, tail = parts[0], parts[1], parts[2:]
        last = tail[-1]
        m = re.match(r'^(.{2,40}?)\s+[–-]\s+(.*)$', last)
        if m and len(tail) <= 3:
            geo, description = tail[:-1] + [m.group(1)], m.group(2)
        elif len(tail) >= 2:
            geo, description = tail[:-1], last
        else:
            geo, description = tail, ''
        province, region = (geo[0], geo[1]) if len(geo) >= 2 else (None, geo[0] if geo else None)
        self.place.update({'name': name, 'city': city, 'province': province, 'region': region})
        self.abstract = description.strip(' -–') or None

    # --------------------------------------------------------------- result
    def result(self):
        return {
            'author': self.author,
            'abstract': self.abstract,
            'cover_image': self.cover_image,
            'cover_caption': self.cover_caption,
            'content': self.blocks,
            'sources': dedupe(self.sources),
            'photo_sources': dedupe(self.photo_sources),
            'poi_data': {k: (dedupe(v) if isinstance(v, list) else v) for k, v in self.poi.items()},
            'place': self.place,
            'warnings': self.warnings,
        }


def dedupe(items):
    seen, out = set(), []
    for item in items:
        key = repr(sorted(item.items())) if isinstance(item, dict) else item
        if key not in seen:
            seen.add(key)
            out.append(item)
    return out
