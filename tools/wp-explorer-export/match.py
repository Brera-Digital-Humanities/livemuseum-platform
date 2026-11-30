"""
Finds the POI of a converted post in the platform database (quivi_poi_pois).

Candidates: POIs within ~2 km of the coordinates of the post's "Naviga" link,
plus FULLTEXT matches of the place name. Ranked by title similarity, with a
bonus for distance and same city. Only confident matches are kept.
"""
import json
import math
import re
import subprocess
import unicodedata
from difflib import SequenceMatcher

STOPWORDS = {
    'di', 'del', 'della', 'dello', 'dei', 'degli', 'delle', 'il', 'lo', 'la', 'i', 'gli', 'le', 'l',
    'e', 'ed', 'a', 'al', 'alla', 'in', 'nel', 'nella', 'da', 'dal', 'con', 'per', 'su', 'un', 'una',
    'tra', 'fra', 'sul', 'sulla', 'ai', 'agli', 'alle', 'd',
}
# Category words: they make every church look like every other church
GENERIC = {'chiesa', 'castello', 'villa', 'palazzo', 'museo', 'basilica', 'santuario', 'duomo', 'cattedrale',
           'abbazia', 'monastero', 'rocca', 'torre', 'parrocchiale', 'oratorio', 'convento', 'cappella', 'san',
           'santa', 'santo', 'ss', 'sant', 'giardino', 'giardini', 'parco', 'teatro', 'fortezza', 'forte'}


def normalize(text):
    text = unicodedata.normalize('NFKD', text or '').encode('ascii', 'ignore').decode().lower()
    return re.sub(r'[^a-z0-9]+', ' ', text).strip()


ABBREVIATIONS = {'s': 'san', 'ss': 'santi', 'sta': 'santa', 'sto': 'santo', 'b': 'beata', 'bv': 'beata vergine',
                 'm': 'maria', 'chiesa parrocchiale': 'chiesa'}


def tokens(text):
    words = []
    for t in normalize(text).split():
        words.extend(ABBREVIATIONS.get(t, t).split())
    return [t for t in words if t not in STOPWORDS]


def similarity(a, b):
    ta, tb = tokens(a), tokens(b)
    if not ta or not tb:
        return 0.0
    sa, sb = set(ta), set(tb)
    jaccard = len(sa & sb) / len(sa | sb)
    # distinctive words (not "chiesa", "san"...) shared
    da, db = sa - GENERIC, sb - GENERIC
    distinctive = len(da & db) / max(1, min(len(da), len(db))) if da and db else 0.0
    seq = SequenceMatcher(None, ' '.join(ta), ' '.join(tb)).ratio()
    return round(max(jaccard, seq * 0.9, distinctive * 0.95), 3)


def distance_m(lat1, lng1, lat2, lng2):
    r = 6371000
    p1, p2 = math.radians(lat1), math.radians(lat2)
    dp, dl = math.radians(lat2 - lat1), math.radians(lng2 - lng1)
    a = math.sin(dp / 2) ** 2 + math.cos(p1) * math.cos(p2) * math.sin(dl / 2) ** 2
    return 2 * r * math.asin(math.sqrt(a))


def sql_str(value):
    return "'" + str(value).replace('\\', '\\\\').replace("'", "''") + "'"


class PoiMatcher:
    def __init__(self, mysql_cmd):
        """mysql_cmd: argv that runs a query read from stdin against the platform DB."""
        self.mysql_cmd = mysql_cmd

    def query(self, sql):
        out = subprocess.run(self.mysql_cmd, input=sql, capture_output=True, text=True, check=True).stdout
        return [json.loads(line) for line in out.splitlines() if line.strip()]

    def candidates(self, place, title_name):
        cols = "JSON_OBJECT('id', id, 'title', title, 'city', city, 'province', province, 'lat', lat, 'lng', lng, " \
               "'id_opendata', id_opendata, 'dedupe_key', dedupe_key, 'category', category_app)"
        found = {}
        if place.get('lat') is not None:
            lat, lng = place['lat'], place['lng']
            sql = f"SELECT {cols} FROM quivi_poi_pois WHERE deleted_at IS NULL AND lat BETWEEN {lat - 0.018} AND {lat + 0.018} " \
                  f"AND lng BETWEEN {lng - 0.025} AND {lng + 0.025};"
            for row in self.query(sql):
                found[row['id']] = row
        for name in filter(None, {place.get('name'), title_name}):
            words = [w for w in normalize(name).split() if len(w) >= 3 and w not in STOPWORDS]
            if not words:
                continue
            against = ' '.join(words)
            city_filter = f" AND city = {sql_str(place['city'])}" if place.get('city') else ''
            sql = f"SELECT {cols} FROM quivi_poi_pois WHERE deleted_at IS NULL{city_filter} AND MATCH(title, city, province, region, category_app, fulladdress) " \
                  f"AGAINST({sql_str(against)} IN NATURAL LANGUAGE MODE) LIMIT 25;"
            for row in self.query(sql):
                found[row['id']] = row
        return list(found.values())

    def match(self, place, post_title):
        title_name = re.split(r'[:\-–,]', post_title)[0].strip()
        names = [n for n in (place.get('name'), title_name) if n]
        scored = []
        for poi in self.candidates(place, title_name):
            sim = max(similarity(n, poi['title']) for n in names) if names else 0.0
            dist = None
            if place.get('lat') is not None and poi['lat'] is not None:
                dist = distance_m(place['lat'], place['lng'], float(poi['lat']), float(poi['lng']))
            bonus = 0.0
            if dist is not None:
                bonus += 0.25 if dist < 150 else 0.15 if dist < 500 else 0.05 if dist < 2000 else 0
            if place.get('city') and normalize(place['city']) == normalize(poi['city']):
                bonus += 0.1
            scored.append({'poi': poi, 'similarity': sim, 'distance_m': round(dist) if dist is not None else None,
                           'score': round(sim + bonus, 3)})
        # Deterministic: equal candidates (e.g. the same villa in two open data sources) -> lowest id
        scored.sort(key=lambda c: (-c['score'], c['distance_m'] if c['distance_m'] is not None else 1e9, c['poi']['id']))
        return scored
