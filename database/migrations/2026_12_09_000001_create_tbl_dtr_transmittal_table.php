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
        if (! Schema::connection('bio')->hasTable('tblDtrTransmittal')) {
            Schema::connection('bio')->create('tblDtrTransmittal', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('department_id')->nullable()->index();
                $table->string('charge_name', 255);
                $table->string('display_name', 255)->nullable();
                $table->string('program_label', 255)->nullable();
                $table->string('rc_code', 100)->nullable();
                $table->string('ac_code', 100)->nullable();
                $table->boolean('is_active')->default(true)->index();
                $table->unsignedBigInteger('created_by_admin_id')->nullable();
                $table->unsignedBigInteger('updated_by_admin_id')->nullable();
                $table->timestamps();

                $table->unique(['department_id', 'charge_name'], 'uq_tblDtrTransmittal_dept_charge');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::connection('bio')->hasTable('tblDtrTransmittal')) {
            Schema::connection('bio')->dropIfExists('tblDtrTransmittal');
        }
    }
};
