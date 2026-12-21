<?php namespace Quivi\Poi\Updates;

use Schema;
use Winter\Storm\Database\Updates\Migration;

/**
 * POIs proposed by the users (Quivi\Poi\Models\PoiSubmission): drafts, proposals
 * waiting for the review and their outcome. The POI is created on approval.
 */
class PoiSubmissionsSchema extends Migration
{
    public function up()
    {
        if (Schema::hasTable('quivi_poi_submissions')) {
            return;
        }

        Schema::create('quivi_poi_submissions', function ($table) {
            $table->engine = 'InnoDB';
            $table->increments('id');
            // Null: sent without logging in (POST /api/v1/pois/create)
            $table->unsignedInteger('user_id')->nullable();
            $table->string('status', 20)->default('draft');

            // Same types as quivi_poi_pois. All nullable: a draft can be incomplete.
            $table->string('title')->nullable();
            $table->string('category')->nullable();
            $table->string('scheda_type', 45)->default('base');
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->string('fulladdress')->nullable();
            $table->string('address')->nullable();
            $table->string('city')->nullable();
            $table->string('province')->nullable();
            $table->string('region')->nullable();
            $table->string('zipcode', 45)->nullable();
            $table->text('descr')->nullable();
            $table->text('image_url')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('website', 512)->nullable();
            $table->text('tickets_info')->nullable();
            $table->text('booking_info')->nullable();
            $table->string('source_url', 512)->nullable();
            $table->string('license')->nullable();

            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->unsignedInteger('reviewed_by_id')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->unsignedInteger('poi_id')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status'], 'quivi_poi_submissions_user_index');
            $table->index(['status', 'submitted_at'], 'quivi_poi_submissions_status_index');
            $table->index('poi_id', 'quivi_poi_submissions_poi_index');
        });
    }

    public function down()
    {
        Schema::dropIfExists('quivi_poi_submissions');
    }
}
