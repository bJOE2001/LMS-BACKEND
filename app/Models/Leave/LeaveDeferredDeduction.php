<?php

namespace App\Models\Leave;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeaveDeferredDeduction extends Model
{
    public const STATUS_PENDING = 'PENDING';

    public const STATUS_APPLIED = 'APPLIED';

    public const STATUS_CANCELLED = 'CANCELLED';

    protected $table = 'tblLeaveDeferredDeductions';

    protected $fillable = [
        'leave_application_id',
        'employee_control_no',
        'leave_type_id',
        'target_year',
        'days',
        'is_linked_vacation',
        'status',
        'applied_at',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'leave_application_id' => 'integer',
            'leave_type_id' => 'integer',
            'target_year' => 'integer',
            'days' => 'float',
            'is_linked_vacation' => 'boolean',
            'applied_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function leaveApplication(): BelongsTo
    {
        return $this->belongsTo(LeaveApplication::class, 'leave_application_id');
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class, 'leave_type_id');
    }
}
