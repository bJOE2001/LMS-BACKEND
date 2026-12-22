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
        Schema::table('tblLeaveRestorations', function (Blueprint $table) {
            if (! Schema::hasColumn('tblLeaveRestorations', 'transaction_type')) {
                $table->string('transaction_type', 16)->default('restore')->after('target_leave_type_id');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tblLeaveRestorations', function (Blueprint $table) {
            if (Schema::hasColumn('tblLeaveRestorations', 'transaction_type')) {
                $table->dropColumn('transaction_type');
            }
        });
    }
};
