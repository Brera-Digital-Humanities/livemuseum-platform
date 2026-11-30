<?php namespace Quivi\Poi\Classes;

/**
 * App POI categories (category_app column). Shared by the API (routes.php,
 * lmPoiCategoryDefinitions) and the CSV import, which only accepts these names.
 */
class PoiCategories
{
    const DEFAULT_NAME = 'Altro';

    const DEFINITIONS = [
        'Monumento' => ['id' => 1, 'name_en' => 'Monument', 'name_it' => 'Monumento'],
        'Museo' => ['id' => 2, 'name_en' => 'Museum', 'name_it' => 'Museo'],
        'Sito Archeologico' => ['id' => 3, 'name_en' => 'Archaeological Site', 'name_it' => 'Sito Archeologico'],
        'Galleria' => ['id' => 4, 'name_en' => 'Gallery', 'name_it' => 'Galleria'],
        'Chiesa' => ['id' => 5, 'name_en' => 'Church', 'name_it' => 'Chiesa'],
        'Palazzo' => ['id' => 6, 'name_en' => 'Palace', 'name_it' => 'Palazzo'],
        'Architettura Civile' => ['id' => 7, 'name_en' => 'Civil Architecture', 'name_it' => 'Architettura Civile'],
        'Villa' => ['id' => 8, 'name_en' => 'Villa', 'name_it' => 'Villa'],
        'Architettura Fortificata' => ['id' => 9, 'name_en' => 'Fortified Architecture', 'name_it' => 'Architettura Fortificata'],
        'Infrastruttura Storica' => ['id' => 10, 'name_en' => 'Historic Infrastructure', 'name_it' => 'Infrastruttura Storica'],
        'Teatro' => ['id' => 11, 'name_en' => 'Theatre', 'name_it' => 'Teatro'],
        'Giardino Storico' => ['id' => 12, 'name_en' => 'Historic Garden', 'name_it' => 'Giardino Storico'],
        'Archivio' => ['id' => 13, 'name_en' => 'Archive', 'name_it' => 'Archivio'],
        'Biblioteca' => ['id' => 14, 'name_en' => 'Library', 'name_it' => 'Biblioteca'],
        'Sito UNESCO' => ['id' => 15, 'name_en' => 'UNESCO Site', 'name_it' => 'Sito UNESCO'],
        'Accademia' => ['id' => 16, 'name_en' => 'Academy', 'name_it' => 'Accademia'],
        'Altro' => ['id' => 99, 'name_en' => 'Other', 'name_it' => 'Altro'],
    ];

    /**
     * Canonical category name for $value (case-insensitive), or null if unknown.
     */
    public static function canonicalName($value)
    {
        $value = trim((string) $value);

        foreach (array_keys(self::DEFINITIONS) as $name) {
            if (strcasecmp($name, $value) === 0) {
                return $name;
            }
        }

        return null;
    }

    public static function names()
    {
        return array_keys(self::DEFINITIONS);
    }
}
