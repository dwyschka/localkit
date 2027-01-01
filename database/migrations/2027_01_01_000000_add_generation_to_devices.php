<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Generation / hardware distinction for feeders that share the same
     * device_type and API endpoints (e.g. D4H gen1 vs D4H2 gen2, both served
     * under /6/d4h/*). `model_code` follows the PetKit app's modelCode values
     * (0 = gen1, 1 = D4H2/D4SH2, 2 = D4H3/D4SH3); `hardware` is the factory
     * hardware revision the device sends in dev_signup.
     */
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->unsignedInteger('hardware')->nullable()->after('chip_id');
            $table->unsignedTinyInteger('model_code')->default(0)->after('hardware');
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn(['hardware', 'model_code']);
        });
    }
};
