<?php

namespace App\Models\Attendance;

use Illuminate\Database\Eloquent\Model;

/**
 * Audit trail for CSC Form 48 DTR printing in BIO_DB.
 */
class DtrPrintLog extends Model
{
    public const MODE_SINGLE = 'single';

    public const MODE_BATCH = 'batch';

    protected $connection = 'bio';

    protected $table = 'tblDtrPrintLogs';

    protected $fillable = [
        'employee_control_no',
        'department_id',
        'start_date',
        'end_date',
        'print_mode',
        'locked_slot_count',
        'printed_by_admin_id',
        'printed_by_name',
        'printed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'department_id' => 'integer',
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'locked_slot_count' => 'integer',
            'printed_by_admin_id' => 'integer',
            'printed_at' => 'datetime',
        ];
    }
}
