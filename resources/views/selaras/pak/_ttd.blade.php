<div>Ditetapkan di {{ config('selaras.kota') }}<br>Pada tanggal {{ \App\Services\Selaras\Format::tanggal($pak->tanggal) }}<br>Pejabat Penilai Kinerja,
    @if($pak->pejabat_jabatan) <br>{{ $pak->pejabat_jabatan }} @endif
    <div class="ruang"></div><b>{{ $pak->pejabat_nama }}</b>
    @if($pak->pejabat_nip) <br>NIP. {{ $pak->pejabat_nip }} @endif
</div>
