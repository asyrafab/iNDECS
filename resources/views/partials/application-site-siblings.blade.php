@if ($siteSiblings->isNotEmpty())
<section class="content-card detail-card" id="tapak-berkaitan">
    <div class="card-heading"><h2>Permohonan Pada Lot Berkaitan</h2><span class="muted">{{ $siteSiblings->count() }} rekod lain</span></div>
    <p class="muted">Rekod ini mempunyai set lot berdaftar yang sama. Sempadan tapak, fasa dan skop pembangunan masih perlu disemak; setiap permohonan, dokumen dan keputusan dikekalkan berasingan.</p>
    <div class="table-wrap"><table class="data-table">
        <thead><tr><th>Rujukan Fail Induk / iNDECS</th><th>Jenis</th><th>Cadangan</th></tr></thead>
        <tbody>
            @foreach ($siteSiblings as $related)
                <tr><td>@include('partials.file-dossier-reference', ['related' => $related])</td>
                    @if (auth()->user()->canAccessApplication($related))
                        <td>{{ $related->application_type_id }}</td><td>{{ \Illuminate\Support\Str::limit($related->title, 160) }}</td>
                    @else
                        <td colspan="2">Butiran terhad mengikut skop akses.</td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </table></div>
</section>
@endif
