<?php

declare(strict_types=1);

namespace App\Services\Perancang;

use App\Contracts\StaffDirectory;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\StaffRecord;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * ADR-433 follow-up: Perancang adds a PIC rotation officer by MBSP staff number. The officer must be
 * serving in the same MBSP department as Jabatan Perancang Bandar; an officer with no iNDECS account
 * is registered on the spot as a JPBD Pegawai Perancang who signs in through MBSP.
 */
final class RotationStaffRegistrar
{
    public const DEPARTMENT = 'JPBD';

    public const NEW_ACCOUNT_ROLE = 'planning_officer';

    public function __construct(private readonly StaffDirectory $directory, private readonly PicRotationService $rotation) {}

    /**
     * What the rotation card shows after Semak. Never contains IC numbers.
     *
     * @return array{staff_number: string, name: string, post: string, department: string, status: string, has_account: bool, eligible: bool, reason: ?string}
     */
    public function check(User $actor, string $district, string $staffNumber): array
    {
        $staff = $this->find($staffNumber);
        $account = User::query()->where('staff_number', $staffNumber)->first();
        $reason = $this->refusal($this->departmentCode(), $district, $staff, $account);

        return [
            'staff_number' => $staff->staffNumber,
            'name' => $staff->name,
            'post' => $staff->post,
            'department' => $staff->departmentName,
            'status' => $staff->statusName,
            'has_account' => $account !== null,
            'eligible' => $reason === null,
            'reason' => $reason,
        ];
    }

    /** Adds the officer to the district rotation, registering their iNDECS account when they have none. */
    public function add(User $actor, string $district, string $staffNumber, ?string $ipAddress = null): User
    {
        // MBSP is called before the transaction so no lock is held while waiting on the network.
        $staff = $this->find($staffNumber);
        $code = $this->departmentCode();

        try {
            return DB::transaction(fn (): User => $this->addLocked($actor, $district, $staff, $code, $ipAddress));
        } catch (UniqueConstraintViolationException) {
            // A concurrent add of the same officer, or of the same e-mail, won the race.
            throw ValidationException::withMessages(['staff_number' => "{$staff->name} baru sahaja ditambah atau didaftarkan oleh pengguna lain. Muat semula halaman dan semak semula."]);
        }
    }

    private function addLocked(User $actor, string $district, StaffRecord $staff, ?string $code, ?string $ipAddress): User
    {
        // Serialise adds for the same staff number, e-mail and district; a missing row cannot be row-locked.
        foreach (['mbsp-staff:'.$staff->staffNumber, 'mbsp-email:'.$staff->email, 'pic-rotation:'.$district] as $lock) {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [$lock]);
        }
        $account = User::query()->where('staff_number', $staff->staffNumber)->lockForUpdate()->first();
        if (($reason = $this->refusal($code, $district, $staff, $account)) !== null) {
            throw ValidationException::withMessages(['staff_number' => $reason]);
        }
        $account ??= $this->register($actor, $staff, $ipAddress);
        if (! $this->rotation->canServe($account, $district)) {
            throw ValidationException::withMessages(['staff_number' => "{$staff->name} tidak boleh menerima tugasan PKM bagi {$district}. Hubungi pentadbir iNDECS untuk menyemak peranan akaun."]);
        }

        $before = DB::table('perancang.pic_rotation_members')->where('district', $district)->orderBy('sort_order')
            ->get(['user_id', 'sort_order', 'is_active'])->map(fn ($row) => (array) $row)->all();
        DB::table('perancang.pic_rotation_members')->insert(['district' => $district, 'user_id' => $account->id,
            'sort_order' => ((int) DB::table('perancang.pic_rotation_members')->where('district', $district)->max('sort_order')) + (count($before) > 0 ? 1 : 0),
            'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        AuditLog::query()->create(['auditable_type' => 'perancang.pic_rotation', 'auditable_id' => $district,
            'event' => 'pic_rotation_updated', 'actor_id' => $actor->id, 'before_values' => $before,
            'after_values' => ['added_user_id' => $account->id, 'staff_number' => $staff->staffNumber, 'source' => 'mbsp_staff_directory'],
            'ip_address' => $ipAddress]);

        return $account;
    }

    private function find(string $staffNumber): StaffRecord
    {
        if (! preg_match('/^[0-9]{1,30}$/', $staffNumber)) {
            throw ValidationException::withMessages(['staff_number' => 'Nombor kakitangan mesti nombor sahaja.']);
        }
        try {
            $staff = $this->directory->find($staffNumber);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['staff_number' => $exception->getMessage()]);
        }

        return $staff ?? throw ValidationException::withMessages(['staff_number' => "Nombor kakitangan {$staffNumber} tidak dijumpai dalam direktori MBSP."]);
    }

    private function refusal(?string $code, string $district, StaffRecord $staff, ?User $account): ?string
    {
        if (! $staff->isServing()) {
            return "{$staff->name} tidak aktif dalam MBSP, tempoh perkhidmatannya telah tamat atau tarikh berhentinya tidak dapat dibaca.";
        }
        if ($code === null) {
            return 'Jabatan MBSP bagi Jabatan Perancang Bandar tidak dapat ditentukan. Pentadbir perlu menetapkan MBSP_STAFF_DIRECTORY_JPBD_CODE atau pegawai rujukan MBSP_STAFF_DIRECTORY_REF_JPBD yang masih berkhidmat.';
        }
        if ($staff->departmentCode !== $code) {
            return "{$staff->name} daripada {$staff->departmentName}. Hanya pegawai Jabatan Perancang Bandar boleh ditambah.";
        }
        if ($account !== null) {
            if ($account->account_type !== 'staff' || ! $account->is_active || $account->department_id !== self::DEPARTMENT) {
                return "Akaun iNDECS bagi nombor kakitangan {$staff->staffNumber} bukan akaun aktif Jabatan Perancang Bandar. Hubungi pentadbir iNDECS.";
            }
            if (DB::table('perancang.pic_rotation_members')->where('district', $district)->where('user_id', $account->id)->exists()) {
                return "{$staff->name} sudah dalam giliran {$district}.";
            }

            return null;
        }
        if (! filter_var($staff->email, FILTER_VALIDATE_EMAIL)) {
            return "MBSP tidak memberikan e-mel yang sah bagi {$staff->name}, jadi akaun iNDECS tidak dapat didaftarkan. Hubungi pentadbir iNDECS.";
        }
        if (User::query()->whereRaw('lower(email) = ?', [$staff->email])->exists()) {
            return "E-mel MBSP bagi {$staff->name} sudah digunakan oleh akaun iNDECS lain. Hubungi pentadbir iNDECS untuk memautkan nombor kakitangan.";
        }

        return null;
    }

    /** JPBD's MBSP department code: configured, or learned (cached 12 h) from the department's serving reference officer. */
    private function departmentCode(): ?string
    {
        $configured = trim((string) config('services.mbsp_staff_directory.jpbd_department_code'));
        if ($configured !== '') {
            return $configured;
        }
        $reference = trim((string) config('services.mbsp_staff_directory.reference_staff.'.self::DEPARTMENT));
        if (! preg_match('/^[0-9]{1,30}$/', $reference)) {
            return null;
        }
        $cacheKey = 'mbsp-department-code:'.self::DEPARTMENT.':'.$reference;
        if (is_string($cached = Cache::get($cacheKey))) {
            return $cached;
        }
        try {
            $officer = $this->directory->find($reference);
        } catch (RuntimeException) {
            return null;
        }
        if ($officer === null || ! $officer->isServing() || $officer->departmentCode === '') {
            return null;
        }
        Cache::put($cacheKey, $officer->departmentCode, now()->addHours(12));

        return $officer->departmentCode;
    }

    private function register(User $actor, StaffRecord $staff, ?string $ipAddress): User
    {
        $user = new User;
        $user->forceFill([
            'name' => $staff->name,
            'email' => $staff->email,
            'email_verified_at' => now(),
            'password' => Hash::make(Str::password(40)),
            'department_id' => self::DEPARTMENT,
            'role' => self::NEW_ACCOUNT_ROLE,
            'is_active' => true,
            'account_type' => 'staff',
            'has_password' => false,
            'staff_number' => $staff->staffNumber,
        ])->save();

        AuditLog::query()->create([
            'auditable_type' => User::class,
            'auditable_id' => $user->id,
            'event' => 'staff_account_registered_from_mbsp',
            'actor_id' => $actor->id,
            'after_values' => ['staff_number' => $staff->staffNumber, 'department_id' => self::DEPARTMENT,
                'role' => self::NEW_ACCOUNT_ROLE, 'mbsp_department' => $staff->departmentName, 'source' => 'perancang.settings'],
            'ip_address' => $ipAddress,
        ]);

        return $user;
    }
}
