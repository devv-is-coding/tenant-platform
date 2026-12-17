<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Settings the super admin chooses for the whole platform, one row per key
     * (PlatformSetting). A key with no row has its default in code, so the
     * table starts empty.
     *
     * `key` is unique across soft-deleted rows too, so writes reuse a
     * soft-deleted row rather than adding a second one.
     */
    public function up(): void
    {
        Schema::create('platform_settings', function (Blueprint $table) {
            $table->id();

            $table->string('key', 64)->unique();
            $table->string('value')->nullable();

            // The super admin who last changed it. Bare column with no foreign
            // key, like every other actor column: the setting must outlive the
            // operator who chose it.
            $table->foreignId('updated_by')->nullable()->index();

            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('platform_settings');
    }
};
