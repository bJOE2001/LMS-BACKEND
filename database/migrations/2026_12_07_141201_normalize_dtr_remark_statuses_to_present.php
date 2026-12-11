<?php

use App\Models\Attendance\DailyTimeRecord;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'bio';

    /**
     * Normalize legacy remark text stored inside tblDailyTimeRecords.status
     * (e.g. O.B., O.F., W.S, O.F. / TEST) to standard PRESENT / REST_DAY status codes.
     */
    public function up(): void
    {
        if (! Schema::connection('bio')->hasTable('tblDailyTimeRecords')) {
            return;
        }

        $standardStatuses = [
            DailyTimeRecord::STATUS_PRESENT,
            DailyTimeRecord::STATUS_ABSENT,
            DailyTimeRecord::STATUS_ON_LEAVE,
            DailyTimeRecord::STATUS_ON_LEAVE_AM,
            DailyTimeRecord::STATUS_ON_LEAVE_PM,
            DailyTimeRecord::STATUS_HALF_DAY,
            DailyTimeRecord::STATUS_HOLIDAY,
            DailyTimeRecord::STATUS_REST_DAY,
            DailyTimeRecord::STATUS_PENDING,
            DailyTimeRecord::STATUS_OFFICIAL_BUSINESS,
            DailyTimeRecord::STATUS_PASS_SLIP,
        ];

        $rows = DB::connection('bio')
            ->table('tblDailyTimeRecords')
            ->whereNotNull('status')
            ->whereNotIn('status', $standardStatuses)
            ->get(['id', 'status', 'adjustment_remarks']);

        foreach ($rows as $row) {
            $rawStatus = trim((string) ($row->status ?? ''));
            if ($rawStatus === '') {
                continue;
            }

            $upper = strtoupper($rawStatus);
            $newStatus = in_array($upper, ['RESTDAY', 'REST DAY'], true)
                ? DailyTimeRecord::STATUS_REST_DAY
                : DailyTimeRecord::STATUS_PRESENT;

            $existingRemarks = trim((string) ($row->adjustment_remarks ?? ''));

            DB::connection('bio')
                ->table('tblDailyTimeRecords')
                ->where('id', $row->id)
                ->update([
                    'status' => $newStatus,
                    'adjustment_remarks' => $existingRemarks !== '' ? $existingRemarks : $rawStatus,
                ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Data normalization only; original remark labels remain preserved in adjustment_remarks/adjusted_slots.
    }
};
