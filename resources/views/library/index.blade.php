@extends('layouts.app')
@section('title', 'Perpustakaan jabatan')
@section('content')
<div class="page-heading heading-with-action">
    <div><span class="eyebrow">Rujukan jabatan</span><h1>Perpustakaan jabatan</h1><p>Garis panduan, piawaian dan rujukan yang digunakan oleh pegawai, AIRS dan AMIRA. Hanya Penolong Pengarah jabatan boleh menambah, mengemas kini atau membatalkan dokumen.</p></div>
    @if ($canManage)<a class="button button-primary" href="{{ route('library.create') }}"><x-icon name="file-plus-2" />Tambah dokumen</a>@endif
</div>
@if (session('success'))<div class="alert alert-success" role="status"><x-icon name="circle-check" /><div>{{ session('success') }}</div></div>@endif
<form class="content-card library-filter" method="GET" action="{{ route('library.index') }}" data-library-department-form>
    <input type="hidden" name="category" value="{{ $selectedCategory ?? '' }}" data-library-category-input>
    <label class="field"><span>Jabatan</span><select name="department" onchange="this.form.requestSubmit()">@foreach ($departments as $item)<option value="{{ $item->id }}" @selected($department?->id === $item->id)>{{ $item->name }}</option>@endforeach</select></label>
    <noscript><button class="button button-secondary" type="submit">Papar</button></noscript>
</form>

@if (($totalDepartmentCount ?? 0) === 0 && ($selectedCategory ?? null) === null)
    <section class="content-card">
        <div class="empty-state compact"><x-icon name="files" /><h3>Belum ada dokumen</h3><p>Perpustakaan {{ $department?->name }} belum mempunyai dokumen rujukan.</p></div>
    </section>
@else
    <div class="library-folder" data-library-folder>
        <nav class="library-category-tabs" aria-label="Jenis dokumen" data-library-tabs>
            <a class="library-folder-tab" href="{{ route('library.index', ['department' => $department?->id]) }}" data-library-tab="" @if (($selectedCategory ?? null) === null) aria-current="page" @endif>
                <span class="library-tab-label">Semua</span><span class="library-tab-count">{{ $totalDepartmentCount ?? 0 }}</span>
            </a>
            @foreach (($categoryTabs ?? []) as $value => $label)
                <a class="library-folder-tab" href="{{ route('library.index', ['department' => $department?->id, 'category' => $value]) }}" data-library-tab="{{ $value }}" @if (($selectedCategory ?? null) === $value) aria-current="page" @endif>
                    <span class="library-tab-label">{{ $label }}</span><span class="library-tab-count">{{ $categoryCounts[$value] ?? 0 }}</span>
                </a>
            @endforeach
        </nav>

        <div class="content-card library-folder-body">
            <div class="library-folder-content" data-library-content>
                <div class="empty-state compact" data-library-empty @if ($documents->isNotEmpty()) hidden @endif>
                    <x-icon name="files" />
                    <h3>Belum ada dokumen</h3>
                    <p>Perpustakaan {{ $department?->name }} belum mempunyai dokumen rujukan bagi jenis yang dipilih.</p>
                </div>

                @foreach (($allGroupedDocuments ?? collect()) as $categoryKey => $categoryDocs)
                    <section class="library-folder-group" data-library-group="{{ $categoryKey }}" @if (($selectedCategory ?? null) !== null && $selectedCategory !== $categoryKey) hidden @endif>
                        <div class="form-section-heading library-group-heading" data-library-group-heading @if (($selectedCategory ?? null) === $categoryKey) hidden @endif>
                            <div><h2>{{ \App\Models\LibraryDocument::CATEGORIES[$categoryKey] ?? $categoryKey }}</h2></div>
                            <span class="required-note">{{ $categoryDocs->count() }} dokumen</span>
                        </div>
                        <ul class="library-list">
                            @foreach ($categoryDocs as $document)
                                <li class="{{ $document->status === 'retired' ? 'is-retired' : '' }}">
                                    <div>
                                        <h3><a href="{{ route('library.show', $document) }}">{{ $document->title }}</a></h3>
                                        <p>{{ $document->categoryLabel() }} · Versi {{ $document->current_version }}@if ($document->applicationTypes->isNotEmpty()) · {{ $document->applicationTypes->pluck('id')->join(', ') }}@endif</p>
                                    </div>
                                    <span class="status-badge {{ $document->visibility === 'public' ? 'status-info' : 'status-pending' }}">{{ \App\Models\LibraryDocument::VISIBILITIES[$document->visibility] }}</span>
                                    @if ($document->status === 'retired')<span class="status-badge status-critical">Dibatalkan</span>@endif
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endforeach
            </div>
        </div>
    </div>
    <script src="{{ asset('js/library-tabs.js') }}" defer></script>
@endif
@endsection
