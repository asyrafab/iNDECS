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

    /** A typed e-mail (when MBSP has none) must be an official MBSP address. */
    public const OFFICIAL_EMAIL_DOMAIN = '@mbsp.gov.my';

    public function __construct(private readonly StaffDirectory $directory, private readonly PicRotationService $rotation) {}

    /**
     * What the rotation card shows after Semak. Never contains IC numbers.
     *
     * @return array{staff_number: string, name: string, post: string, department: string, status: string, has_account: bool, needs_email: bool, eligible: bool, reason: ?string}
     */
    public function check(User $actor, string $district, string $staffNumber): array
    {
        $staff = $this->find($staffNumber);
        $account = User::query()->where('staff_number', $staffNumber)->first();
        $needsEmail = $account === null && $this->mbspEmail($staff) === null;
        // When the planner still has to type the e-mail, the e-mail checks wait for Tambah ke giliran.
        $reason = $this->refusal($this->departmentCode(), $district, $staff, $account, $this->mbspEmail($staff), $needsEmail);

        return [
            'staff_number' => $staff->staffNumber,
            'name' => $staff->name,
            'post' => $staff->post,
            'department' => $staff->departmentName,
            'status' => $staff->statusName,
            'has_account' => $account !== null,
            'needs_email' => $needsEmail,
            'eligible' => $reason === null,
            'reason' => $reason,
        ];
    }

    /** Adds the officer to the district rotation, registering their iNDECS account when they have none. */
    public function add(User $actor, string $district, string $staffNumber, ?string $ipAddress = null, ?string $typedEmail = null): User
    {
        // MBSP is called before the transaction so no lock is held while waiting on the network.
        $staff = $this->find($staffNumber);
        $code = $this->departmentCode();
        // The MBSP e-mail always wins; the planner's is used only when MBSP has none.
        $email = $this->mbspEmail($staff) ?? $this->officialEmail($typedEmail);

        try {
            return DB::transaction(fn (): User => $this->addLocked($actor, $district, $staff, $code, $email, $ipAddress));
        } catch (UniqueConstraintViolationException) {
            // A concurrent add of the same officer, or of the same e-mail, won the race.
            throw ValidationException::withMessages(['staff_number' => "{$staff->name} baru sahaja ditambah atau didaftarkan oleh pengguna lain. Muat semula halaman dan semak semula."]);
        }
    }

    private function addLocked(User $actor, string $district, StaffRecord $staff, ?string $code, ?string $email, ?string $ipAddress): User
    {
        // Serialise adds for the same staff number, e-mail and district; a missing row cannot be row-locked.
        foreach (['mbsp-staff:'.$staff->staffNumber, 'mbsp-email:'.$email, 'pic-rotation:'.$district] as $lock) {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [$lock]);
        }
        $account = User::query()->where('staff_number', $staff->staffNumber)->lockForUpdate()->first();
        if (($reason = $this->refusal($code, $district, $staff, $account, $email)) !== null) {
            throw ValidationException::withMessages(['staff_number' => $reason]);
        }
        $account ??= $this->register($actor, $staff, (string) $email, $ipAddress);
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

    private function refusal(?string $code, string $district, StaffRecord $staff, ?User $account, ?string $email, bool $emailPending = false): ?string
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
        if ($emailPending) {
            return null;
        }
        if ($email === null) {
            return "MBSP tidak mempunyai e-mel bagi {$staff->name}. Masukkan e-mel rasmi pegawai yang berakhir dengan ".self::OFFICIAL_EMAIL_DOMAIN.'.';
        }
        if (User::query()->whereRaw('lower(email) = ?', [$email])->exists()) {
            return "E-mel bagi {$staff->name} sudah digunakan oleh akaun iNDECS lain. Hubungi pentadbir iNDECS untuk memautkan nombor kakitangan.";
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

    private function mbspEmail(StaffRecord $staff): ?string
    {
        return filter_var($staff->email, FILTER_VALIDATE_EMAIL) ? $staff->email : null;
    }

    private function officialEmail(?string $typed): ?string
    {
        $email = strtolower(trim((string) $typed));

        return filter_var($email, FILTER_VALIDATE_EMAIL) && str_ends_with($email, self::OFFICIAL_EMAIL_DOMAIN) && strlen($email) <= 255 ? $email : null;
    }

    private function register(User $actor, StaffRecord $staff, string $email, ?string $ipAddress): User
    {
        $fromMbsp = $email === $this->mbspEmail($staff);
        $user = new User;
        $user->forceFill([
            'name' => $staff->name,
            'email' => $email,
            // Only an address MBSP itself holds counts as verified.
            'email_verified_at' => $fromMbsp ? now() : null,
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
                'role' => self::NEW_ACCOUNT_ROLE, 'mbsp_department' => $staff->departmentName, 'source' => 'perancang.settings',
                'email_source' => $fromMbsp ? 'mbsp' : 'typed_by_planner'],
            'ip_address' => $ipAddress,
        ]);

        return $user;
    }
}
