<?php

namespace App\Models\Attendance;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Stores DTR transmittal charge reference metadata (RC/AC codes, program label, display name)
 * mapped to pmis2027 free-text Charges in BIO_DB.
 */
class DtrTransmittal extends Model
{
    protected $connection = 'bio';

    protected $table = 'tblDtrTransmittal';

    protected $fillable = [
        'department_id',
        'charge_name',
        'program_label',
        'rc_code',
        'ac_code',
        'is_active',
        'created_by_admin_id',
        'updated_by_admin_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'department_id' => 'integer',
            'is_active' => 'boolean',
            'created_by_admin_id' => 'integer',
            'updated_by_admin_id' => 'integer',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeForDepartment(Builder $query, int $departmentId): Builder
    {
        return $query->where('department_id', $departmentId);
    }
}
