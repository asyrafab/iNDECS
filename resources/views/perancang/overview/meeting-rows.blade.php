<div class="table-wrap">
    <table class="data-table">
        <thead><tr><th>Tarikh</th><th>Mesyuarat</th><th>Bil.</th><th class="numeric">Kertas</th><th class="numeric">Lulus</th><th class="numeric">Tolak</th><th class="numeric">Pindaan</th><th class="numeric">Dalam proses</th></tr></thead>
        <tbody>
            @foreach ($rows as $row)
                <tr>
                    <td>{{ \Illuminate\Support\Carbon::parse($row->meeting_date)->timezone('Asia/Kuala_Lumpur')->format('d/m/Y') }}</td>
                    <td><a href="{{ route('perancang.meetings.show', $row->key) }}">{{ $row->committee_name ?: 'Mesyuarat tanpa nama jawatankuasa' }}</a></td>
                    <td>{{ $row->meeting_number ?: '—' }}</td>
                    <td class="numeric">{{ number_format($row->papers) }}</td>
                    <td class="numeric">{{ number_format($row->approved) }}</td>
                    <td class="numeric">{{ number_format($row->rejected) }}</td>
                    <td class="numeric">{{ number_format($row->returned) }}</td>
                    <td class="numeric">{{ number_format($row->in_process) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
