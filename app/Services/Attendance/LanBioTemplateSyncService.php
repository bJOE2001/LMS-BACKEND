<?php

namespace App\Services\Attendance;

use App\Models\Attendance\BiometricDevice;
use App\Models\Attendance\BiometricEnrollment;
use App\Models\Attendance\BiometricTemplate;
use App\Models\HrisEmployee;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Service for standalone LAN TCP port 4370 biometric user and fingerprint synchronization.
 * Isolates templates under communication_mode = 'LAN_POLL' so ADMS and LAN socket templates never cross-contaminate.
 */
class LanBioTemplateSyncService
{
    /**
     * Pull enrolled users and fingerprint templates from a LAN_POLL terminal into tblBiometricTemplates.
     *
     * @return array{
     *     success: bool,
     *     users_read: int,
     *     templates_saved: int,
     *     credentials_saved: int,
     *     message: string
     * }
     */
    public function pullTemplatesFromDevice(
        BiometricDevice $device,
        ?string $onlyControlNo = null,
        ?ZkSocketClient $client = null
    ): array {
        if (empty(trim((string) $device->ip_address))) {
            return [
                'success' => false,
                'users_read' => 0,
                'templates_saved' => 0,
                'credentials_saved' => 0,
                'message' => "Device '{$device->device_name}' has no IP address configured.",
            ];
        }

        $lockKey = 'zk_lan_tpl_lock_'.($device->id ?: $device->serial_number);
        $lock = Cache::lock($lockKey, 30);

        if (! $lock->get()) {
            return [
                'success' => false,
                'users_read' => 0,
                'templates_saved' => 0,
                'credentials_saved' => 0,
                'message' => "Device '{$device->device_name}' is busy with another socket operation.",
            ];
        }

        $ownsConnection = $client === null;

        try {
            $zk = $client ?? new ZkSocketClient(
                ip: (string) $device->ip_address,
                port: $device->port ?: 4370,
                timeout: 3.5,
                commKey: (int) ($device->comm_key ?? 0)
            );

            if (! $zk->connect()) {
                return [
                    'success' => false,
                    'users_read' => 0,
                    'templates_saved' => 0,
                    'credentials_saved' => 0,
                    'message' => "Unable to connect to '{$device->device_name}' ({$device->ip_address}:{$device->port}).",
                ];
            }

            $users = $zk->getUsers();
            $rawTemplates = $zk->getFingerprintTemplates();

            if ($ownsConnection) {
                $zk->disconnect();
            }

            $communicationMode = $device->getTemplateCommunicationMode();
            $uidToUser = [];
            $resolvedEmployees = [];
            $normalizedFilter = $onlyControlNo !== null ? ltrim(trim($onlyControlNo), '0') : null;
            $credentialsSaved = 0;

            foreach ($users as $u) {
                $uidToUser[$u['uid']] = $u;

                $rawPin = trim((string) ($u['pin'] ?? ''));
                if ($rawPin === '') {
                    continue;
                }

                if (! array_key_exists($rawPin, $resolvedEmployees)) {
                    $resolvedEmployees[$rawPin] = HrisEmployee::findByControlNo($rawPin, true);
                }

                $emp = $resolvedEmployees[$rawPin];
                $canonicalControlNo = $emp?->control_no ? (string) $emp->control_no : $rawPin;

                if (! $this->matchesControlNoFilter($canonicalControlNo, $rawPin, $onlyControlNo, $normalizedFilter)) {
                    continue;
                }

                $cleanPassword = trim((string) ($u['password'] ?? ''));
                $cleanPassword = $cleanPassword !== '' ? $cleanPassword : null;
                $rawCard = (int) ($u['card'] ?? 0);
                $cleanCard = $rawCard > 0 ? (string) $rawCard : null;

                if ($cleanPassword !== null || $cleanCard !== null) {
                    $fullName = $emp
                        ? trim(($emp->firstname ?? '').' '.($emp->middlename ? $emp->middlename[0].'. ' : '').($emp->surname ?? ''))
                        : ($u['name'] !== '' ? $u['name'] : 'EMP '.$canonicalControlNo);

                    $this->markEmployeeRegisteredOnDevice(
                        $canonicalControlNo,
                        $fullName,
                        $device->serial_number,
                        $cleanPassword,
                        $cleanCard
                    );
                    $credentialsSaved++;
                }
            }

            $savedCount = 0;

            foreach ($rawTemplates as $tpl) {
                $userRec = $uidToUser[$tpl['uid']] ?? null;
                if (! $userRec) {
                    continue;
                }

                $rawPin = trim($userRec['pin']);
                if ($rawPin === '') {
                    continue;
                }

                if (! array_key_exists($rawPin, $resolvedEmployees)) {
                    $resolvedEmployees[$rawPin] = HrisEmployee::findByControlNo($rawPin, true);
                }

                $emp = $resolvedEmployees[$rawPin];
                $canonicalControlNo = $emp?->control_no ? (string) $emp->control_no : $rawPin;

                if (! $this->matchesControlNoFilter($canonicalControlNo, $rawPin, $onlyControlNo, $normalizedFilter)) {
                    continue;
                }

                $port = $device->port ?: 4370;
                $rawPayload = "PROTOCOL=LAN_TCP;IP={$device->ip_address}:{$port};CMD=7;UID={$tpl['uid']};FID={$tpl['fid']};SIZE={$tpl['size']}";

                $encodedTemplate = base64_encode($tpl['template']);
                BiometricTemplate::query()->updateOrCreate(
                    [
                        'employee_control_no' => $canonicalControlNo,
                        'communication_mode' => $communicationMode,
                        'biometric_type' => BiometricTemplate::TYPE_FINGERPRINT,
                        'finger_id' => $tpl['fid'],
                    ],
                    [
                        'template_size' => $tpl['size'],
                        'valid' => $tpl['valid'],
                        'template_version' => '10',
                        'template_data' => $encodedTemplate,
                        'raw_payload' => $rawPayload,
                        'source_device_sn' => $device->serial_number,
                    ]
                );

                $fullName = $emp
                    ? trim(($emp->firstname ?? '').' '.($emp->middlename ? $emp->middlename[0].'. ' : '').($emp->surname ?? ''))
                    : ($userRec['name'] !== '' ? $userRec['name'] : 'EMP '.$canonicalControlNo);

                $this->markEmployeeRegisteredOnDevice($canonicalControlNo, $fullName, $device->serial_number);
                $savedCount++;
            }

            try {
                $device->update([
                    'device_user_count' => count($users),
                    'device_finger_count' => count($rawTemplates),
                    'last_heartbeat_at' => now(),
                    'status' => BiometricDevice::STATUS_ONLINE,
                ]);
            } catch (Throwable) {
                // Ignore non-critical device counter update failure
            }

            $message = $savedCount === 0 && $credentialsSaved > 0
                ? "Pulled credentials for {$credentialsSaved} user(s) from '{$device->device_name}'."
                : ($credentialsSaved > 0
                    ? "Pulled {$savedCount} {$communicationMode} fingerprint template(s) and credentials for {$credentialsSaved} user(s) from '{$device->device_name}'."
                    : "Pulled {$savedCount} {$communicationMode} fingerprint template(s) from '{$device->device_name}'.");

            return [
                'success' => true,
                'users_read' => count($users),
                'templates_saved' => $savedCount,
                'credentials_saved' => $credentialsSaved,
                'message' => $message,
            ];
        } catch (Throwable $e) {
            if ($ownsConnection && isset($zk)) {
                $zk->disconnect();
            }
            Log::warning("LanBioTemplateSyncService: Pull failed on {$device->serial_number}", [
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'users_read' => 0,
                'templates_saved' => 0,
                'credentials_saved' => 0,
                'message' => 'Failed pulling templates from terminal: '.$e->getMessage(),
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * Push an employee's user profile and matching communication_mode fingerprint templates to a target LAN_POLL terminal.
     *
     * @return array{
     *     success: bool,
     *     user_pushed: bool,
     *     templates_pushed: int,
     *     credentials_pushed: bool,
     *     message: string
     * }
     */
    public function pushEmployeeToDevice(
        BiometricDevice $device,
        string $controlNo,
        string $fullName,
        bool $includeTemplates = true,
        ?ZkSocketClient $client = null
    ): array {
        if (empty(trim((string) $device->ip_address))) {
            return [
                'success' => false,
                'user_pushed' => false,
                'templates_pushed' => 0,
                'credentials_pushed' => false,
                'message' => "Target terminal '{$device->device_name}' has no IP address configured.",
            ];
        }

        $lockKey = 'zk_lan_tpl_lock_'.($device->id ?: $device->serial_number);
        $lock = Cache::lock($lockKey, 30);

        if (! $lock->get()) {
            return [
                'success' => false,
                'user_pushed' => false,
                'templates_pushed' => 0,
                'credentials_pushed' => false,
                'message' => "Target terminal '{$device->device_name}' is busy with another socket operation.",
            ];
        }

        $ownsConnection = $client === null;

        try {
            $zk = $client ?? new ZkSocketClient(
                ip: (string) $device->ip_address,
                port: $device->port ?: 4370,
                timeout: 3.5,
                commKey: (int) ($device->comm_key ?? 0)
            );

            if (! $zk->connect()) {
                return [
                    'success' => false,
                    'user_pushed' => false,
                    'templates_pushed' => 0,
                    'credentials_pushed' => false,
                    'message' => "Unable to connect to '{$device->device_name}' ({$device->ip_address}:{$device->port}).",
                ];
            }

            $existingUsers = $zk->getUsers();
            $uid = $this->resolveOrAllocateUid($existingUsers, $controlNo);
            $existingUser = $this->findUserByControlNo($existingUsers, $controlNo);

            $enrollment = $this->findEnrollmentForControlNo($controlNo);
            $storedPassword = trim((string) ($enrollment?->device_password ?? ''));
            $storedCard = trim((string) ($enrollment?->card_number ?? ''));
            $storedCardInt = ($storedCard !== '' && ctype_digit($storedCard) && (float) $storedCard <= 4294967295)
                ? (int) $storedCard
                : 0;

            $passwordToPush = $storedPassword !== ''
                ? $storedPassword
                : trim((string) ($existingUser['password'] ?? ''));
            $cardToPush = $storedCardInt > 0
                ? $storedCardInt
                : max(0, (int) ($existingUser['card'] ?? 0));

            $userOk = $zk->setUser($uid, $controlNo, $fullName, 0, $passwordToPush, $cardToPush);
            if (! $userOk) {
                if ($ownsConnection) {
                    $zk->disconnect();
                }

                return [
                    'success' => false,
                    'user_pushed' => false,
                    'templates_pushed' => 0,
                    'credentials_pushed' => false,
                    'message' => "Terminal '{$device->device_name}' rejected user profile write for PIN {$controlNo}.",
                ];
            }

            $credentialsPushed = $storedPassword !== '' || $storedCardInt > 0;
            $templatesPushed = 0;
            if ($includeTemplates) {
                $communicationMode = $device->getTemplateCommunicationMode();
                $templates = BiometricTemplate::query()
                    ->where('employee_control_no', $controlNo)
                    ->where('communication_mode', $communicationMode)
                    ->where('biometric_type', BiometricTemplate::TYPE_FINGERPRINT)
                    ->orderBy('finger_id')
                    ->get();

                foreach ($templates as $tpl) {
                    $rawBytes = base64_decode((string) $tpl->template_data, true);
                    if ($rawBytes === false || $rawBytes === '') {
                        continue;
                    }

                    if ($zk->setFingerprintTemplate($uid, (int) $tpl->finger_id, $rawBytes, (int) ($tpl->valid ?? 1))) {
                        $templatesPushed++;
                    }
                }
            }

            if ($ownsConnection) {
                $zk->disconnect();
            }

            $message = $templatesPushed > 0 && $credentialsPushed
                ? "Pushed user profile, credentials, and {$templatesPushed} LAN fingerprint template(s) to '{$device->device_name}'."
                : ($templatesPushed > 0
                    ? "Pushed user profile and {$templatesPushed} LAN fingerprint template(s) to '{$device->device_name}'."
                    : ($credentialsPushed
                        ? "Pushed user profile and credentials (PIN {$controlNo}) to '{$device->device_name}'."
                        : "Pushed user profile (PIN {$controlNo}) to '{$device->device_name}'."));

            return [
                'success' => true,
                'user_pushed' => true,
                'templates_pushed' => $templatesPushed,
                'credentials_pushed' => $credentialsPushed,
                'message' => $message,
            ];
        } catch (Throwable $e) {
            if ($ownsConnection && isset($zk)) {
                $zk->disconnect();
            }
            Log::warning("LanBioTemplateSyncService: Push failed on {$device->serial_number}", [
                'control_no' => $controlNo,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'user_pushed' => false,
                'templates_pushed' => 0,
                'credentials_pushed' => false,
                'message' => 'Failed pushing biometrics to terminal: '.$e->getMessage(),
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * Delete an employee's user profile and fingerprint templates from a LAN_POLL terminal.
     */
    public function deleteEmployeeFromDevice(
        BiometricDevice $device,
        string $controlNo,
        ?ZkSocketClient $client = null
    ): bool {
        if (empty(trim((string) $device->ip_address))) {
            return false;
        }

        $lockKey = 'zk_lan_tpl_lock_'.($device->id ?: $device->serial_number);
        $lock = Cache::lock($lockKey, 30);

        if (! $lock->get()) {
            return false;
        }

        $ownsConnection = $client === null;

        try {
            $zk = $client ?? new ZkSocketClient(
                ip: (string) $device->ip_address,
                port: $device->port ?: 4370,
                timeout: 3.0,
                commKey: (int) ($device->comm_key ?? 0)
            );

            if (! $zk->connect()) {
                return false;
            }

            $deleted = $zk->deleteUserByPin($controlNo);

            if ($ownsConnection) {
                $zk->disconnect();
            }

            return $deleted;
        } catch (Throwable $e) {
            if ($ownsConnection && isset($zk)) {
                $zk->disconnect();
            }
            Log::warning("LanBioTemplateSyncService: Delete failed on {$device->serial_number}", [
                'control_no' => $controlNo,
                'error' => $e->getMessage(),
            ]);

            return false;
        } finally {
            $lock->release();
        }
    }

    /**
     * Find an existing UID matching controlNo or allocate the lowest unused positive 2-byte UID.
     *
     * @param  array<int, array{uid: int, pin: string, name: string, privilege: int, password: string, card: int}>  $existingUsers
     */
    private function resolveOrAllocateUid(array $existingUsers, string $controlNo): int
    {
        $normalizedTarget = ltrim(trim($controlNo), '0');
        $usedUids = [];

        foreach ($existingUsers as $u) {
            $usedUids[$u['uid']] = true;
            $candidate = trim($u['pin']);
            if ($candidate === trim($controlNo) || ($normalizedTarget !== '' && ltrim($candidate, '0') === $normalizedTarget)) {
                return $u['uid'];
            }
        }

        $uid = 1;
        while (isset($usedUids[$uid]) && $uid < 65534) {
            $uid++;
        }

        return $uid;
    }

    private function matchesControlNoFilter(
        string $canonicalControlNo,
        string $rawPin,
        ?string $onlyControlNo,
        ?string $normalizedFilter
    ): bool {
        if ($onlyControlNo === null) {
            return true;
        }

        $target = trim($onlyControlNo);
        if ($canonicalControlNo === $target || $rawPin === $target) {
            return true;
        }

        return $normalizedFilter !== null && $normalizedFilter !== '' && (
            ltrim($canonicalControlNo, '0') === $normalizedFilter
            || ltrim($rawPin, '0') === $normalizedFilter
        );
    }

    /**
     * @param  array<int, array{uid: int, pin: string, name: string, privilege: int, password: string, card: int}>  $existingUsers
     * @return array{uid: int, pin: string, name: string, privilege: int, password: string, card: int}|null
     */
    private function findUserByControlNo(array $existingUsers, string $controlNo): ?array
    {
        $target = trim($controlNo);
        $normalizedTarget = ltrim($target, '0');

        foreach ($existingUsers as $u) {
            $candidate = trim((string) ($u['pin'] ?? ''));
            if ($candidate === $target || ($normalizedTarget !== '' && ltrim($candidate, '0') === $normalizedTarget)) {
                return $u;
            }
        }

        return null;
    }

    private function findEnrollmentForControlNo(string $controlNo): ?BiometricEnrollment
    {
        $target = trim($controlNo);
        $normalizedTarget = ltrim($target, '0');

        return BiometricEnrollment::query()
            ->where(function ($query) use ($target, $normalizedTarget): void {
                $query->where('employee_control_no', $target);
                if ($normalizedTarget !== '' && $normalizedTarget !== $target) {
                    $query->orWhere('employee_control_no', $normalizedTarget);
                }
            })
            ->first();
    }

    private function markEmployeeRegisteredOnDevice(
        string $controlNo,
        string $fullName,
        string $serialNumber,
        ?string $devicePassword = null,
        ?string $cardNumber = null
    ): void {
        $enrollment = BiometricEnrollment::query()
            ->where('employee_control_no', $controlNo)
            ->first();

        if (! $enrollment) {
            BiometricEnrollment::query()->create([
                'employee_control_no' => $controlNo,
                'employee_name' => $fullName,
                'device_password' => $devicePassword,
                'card_number' => $cardNumber,
                'status' => BiometricEnrollment::STATUS_REGISTERED,
                'enrollment_device_sn' => $serialNumber,
                'enrolled_at' => now(),
                'synced_devices' => [$serialNumber],
            ]);

            return;
        }

        if ($devicePassword !== null) {
            $enrollment->device_password = $devicePassword;
        }
        if ($cardNumber !== null) {
            $enrollment->card_number = $cardNumber;
        }

        $enrollment->status = BiometricEnrollment::STATUS_REGISTERED;
        $enrollment->enrolled_at = $enrollment->enrolled_at ?? now();
        $enrollment->enrollment_device_sn = $enrollment->enrollment_device_sn ?: $serialNumber;
        $synced = is_array($enrollment->synced_devices) ? $enrollment->synced_devices : [];
        if (! in_array($serialNumber, $synced, true)) {
            $synced[] = $serialNumber;
            $enrollment->synced_devices = $synced;
        }
        $enrollment->save();
    }
}
