<?php namespace Quivi\Poi\Updates;

use Db;
use Schema;
use Winter\Storm\Database\Updates\Migration;

/**
 * CSV import batches (Quivi\Poi\Models\PoiImport) and the link from each POI to
 * the batch that created it, so a batch can be rolled back as a whole.
 */
class PoiImportsSchema extends Migration
{
    const POI_TABLE = 'quivi_poi_pois';
    const POI_INDEX = 'poi_import_index';

    public function up()
    {
        if (!Schema::hasTable('quivi_poi_imports')) {
            Schema::create('quivi_poi_imports', function ($table) {
                $table->engine = 'InnoDB';
                $table->increments('id')->unsigned();
                $table->string('source', 255);
                $table->string('delimiter', 8)->default('auto');
                $table->text('notes')->nullable();
                // running | completed | failed | rolled_back
                $table->string('status', 20)->default('running')->index();
                // Original CSV, kept on the local disk (storage/app/poi-imports) for
                // download and re-import: see PoiImport::storeFile().
                $table->string('file_name', 255)->nullable();
                $table->string('file_path', 512)->nullable();
                $table->string('encoding', 20)->nullable();
                $table->integer('rows_total')->unsigned()->default(0);
                $table->integer('created_count')->unsigned()->default(0);
                $table->integer('duplicate_count')->unsigned()->default(0);
                $table->integer('error_count')->unsigned()->default(0);
                $table->integer('warning_count')->unsigned()->default(0);
                $table->json('ignored_columns')->nullable();
                $table->mediumText('log')->nullable();
                $table->text('message')->nullable();
                $table->integer('reimport_of_id')->unsigned()->nullable();
                $table->integer('backend_user_id')->unsigned()->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamp('rolled_back_at')->nullable();
                $table->integer('rolled_back_by_id')->unsigned()->nullable();
                $table->integer('rolled_back_count')->unsigned()->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasColumn(self::POI_TABLE, 'import_id')) {
            Schema::table(self::POI_TABLE, function ($table) {
                $table->integer('import_id')->unsigned()->nullable()->after('imported_at');
            });
        }

        // import_id first: deleted_at-leading indexes are an optimizer trap on this
        // table (see poi_search_filter_indexes.php).
        if (!$this->indexExists(self::POI_TABLE, self::POI_INDEX)) {
            Db::statement('CREATE INDEX ' . self::POI_INDEX . ' ON ' . self::POI_TABLE . ' (import_id, deleted_at)');
        }
    }

    public function down()
    {
        if ($this->indexExists(self::POI_TABLE, self::POI_INDEX)) {
            Db::statement('DROP INDEX ' . self::POI_INDEX . ' ON ' . self::POI_TABLE);
        }

        if (Schema::hasColumn(self::POI_TABLE, 'import_id')) {
            Schema::table(self::POI_TABLE, function ($table) {
                $table->dropColumn('import_id');
            });
        }

        Schema::dropIfExists('quivi_poi_imports');
    }

    protected function indexExists($table, $index)
    {
        return Db::table('information_schema.statistics')
            ->where('table_schema', Db::getDatabaseName())
            ->where('table_name', $table)
            ->where('index_name', $index)
            ->exists();
    }
}
