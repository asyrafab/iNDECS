<?php

declare(strict_types=1);

namespace App\Services\Perancang;

use App\Contracts\DocumentScanner;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\Perancang\KmExtensionDecided;
use App\Notifications\Perancang\KmExtensionRequested;
use App\Services\Tasks\OfficerTaskService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Workshop PRC-003 Part 2: a Perancang officer links a developer's portal account to a PKM; the
 * developer then requests KM extensions online with a supporting letter, and the officer decides.
 * The fee is paid at the counter until the MBSP payment gateway exists.
 */
final class KmPortalService
{
    public const STATUSES = ['menunggu' => 'Menunggu keputusan', 'diluluskan' => 'Diluluskan', 'ditolak' => 'Ditolak', 'ditarik_balik' => 'Ditarik balik'];

    private const DISK = 'local';

    public function __construct(private readonly KmValidityService $validity, private readonly OfficerTaskService $tasks,
        private readonly DocumentScanner $scanner) {}

    /** @return Collection<int, object> active links with the developer's name and email */
    public function accessFor(Application $application): Collection
    {
        return DB::table('perancang.km_portal_access as a')->join('users as u', 'u.id', '=', 'a.user_id')
            ->where('a.application_id', $application->id)->whereNull('a.revoked_at')->orderBy('a.created_at')
            ->get(['a.id', 'a.created_at', 'u.name', 'u.email']);
    }

    public function grant(User $officer, Application $application, array $input): void
    {
        $data = Validator::make($input, ['email' => ['required', 'email', 'max:255']], [], ['email' => 'e-mel akaun portal'])->validateWithBag('km');
        $user = User::query()->whereRaw('lower(email) = ?', [mb_strtolower(trim($data['email']))])->first();
        if ($user === null || ! $user->isPublicAccount() || $user->email_verified_at === null) {
            $this->fail('email', 'Tiada akaun portal awam yang aktif dan disahkan dengan e-mel ini. Minta pemaju/PSP mendaftar dan mengesahkan e-mel di portal dahulu.');
        }
        try {
            DB::transaction(function () use ($officer, $application, $user): void {
                DB::table('perancang.km_portal_access')->insert(['application_id' => $application->id, 'user_id' => $user->id,
                    'granted_by' => $officer->id, 'created_at' => now(), 'updated_at' => now()]);
                $this->audit($application->id, 'km_portal_access_granted', $officer, [], ['user_id' => $user->id, 'email' => $user->email]);
            });
        } catch (UniqueConstraintViolationException) {
            $this->fail('email', 'Akaun portal ini sudah dipautkan kepada PKM ini.');
        }
    }

    public function revoke(User $officer, Application $application, int $accessId): void
    {
        DB::transaction(function () use ($officer, $application, $accessId): void {
            $access = DB::table('perancang.km_portal_access')->where('id', $accessId)->where('application_id', $application->id)
                ->whereNull('revoked_at')->lockForUpdate()->first() ?? abort(404);
            DB::table('perancang.km_portal_access')->where('id', $access->id)->update(['revoked_at' => now(), 'revoked_by' => $officer->id, 'updated_at' => now()]);
            $cancelled = [];
            foreach (DB::table('perancang.km_extension_requests')->where('application_id', $application->id)->where('user_id', $access->user_id)
                ->where('status', 'menunggu')->lockForUpdate()->get() as $pending) {
                DB::table('perancang.km_extension_requests')->where('id', $pending->id)->update(['status' => 'ditarik_balik', 'decided_by' => $officer->id,
                    'decided_at' => now(), 'decision_note' => 'Akses portal ditamatkan oleh pegawai.', 'updated_at' => now()]);
                $this->closeTask($officer, $pending, 'cancelled', 'Akses portal pemohon ditamatkan.');
                $cancelled[] = $pending->id;
            }
            $this->audit($application->id, 'km_portal_access_revoked', $officer, ['user_id' => $access->user_id], ['cancelled_requests' => $cancelled]);
        });
    }

    /** PKMs the developer may see: linked, not revoked. */
    public function applicationsFor(User $developer): Builder
    {
        return Application::query()->where('application_type_id', 'PKM')
            ->whereIn('id', DB::table('perancang.km_portal_access')->where('user_id', $developer->id)->whereNull('revoked_at')->select('application_id'));
    }

    public function findFor(User $developer, string $applicationId): Application
    {
        return $this->applicationsFor($developer)->with('pkm')->findOrFail($applicationId);
    }

    /** @return Collection<int, object> requests for a PKM, newest first */
    public function requests(Application $application): Collection
    {
        return DB::table('perancang.km_extension_requests as r')->join('users as u', 'u.id', '=', 'r.user_id')
            ->leftJoin('users as d', 'd.id', '=', 'r.decided_by')->where('r.application_id', $application->id)
            ->orderByDesc('r.created_at')->get(['r.*', 'u.name as requester_name', 'u.email as requester_email', 'd.name as decided_by_name']);
    }

    /** Why a new request cannot be made now, or null when it can. */
    public function blockedReason(Application $application): ?string
    {
        $pkm = $application->pkm;

        return match (true) {
            $this->validity->state($pkm) === 'tiada' => 'Tempoh sah KM ini belum direkodkan oleh Jabatan Perancang Bandar.',
            $pkm->km_permanent_at !== null => 'KM ini sudah kekal; perlanjutan tidak diperlukan.',
            DB::table('perancang.km_extensions')->where('application_id', $application->id)->count() >= KmValidityService::MAX_EXTENSIONS => 'Had 4 perlanjutan (5 tahun keseluruhan) telah dicapai.',
            DB::table('perancang.km_extension_requests')->where('application_id', $application->id)->where('status', 'menunggu')->exists() => 'Permohonan perlanjutan sebelum ini masih menunggu keputusan.',
            default => null,
        };
    }

    public function submit(User $developer, Application $application, array $input): string
    {
        $data = Validator::make($input, [
            'notes' => ['nullable', 'string', 'max:2000'],
            'letter' => ['required', 'file', 'mimetypes:application/pdf', 'extensions:pdf', 'max:20480'],
        ], [], ['letter' => 'surat permohonan', 'notes' => 'catatan'])->validate();
        if (($reason = $this->blockedReason($application)) !== null) {
            throw ValidationException::withMessages(['letter' => $reason]);
        }

        /** @var UploadedFile $letter */
        $letter = $data['letter'];
        try {
            $this->scanner->assertClean($letter->getRealPath());
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['letter' => $exception->errors()['document'][0] ?? 'Dokumen gagal imbasan keselamatan.']);
        }
        $id = (string) Str::ulid();
        $path = $letter->storeAs('km-extension-requests/'.$id, 'surat.pdf', self::DISK);
        if (! is_string($path) || $path === '') {
            throw ValidationException::withMessages(['letter' => 'Surat tidak dapat disimpan. Sila cuba semula.']);
        }
        try {
            DB::transaction(function () use ($developer, $application, $data, $letter, $id, $path): void {
                DB::table('perancang.km_extension_requests')->insert(['id' => $id, 'application_id' => $application->id, 'user_id' => $developer->id,
                    'status' => 'menunggu', 'notes' => filled($data['notes'] ?? null) ? trim($data['notes']) : null, 'letter_path' => $path,
                    'letter_name' => mb_substr($letter->getClientOriginalName(), 0, 255), 'letter_size' => $letter->getSize(),
                    'letter_sha256' => hash_file('sha256', Storage::disk(self::DISK)->path($path)), 'created_at' => now(), 'updated_at' => now()]);
                $this->audit($application->id, 'km_extension_requested', $developer, [], ['request_id' => $id]);
                $pic = $application->assignee;
                $task = null;
                if ($pic !== null) {
                    try {
                        $task = $this->tasks->createForAssignee($developer, $application, $pic, 'Permohonan perlanjutan KM dari portal',
                            'Semak surat permohonan dan rekod keputusan dalam bahagian Tempoh sah KM.', now('Asia/Kuala_Lumpur')->addDays(14)->toDateString());
                    } catch (ValidationException) {
                        $task = null;
                    }
                }
                if ($task !== null) {
                    DB::table('perancang.km_extension_requests')->where('id', $id)->update(['task_id' => $task->id]);
                    DB::afterCommit(fn () => $this->notify($pic, new KmExtensionRequested($application, $developer)));
                } else {
                    // No PIC who can take the task: the request still waits on the PKM page for any officer.
                    $this->audit($application->id, 'km_extension_request_unassigned', $developer, [], ['request_id' => $id]);
                }
            });
        } catch (UniqueConstraintViolationException) {
            Storage::disk(self::DISK)->deleteDirectory('km-extension-requests/'.$id);
            throw ValidationException::withMessages(['letter' => 'Permohonan perlanjutan sebelum ini masih menunggu keputusan.']);
        } catch (Throwable $exception) {
            Storage::disk(self::DISK)->deleteDirectory('km-extension-requests/'.$id);
            throw $exception;
        }

        return $id;
    }

    public function withdraw(User $developer, string $requestId): void
    {
        DB::transaction(function () use ($developer, $requestId): void {
            $request = DB::table('perancang.km_extension_requests as r')->where('r.id', $requestId)->where('r.user_id', $developer->id)
                ->whereExists(fn ($access) => $access->from('perancang.km_portal_access as a')->whereColumn('a.application_id', 'r.application_id')
                    ->whereColumn('a.user_id', 'r.user_id')->whereNull('a.revoked_at'))
                ->lockForUpdate()->first(['r.*']) ?? abort(404);
            if ($request->status !== 'menunggu') {
                throw ValidationException::withMessages(['request' => 'Permohonan ini sudah diputuskan.']);
            }
            DB::table('perancang.km_extension_requests')->where('id', $requestId)->update(['status' => 'ditarik_balik', 'updated_at' => now()]);
            $this->closeTask($developer, $request, 'cancelled', 'Pemohon menarik balik permohonan perlanjutan.');
            $this->audit($request->application_id, 'km_extension_request_withdrawn', $developer, [], ['request_id' => $requestId]);
        });
    }

    public function approve(User $officer, object $request, array $input): void
    {
        DB::transaction(function () use ($officer, $request, $input): void {
            $locked = $this->lockPending($request->id);
            $application = Application::query()->findOrFail($locked->application_id);
            $this->validity->extend($officer, $application, ['approved_on' => $input['approved_on'] ?? null, 'letter_reference' => $input['letter_reference'] ?? null,
                'notes' => 'Permohonan portal '.$locked->id], 'portal');
            $extension = DB::table('perancang.km_extensions')->where('application_id', $application->id)->orderByDesc('sequence')->value('id');
            DB::table('perancang.km_extension_requests')->where('id', $locked->id)->update(['status' => 'diluluskan', 'decided_by' => $officer->id,
                'decided_at' => now(), 'extension_id' => $extension, 'updated_at' => now()]);
            $this->audit($application->id, 'km_extension_request_approved', $officer, [], ['request_id' => $locked->id, 'extension_id' => $extension]);
            $this->closeTask($officer, $locked, 'completed', 'Perlanjutan diluluskan.');
            $this->notifyApplicant($locked->user_id, $application, 'diluluskan', null);
        });
    }

    public function reject(User $officer, object $request, array $input): void
    {
        $data = Validator::make($input, ['decision_note' => ['required', 'string', 'max:2000']], [], ['decision_note' => 'sebab ditolak'])->validateWithBag('km');

        DB::transaction(function () use ($officer, $request, $data): void {
            $locked = $this->lockPending($request->id);
            DB::table('perancang.km_extension_requests')->where('id', $locked->id)->update(['status' => 'ditolak', 'decided_by' => $officer->id,
                'decided_at' => now(), 'decision_note' => trim($data['decision_note']), 'updated_at' => now()]);
            $application = Application::query()->findOrFail($locked->application_id);
            $this->audit($application->id, 'km_extension_request_rejected', $officer, [], ['request_id' => $locked->id, 'reason' => trim($data['decision_note'])]);
            $this->closeTask($officer, $locked, 'completed', 'Permohonan perlanjutan ditolak.');
            $this->notifyApplicant($locked->user_id, $application, 'ditolak', trim($data['decision_note']));
        });
    }

    public function findRequest(string $id): object
    {
        return DB::table('perancang.km_extension_requests')->where('id', $id)->first() ?? abort(404);
    }

    public function letterPath(object $request): string
    {
        abort_unless(Storage::disk(self::DISK)->exists($request->letter_path), 404);

        return Storage::disk(self::DISK)->path($request->letter_path);
    }

    private function closeTask(User $actor, object $request, string $status, string $note): void
    {
        if (filled($request->task_id ?? null)) {
            $this->tasks->closeForSystem($actor, (string) $request->task_id, $status, $note);
        }
    }

    private function lockPending(string $id): object
    {
        $request = DB::table('perancang.km_extension_requests')->where('id', $id)->lockForUpdate()->first() ?? abort(404);
        if ($request->status !== 'menunggu') {
            $this->fail('request', 'Permohonan ini sudah diputuskan atau ditarik balik.');
        }

        return $request;
    }

    private function notifyApplicant(int $userId, Application $application, string $decision, ?string $note): void
    {
        $user = User::query()->find($userId);
        $hasAccess = DB::table('perancang.km_portal_access')->where('application_id', $application->id)->where('user_id', $userId)->whereNull('revoked_at')->exists();
        if ($user !== null && $user->is_active && $hasAccess) {
            DB::afterCommit(fn () => $this->notify($user, new KmExtensionDecided($application, $decision, $note)));
        }
    }

    private function notify(User $user, object $notification): void
    {
        try {
            $user->notify($notification);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function audit(string $id, string $event, User $actor, array $before, array $after): void
    {
        AuditLog::query()->create(['auditable_type' => Application::class, 'auditable_id' => $id, 'event' => $event, 'actor_id' => $actor->id,
            'before_values' => $before, 'after_values' => $after, 'ip_address' => request()?->ip()]);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message])->errorBag('km');
    }
}
