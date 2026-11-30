<?php namespace Quivi\Poi\Updates;

use Db;
use Winter\Storm\Database\Updates\Migration;

/**
 * Indexes for the backend advanced filters (region → province → city,
 * category → type) and for the DISTINCT queries behind their options.
 *
 * deleted_at is never the leading column: the SoftDelete scope adds
 * "deleted_at IS NULL" to every query and MySQL underestimates the cost of a ref
 * on it (every row matches), picking it over the selective column and then
 * reading each row of the large table. Trailing, it keeps COUNT(*) on filtered
 * lists index-only. The region index is kept narrow for the same reason: with
 * wider entries the optimizer still prefers the deleted_at ref.
 *
 * Also covers filtering by region, whose single-column index declared in
 * poi_performance_indexes.php was never created.
 */
class PoiSearchFilterIndexes extends Migration
{
    private $indexes = [
        'poi_filter_region_index'    => '(region, deleted_at)',
        'poi_filter_geo_index'       => '(region, province, city)',
        'poi_filter_province_index'  => '(province, city, deleted_at)',
        'poi_filter_category_index'  => '(category_app, type, deleted_at)',
    ];

    public function up()
    {
        foreach ($this->indexes as $name => $columns) {
            if (!$this->indexExists($name)) {
                Db::statement("CREATE INDEX {$name} ON quivi_poi_pois {$columns}");
            }
        }
    }

    public function down()
    {
        foreach (array_keys($this->indexes) as $name) {
            if ($this->indexExists($name)) {
                Db::statement("DROP INDEX {$name} ON quivi_poi_pois");
            }
        }
    }

    private function indexExists($index)
    {
        return Db::table('information_schema.statistics')
            ->where('table_schema', Db::getDatabaseName())
            ->where('table_name', 'quivi_poi_pois')
            ->where('index_name', $index)
            ->exists();
    }
}
