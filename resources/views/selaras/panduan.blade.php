@extends('selaras.layout')
@use('App\Services\Selaras\Format')
@section('title', 'Regulasi & panduan — SELARAS')
@section('judul', 'Regulasi & panduan')
@section('ket', 'Aturan yang dipakai SELARAS untuk menghitung angka kredit, dan cara membacanya.')
@section('selaras')
<div class="sl-grid sl-main-side">
    <div class="sl-stack">
        <section class="sl-card sl-flush">
            <div class="sl-card-head"><div><h2>Kebutuhan angka kredit</h2><p class="sl-sub">Angka kumulatif dalam satu jenjang</p></div></div>
            <div class="sl-scroll"><table class="sl-table is-kartu">
                <thead><tr><th>Jenjang</th><th class="num">AK per tahun (Baik)</th><th>Naik pangkat dari</th><th>Naik jenjang</th></tr></thead>
                <tbody>
                @foreach(config('selaras.jenjang') as $nama => $a)
                    <tr>
                        <td><strong>{{ $nama }}</strong></td>
                        <td class="num" data-label="AK per tahun (Baik)"><span>{{ Format::ak($a['koefisien']) }}</span></td>
                        <td data-label="Naik pangkat dari"><span>{{ collect($a['golongan'])->filter()->map(fn ($t, $g) => $g.': '.Format::ak($t))->implode(', ') }}</span></td>
                        <td data-label="Naik jenjang"><span>{{ $a['berikut'] ? Format::ak($a['target']).' ke '.$a['berikut'] : 'Jenjang puncak' }}</span></td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            <p class="sl-muted" style="padding:1rem 1.5rem 1.35rem">Pengecualian: Terampil yang diangkat mulai II/c cukup 40 untuk naik ke Mahir, dan Ahli Pertama yang diangkat mulai III/b cukup 50 untuk naik ke Ahli Muda.</p>
        </section>
        <section class="sl-card">
            <h2>Syarat kenaikan</h2>
            <div class="sl-grid sl-2" style="margin-top:1rem;font-size:.88rem">
                <div><h3 style="font-size:.92rem;font-weight:700">Pangkat</h3><ul style="list-style:disc;padding-left:1.1rem;margin:.4rem 0 0"><li>Paling singkat 2 tahun dalam pangkat terakhir</li><li>Angka kredit terpenuhi</li><li>Predikat kinerja paling rendah Baik dalam 2 tahun terakhir</li></ul></div>
                <div><h3 style="font-size:.92rem;font-weight:700">Jenjang</h3><ul style="list-style:disc;padding-left:1.1rem;margin:.4rem 0 0"><li>Tersedia kebutuhan jabatan</li><li>Angka kredit kumulatif terpenuhi</li><li>Predikat kinerja paling rendah Baik dalam 1 tahun terakhir</li><li>Lulus uji kompetensi</li></ul></div>
            </div>
            <p class="sl-muted" style="margin-top:1rem">Bila kenaikan pangkat bersamaan dengan kenaikan jenjang, jenjang dinaikkan lebih dulu, lalu pangkat diusulkan dengan angka kredit yang sama. SELARAS memeriksa angka kredit dan masa 2 tahun; predikat, formasi, dan uji kompetensi tetap diperiksa Subbagian Umum.</p>
        </section>
    </div>
    <div class="sl-stack">
        <section class="sl-card">
            <h2>Konversi predikat SKP</h2>
            <dl class="sl-dl">@foreach(config('selaras.predikat') as $nama => $persen)<div><dt>{{ $nama }}</dt><dd>{{ $persen }}%</dd></div>@endforeach</dl>
            <p class="sl-muted" style="margin-top:.8rem">Angka kredit = jumlah bulan ÷ 12 × persentase × AK per tahun. Contoh Ahli Pertama, setahun penuh, Sangat Baik: 12/12 × 150% × 12,5 = 18,75.</p>
        </section>
        <section class="sl-card">
            <h2>Dasar hukum</h2>
            <p style="margin:.6rem 0;font-size:.88rem">Peraturan BKN Nomor 3 Tahun 2023 tentang Angka Kredit, Kenaikan Pangkat, dan Jenjang Jabatan Fungsional.</p>
            <a href="{{ config('selaras.regulasi_url') }}" target="_blank" rel="noopener" style="font-size:.88rem">Buka di situs BPK</a>
        </section>
    </div>
</div>
@endsection
