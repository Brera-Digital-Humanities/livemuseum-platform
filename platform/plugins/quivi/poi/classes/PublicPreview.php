<?php namespace Quivi\Poi\Classes;

use Quivi\Poi\Models\Poi;

/**
 * Preview of a POI on the public site, draft editorial sheet included:
 * FRONTEND_URL/places/{id}-{slug}?preview_key=...
 *
 * The site passes preview_key to GET /api/v1/pois/{id|slug}/view, which returns the
 * unpublished content only when the key is the one of that POI.
 */
class PublicPreview
{
    const PARAM = 'preview_key';

    /**
     * Null when FRONTEND_URL is not set.
     */
    public static function url(Poi $poi)
    {
        $frontend = rtrim(trim((string) env('FRONTEND_URL')), '/');
        if ($frontend === '') {
            return null;
        }

        $slug = Poi::publicSlug($poi);

        return $frontend . '/places/' . rawurlencode(static::pathSlug($poi->id, $slug))
            . '?' . self::PARAM . '=' . static::key($poi->id, $slug);
    }

    /**
     * MD5 of the slug in the public URL (id included: thousands of POIs share the same
     * slug, e.g. "chiesa-di-san-rocco") signed with our internal key. Changing the slug
     * or PREVIEW_SECRET invalidates the links already sent.
     */
    public static function key($poiId, $slug)
    {
        return hash_hmac('md5', static::pathSlug($poiId, $slug), static::secret());
    }

    /**
     * @param mixed $key As received from the request
     */
    public static function isValid($key, $poiId, $slug)
    {
        return is_string($key)
            && static::secret() !== ''
            && hash_equals(static::key($poiId, $slug), strtolower($key));
    }

    protected static function pathSlug($poiId, $slug)
    {
        return (int) $poiId . '-' . $slug;
    }

    protected static function secret()
    {
        return (string) (env('PREVIEW_SECRET') ?: env('APP_KEY'));
    }
}
