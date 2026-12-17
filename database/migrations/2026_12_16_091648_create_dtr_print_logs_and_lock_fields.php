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
        if (! Schema::connection('bio')->hasTable('tblDtrPrintLogs')) {
            Schema::connection('bio')->create('tblDtrPrintLogs', function (Blueprint $table): void {
                $table->id();
                $table->string('employee_control_no', 50)->index();
                $table->unsignedBigInteger('department_id')->nullable()->index();
                $table->date('start_date')->index();
                $table->date('end_date')->index();
                $table->string('print_mode', 20)->default('single');
                $table->unsignedInteger('locked_slot_count')->default(0);
                $table->unsignedBigInteger('printed_by_admin_id')->nullable()->index();
                $table->string('printed_by_name', 255)->nullable();
                $table->timestamp('printed_at')->index();
                $table->timestamps();
            });
        }

        if (Schema::connection('bio')->hasTable('tblDailyTimeRecords')) {
            Schema::connection('bio')->table('tblDailyTimeRecords', function (Blueprint $table): void {
                if (! Schema::connection('bio')->hasColumn('tblDailyTimeRecords', 'printed_locked_slots')) {
                    $table->text('printed_locked_slots')->nullable();
                }

                if (! Schema::connection('bio')->hasColumn('tblDailyTimeRecords', 'last_printed_at')) {
                    $table->timestamp('last_printed_at')->nullable();
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::connection('bio')->hasTable('tblDailyTimeRecords')) {
            Schema::connection('bio')->table('tblDailyTimeRecords', function (Blueprint $table): void {
                $columns = [];

                if (Schema::connection('bio')->hasColumn('tblDailyTimeRecords', 'printed_locked_slots')) {
                    $columns[] = 'printed_locked_slots';
                }

                if (Schema::connection('bio')->hasColumn('tblDailyTimeRecords', 'last_printed_at')) {
                    $columns[] = 'last_printed_at';
                }

                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }

        if (Schema::connection('bio')->hasTable('tblDtrPrintLogs')) {
            Schema::connection('bio')->dropIfExists('tblDtrPrintLogs');
        }
    }
};
