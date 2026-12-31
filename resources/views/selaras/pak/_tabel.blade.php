@use('App\Services\Selaras\Format')
@if($pak->isEmpty())
    <p class="sl-empty">Belum ada PAK yang dibuat.</p>
@else
<div class="sl-scroll"><table class="sl-table is-kartu">
    <thead><tr>@if($denganNama)<th>Pegawai</th>@endif<th>Periode</th><th>Predikat</th><th class="num">AK lama</th><th class="num">AK baru</th><th class="num">Jumlah</th><th>Nomor</th><th><span class="sr-only">Aksi</span></th></tr></thead>
    <tbody>
    @foreach($pak as $x)
        <tr>
            @if($denganNama)<td><a class="sl-person" href="{{ route('selaras.pegawai.show', $x->selaras_pegawai_id) }}">{{ $x->data['nama'] }}</a><span class="muted">{{ $x->data['jabatan'] }} {{ $x->data['jenjang'] }}</span></td>@endif
            <td data-label="Periode">{{ $x->periode() }}</td>
            <td data-label="Predikat">{{ $x->predikat }} ({{ $x->persentase }}%)</td>
            <td class="num" data-label="AK lama">{{ Format::ak3($x->ak_lama) }}</td>
            <td class="num" data-label="AK baru">{{ Format::ak3($x->ak_konversi) }}</td>
            <td class="num" data-label="Jumlah"><strong>{{ Format::ak3($x->ak_total) }}</strong></td>
            <td data-label="Nomor">{{ $x->nomor ?: 'Belum diisi' }}</td>
            <td><div class="sl-row-actions">
                <a class="sl-mini" href="{{ route('selaras.pak.cetak', $x) }}" target="_blank" rel="noopener">Cetak</a>
                @if($kelola)
                <form method="POST" action="{{ route('selaras.pak.destroy', $x) }}" onsubmit="return confirm(@js('Hapus PAK '.$x->data['nama'].' ('.$x->periode().')?'))">@csrf @method('DELETE')<button class="sl-mini is-danger">Hapus</button></form>
                @endif
            </div></td>
        </tr>
    @endforeach
    </tbody>
</table></div>
@endif
