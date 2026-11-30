{{-- Workshop LSK-001 / LSK-002 (Wave 3): referrals of this record, the send form and the Landskap detection alert. --}}
@php
    $referralService = app(\App\Services\Referrals\DepartmentReferralService::class);
    $referralList = $referralService->forApplication($application);
    $canRefer = auth()->check() && $referralService->canSend(auth()->user(), $application);
    $referralAlert = auth()->check() ? app(\App\Services\Referrals\ReferralDetector::class)->alert(auth()->user(), $application, 'JLAND', $canRefer) : null;
    // Old input belongs to this form only when it was this form that failed (other forms also post "reason").
    $referralOld = fn (string $key) => old('_form') === 'referral' ? old($key) : null;
    $referralErrors = $errors->getBag('referral');
    $referralDepartments = collect($referralService->departments())->except($application->responsible_department_id);
    $openTo = $referralList->filter->isOpen()->pluck('to_department_id')->all();
@endphp
@if ($canRefer || $referralList->isNotEmpty())
    @if ($referralAlert)
        <div class="alert alert-error referral-alert" role="alert" id="amaran-rujukan">
            <x-icon name="circle-alert" />
            <div>
                <strong>Perlu rujukan Landskap</strong>
                <p>iNDECS menemui perkataan berkaitan Landskap dalam permohonan ini:
                    @foreach ($referralAlert['sources'] as $source => $words)
                        <span class="referral-source">{{ $source }}: <strong>{{ implode(', ', $words) }}</strong></span>
                    @endforeach
                </p>
                <div class="referral-alert-actions">
                    <form method="POST" action="{{ route('referrals.store', $application) }}">
                        @csrf
                        <input type="hidden" name="to_department_id" value="JLAND">
                        <input type="hidden" name="from_detection" value="1">
                        <input type="hidden" name="_form" value="referral">
                        <input type="hidden" name="reason" value="Mohon ulasan Jabatan Landskap. iNDECS mengesan: {{ implode(', ', $referralAlert['terms']) }}.">
                        <button type="submit" class="button button-primary">Rujuk kepada Landskap</button>
                    </form>
                    <form method="POST" action="{{ route('referrals.dismiss', $application) }}">
                        @csrf
                        <input type="hidden" name="fingerprint" value="{{ $referralAlert['fingerprint'] }}">
                        <button type="submit" class="button button-ghost" data-confirm="Abaikan amaran ini? Amaran akan muncul semula jika teks berkaitan berubah.">Abaikan</button>
                    </form>
                </div>
            </div>
        </div>
    @endif

    <section class="content-card detail-card" id="rujukan-jabatan">
        <div class="card-heading"><div><span class="eyebrow">Ulasan jabatan lain</span><h2>Rujukan jabatan</h2></div></div>

        @if ($referralErrors->any())
            <div class="alert alert-error" role="alert"><x-icon name="circle-alert" /><div>@foreach ($referralErrors->all() as $error)<p>{{ $error }}</p>@endforeach</div></div>
        @endif

        @if ($referralList->isEmpty())
            <p class="muted">Belum ada rujukan kepada jabatan lain.</p>
        @else
            <ul class="referral-list">
                @foreach ($referralList as $referral)
                    <li class="referral-item">
                        <div class="referral-item-head">
                            <strong>{{ $referral->toDepartment?->name }}</strong>
                            <span @class(['referral-status', 'referral-status-'.$referral->status])>{{ $referral->statusLabel() }}</span>
                            @if ($referral->isOverdue())<span class="timer-overdue">Lewat</span>@endif
                        </div>
                        <p class="referral-reason">{{ $referral->reason }}</p>
                        <small class="muted">Dirujuk oleh {{ $referral->requester?->name }} pada {{ $referral->created_at->timezone('Asia/Kuala_Lumpur')->format('d/m/Y') }}@if ($referral->reply_by) · jawapan sebelum {{ $referral->reply_by->format('d/m/Y') }}@endif @if ($referral->taker && $referral->status === 'diambil') · diambil oleh {{ $referral->taker->name }}@endif</small>
                        @if ($referral->status === 'dijawab')
                            <div class="referral-reply">
                                <strong>{{ $referral->positionLabel() }}</strong>
                                @if ($referral->comments)<p class="referral-comments">{{ $referral->comments }}</p>@endif
                                <small class="muted">{{ $referral->replier?->name }} · {{ $referral->replied_at?->timezone('Asia/Kuala_Lumpur')->format('d/m/Y H:i') }}</small>
                            </div>
                        @endif
                        @if ($canRefer && $referral->isOpen())
                            <form method="POST" action="{{ route('referrals.withdraw', $referral) }}">
                                @csrf
                                <button type="submit" class="button button-ghost button-small" data-confirm="Tarik balik rujukan ini?">Tarik balik</button>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($canRefer)
            <details class="referral-send" @if ($referralErrors->hasAny(['to_department_id', 'reason', 'reply_by'])) open @endif>
                <summary>Rujuk kepada jabatan</summary>
                <form method="POST" action="{{ route('referrals.store', $application) }}" class="application-form">
                    @csrf
                    <input type="hidden" name="_form" value="referral">
                    <label class="field">
                        <span>Jabatan <b>*</b></span>
                        <select name="to_department_id" required>
                            <option value="">Pilih jabatan</option>
                            @foreach ($referralDepartments as $id => $name)
                                <option value="{{ $id }}" @selected($referralOld('to_department_id') === $id) @disabled(in_array($id, $openTo, true))>{{ $name }}{{ in_array($id, $openTo, true) ? ' (rujukan belum dijawab)' : '' }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="field">
                        <span>Perkara yang dirujuk <b>*</b></span>
                        <textarea name="reason" rows="3" maxlength="2000" required>{{ $referralOld('reason') }}</textarea>
                    </label>
                    <label class="field">
                        <span>Jawapan diperlukan sebelum</span>
                        <input type="date" name="reply_by" value="{{ $referralOld('reply_by') }}" min="{{ now('Asia/Kuala_Lumpur')->toDateString() }}">
                    </label>
                    <button type="submit" class="button button-secondary">Hantar rujukan</button>
                </form>
            </details>
        @endif
    </section>
@endif
