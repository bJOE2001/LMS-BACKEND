<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::connection('bio')->hasColumn('tblDtrTransmittal', 'display_name')) {
            Schema::connection('bio')->table('tblDtrTransmittal', function (Blueprint $table): void {
                $table->dropColumn('display_name');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::connection('bio')->hasColumn('tblDtrTransmittal', 'display_name')) {
            Schema::connection('bio')->table('tblDtrTransmittal', function (Blueprint $table): void {
                $table->string('display_name', 255)->nullable()->after('charge_name');
            });
        }
    }
};
