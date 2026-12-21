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
        if (Schema::hasTable('tblLeaveDeferredDeductions')) {
            return;
        }

        Schema::create('tblLeaveDeferredDeductions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('leave_application_id')
                ->constrained('tblLeaveApplications')
                ->cascadeOnDelete();
            $table->string('employee_control_no', 64)->index('IX_tblLeaveDeferredDeductions_employee_control_no');
            $table->unsignedBigInteger('leave_type_id')->index('IX_tblLeaveDeferredDeductions_leave_type_id');
            $table->unsignedSmallInteger('target_year')->index('IX_tblLeaveDeferredDeductions_target_year');
            $table->decimal('days', 8, 3);
            $table->boolean('is_linked_vacation')->default(false);
            $table->string('status', 16)->default('PENDING')->index('IX_tblLeaveDeferredDeductions_status');
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['leave_application_id', 'leave_type_id', 'target_year'],
                'UX_tblLeaveDeferredDeductions_app_type_year'
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tblLeaveDeferredDeductions');
    }
};
