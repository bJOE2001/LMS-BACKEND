<?php

namespace App\Models\Attendance;

use Illuminate\Database\Eloquent\Model;

/**
 * Model representing employee biometric enrollment status in BIO_DB.
 * Tracks HR registration, device enrollment timestamp, and synced office devices.
 */
class BiometricEnrollment extends Model
{
    protected $connection = 'bio';

    protected $table = 'tblBiometricEnrollments';

    public const STATUS_REGISTERED = 'REGISTERED';

    public const STATUS_FINGERPRINT_ENROLLED = 'FINGERPRINT_ENROLLED';

    public const STATUS_PENDING_ENROLLMENT = 'PENDING_ENROLLMENT';

    public const STATUS_NOT_REGISTERED = 'NOT_REGISTERED';

    protected $fillable = [
        'employee_control_no',
        'employee_name',
        'device_password',
        'card_number',
        'status',
        'enrollment_device_sn',
        'enrolled_at',
        'enrolled_by_user_id',
        'synced_devices',
        'notes',
    ];

    /**
     * @var array<int, string>
     */
    protected $hidden = [
        'device_password',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'device_password' => 'encrypted',
            'enrolled_at' => 'datetime',
            'enrolled_by_user_id' => 'integer',
            'synced_devices' => 'array',
        ];
    }

    public function hasDevicePassword(): bool
    {
        return trim((string) ($this->device_password ?? '')) !== '';
    }

    public function hasCardNumber(): bool
    {
        return trim((string) ($this->card_number ?? '')) !== '';
    }

    public function hasAuthCredentials(): bool
    {
        return $this->hasDevicePassword() || $this->hasCardNumber();
    }

    public function isRegistered(): bool
    {
        return $this->status === self::STATUS_REGISTERED;
    }

    public function isFingerprintEnrolled(): bool
    {
        return $this->status === self::STATUS_FINGERPRINT_ENROLLED;
    }

    public function isEnrolled(): bool
    {
        return in_array($this->status, [self::STATUS_REGISTERED, self::STATUS_FINGERPRINT_ENROLLED], true);
    }

    public function isSyncedToDevice(string $deviceSerialNumber): bool
    {
        $devices = $this->synced_devices ?? [];

        return in_array($deviceSerialNumber, $devices, true);
    }

    public function markSyncedToDevice(string $deviceSerialNumber): void
    {
        $devices = $this->synced_devices ?? [];
        if (! in_array($deviceSerialNumber, $devices, true)) {
            $devices[] = $deviceSerialNumber;
            $this->synced_devices = $devices;
            $this->save();
        }
    }
}
