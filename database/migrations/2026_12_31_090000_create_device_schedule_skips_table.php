<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per single feeding occurrence that was temporarily disabled
     * ("skip once"). The PetKit cloud exposes this as removeDailyFeed /
     * restoreDailyFeed and reflects it in the device's `feed` payload's
     * `latest[]` array: the skipped occurrence is replaced by the schedule
     * item's next non-skipped occurrence, while `schedule[]` stays untouched
     * so future days keep firing.
     *
     * Keyed by the wire-level item id and time (not the
     * device_schedule_items row id) so editing/saving the schedule - which
     * deletes and recreates the item rows - does not silently lose a skip
     * that is still pending for that time. `day` is the local date in the
     * app's YYYYMMDD format (the same value the cloud's dailyFeeds API uses).
     */
    public function up(): void
    {
        Schema::create('device_schedule_skips', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('schedule_key')->default('default');
            $table->string('item_id')->default('');
            $table->unsignedInteger('t')->default(0);
            $table->string('day', 8);
            $table->timestamps();

            $table->unique(
                ['device_id', 'schedule_key', 'item_id', 't', 'day'],
                'device_schedule_skips_unique'
            );
            $table->index(['device_id', 'schedule_key', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_schedule_skips');
    }
};
