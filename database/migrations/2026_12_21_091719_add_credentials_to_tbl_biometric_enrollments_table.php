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
        if (! Schema::connection('bio')->hasTable('tblBiometricEnrollments')) {
            return;
        }

        $hasPassword = Schema::connection('bio')->hasColumn('tblBiometricEnrollments', 'device_password');
        $hasCard = Schema::connection('bio')->hasColumn('tblBiometricEnrollments', 'card_number');

        if ($hasPassword && $hasCard) {
            return;
        }

        Schema::connection('bio')->table('tblBiometricEnrollments', function (Blueprint $table) use ($hasPassword, $hasCard): void {
            if (! $hasPassword) {
                $table->text('device_password')->nullable()->after('employee_name');
            }

            if (! $hasCard) {
                $table->string('card_number', 32)->nullable()->after('device_password');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::connection('bio')->hasTable('tblBiometricEnrollments')) {
            return;
        }

        $columns = array_values(array_filter(
            ['device_password', 'card_number'],
            static fn (string $column): bool => Schema::connection('bio')->hasColumn('tblBiometricEnrollments', $column)
        ));

        if ($columns === []) {
            return;
        }

        Schema::connection('bio')->table('tblBiometricEnrollments', function (Blueprint $table) use ($columns): void {
            $table->dropColumn($columns);
        });
    }
};
