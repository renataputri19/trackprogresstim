{{-- Printed PAK, following Lampiran II angka 12 (Penetapan) and angka 10
     (Konversi) of Peraturan BKN Nomor 3 Tahun 2023. Signed by hand or through
     the official e-sign afterwards, so nothing here claims it is signed. --}}
@php
    use App\Services\Selaras\Format;
    use Illuminate\Support\Carbon;

    $d = $pak->data;
    $tgl = fn ($k) => ! empty($d[$k]) ? Format::tanggal(Carbon::parse($d[$k])) : null;
    $aturan = config('selaras.jenjang.'.$d['jenjang']);
    $golongan = array_keys(config('selaras.pangkat'));
    $golBerikut = $golongan[array_search($d['golongan'], $golongan, true) + 1] ?? null;
    $diUjung = $d['golongan'] === array_key_last($aturan['golongan']);

    $selisih = fn ($target) => $target ? round($pak->ak_total - $target, 3) : null;
    $sPangkat = $selisih($d['target_pangkat']);
    $sJenjang = $selisih($d['target_jenjang']);
    // "Dapat" for the jenjang when its AK is reached; otherwise for the pangkat,
    // unless that pangkat belongs to the next jenjang.
    $dapatJenjang = $aturan['berikut'] && $sJenjang !== null && $sJenjang >= 0;
    $dapatPangkat = ! $diUjung && $golBerikut && $sPangkat !== null && $sPangkat >= 0;
    $dapat = $dapatJenjang || $dapatPangkat;
    $tujuan = $dapatJenjang || $diUjung ? $aturan['berikut'] : $d['jenjang'];
    $tujuanGol = $dapatJenjang && ! $diUjung ? $d['golongan'] : $golBerikut;

    $orang = [
        'Nama' => $d['nama'],
        'NIP' => $d['nip'],
        'Nomor Seri KARPEG' => $d['karpeg'] ?? null,
        'Tempat/Tgl. Lahir' => trim(($d['tempat_lahir'] ?? '').(! empty($d['tempat_lahir']) && $tgl('tanggal_lahir') ? ', ' : '').$tgl('tanggal_lahir')),
        'Jenis Kelamin' => $d['jenis_kelamin'] ?? null,
        'Pangkat/Golongan Ruang/TMT' => config('selaras.pangkat.'.$d['golongan']).' / '.$d['golongan'].' / '.$tgl('tmt_golongan'),
        'Jabatan/TMT' => $d['jabatan'].' '.$d['jenjang'].($tgl('tmt_jabatan') ? ' / '.$tgl('tmt_jabatan') : ''),
        'Unit Kerja' => config('selaras.unit_kerja'),
        'Instansi' => config('selaras.instansi'),
    ];
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>PAK {{ $pak->tahun }} - {{ explode(',', $d['nama'])[0] }}</title>
<style>
    * { box-sizing:border-box; }
    body { margin:0; background:#e5e9ea; color:#000; font:10.5pt/1.35 Arial, Helvetica, sans-serif; }
    .alat { position:sticky; top:0; display:flex; gap:12px; align-items:center; justify-content:center; padding:12px; background:#fff; border-bottom:1px solid #cfd9dc; font-size:14px; }
    .alat button { padding:9px 18px; border:0; border-radius:8px; background:#0f766e; color:#fff; font:600 14px Arial; cursor:pointer; }
    .lembar { width:210mm; min-height:297mm; margin:16px auto; padding:14mm 16mm; background:#fff; box-shadow:0 4px 18px rgba(0,0,0,.14); }
    h1 { margin:0; font-size:13pt; text-align:center; }
    .tengah { text-align:center; margin:2px 0 0; }
    .atas { display:flex; justify-content:space-between; gap:12px; margin:14px 0 6px; }
    table { width:100%; border-collapse:collapse; }
    td, th { border:1px solid #000; padding:3.5px 6px; vertical-align:top; font-weight:normal; text-align:left; }
    th { font-weight:bold; text-align:center; vertical-align:middle; }
    .n { width:28px; text-align:center; } .a { text-align:right; white-space:nowrap; } .c { text-align:center; } .b, .b td { font-weight:bold; }
    table + table { margin-top:-1px; }
    .ttd { display:flex; justify-content:space-between; gap:24px; margin-top:18px; break-inside:avoid; }
    .ttd > div:first-child { flex:1; font-size:9pt; } .ttd > div:last-child { width:74mm; }
    .ttd ol { margin:2px 0 0; padding-left:16px; } .ruang { height:24mm; }
    @media print { @page { size:A4; margin:0; } body { background:#fff; } .alat { display:none; } .lembar { margin:0; box-shadow:none; min-height:0; height:296mm; overflow:hidden; } .lembar + .lembar { break-before:page; } }
</style>
</head>
<body>
<div class="alat"><button type="button" onclick="window.print()">Cetak / simpan PDF</button><span>2 halaman A4: Penetapan Angka Kredit dan Konversi Predikat Kinerja</span></div>

<section class="lembar">
    <h1>PENETAPAN ANGKA KREDIT</h1>
    <p class="tengah">NOMOR {{ $pak->nomor ?: '........................................' }}</p>
    <div class="atas"><span>Instansi: {{ config('selaras.instansi') }}</span><span>Masa Penilaian: {{ $pak->periode() }}</span></div>
    <table>
        <tr class="b"><td class="n">I</td><td colspan="3" class="c">KETERANGAN PERORANGAN</td></tr>
        @foreach($orang as $k => $isi)
            <tr>@if($loop->first)<td class="n" rowspan="{{ count($orang) }}"></td>@endif<td class="n">{{ $loop->iteration }}</td><td style="width:36%">{{ $k }}</td><td>{{ $isi ?: '-' }}</td></tr>
        @endforeach
    </table>
    <table>
        <tr><th colspan="6">HASIL PENILAIAN ANGKA KREDIT</th></tr>
        <tr><th class="n">II</th><th>PENETAPAN ANGKA KREDIT</th><th>LAMA</th><th>BARU</th><th>JUMLAH</th><th>KETERANGAN</th></tr>
        @foreach([
            ['AK Dasar yang diberikan', null, null],
            ['AK JF lama', null, null],
            ['AK Penyesuaian/Penyetaraan', null, null],
            ['AK Konversi', $pak->ak_lama, $pak->ak_konversi],
            ['AK yang diperoleh dari peningkatan pendidikan', null, null],
        ] as [$nama, $lama, $baru])
            <tr><td class="n">{{ $loop->iteration }}</td><td>{{ $nama }}</td>
                <td class="a">{{ $lama === null ? '-' : Format::ak3($lama) }}</td><td class="a">{{ $baru === null ? '-' : Format::ak3($baru) }}</td><td class="a">{{ $baru === null ? '-' : Format::ak3($lama + $baru) }}</td><td></td></tr>
        @endforeach
        <tr class="b"><td colspan="2">JUMLAH ANGKA KREDIT KUMULATIF</td><td class="a">{{ Format::ak3($pak->ak_lama) }}</td><td class="a">{{ Format::ak3($pak->ak_konversi) }}</td><td class="a">{{ Format::ak3($pak->ak_total) }}</td><td></td></tr>
    </table>
    <table>
        <tr><th style="width:60%">Keterangan</th><th>Pangkat</th><th>Jenjang Jabatan</th></tr>
        <tr><td>Angka Kredit minimal yang harus dipenuhi untuk kenaikan pangkat/jenjang</td><td class="a">{{ Format::ak3($d['target_pangkat']) ?: '-' }}</td><td class="a">{{ Format::ak3($d['target_jenjang']) ?: '-' }}</td></tr>
        <tr><td>{{ $sPangkat === null ? 'Kelebihan/Kekurangan' : ($sPangkat >= 0 ? 'Kelebihan' : 'Kekurangan') }} Angka Kredit yang harus dicapai untuk kenaikan pangkat</td><td class="a">{{ $sPangkat === null ? '-' : Format::ak3(abs($sPangkat)) }}</td><td></td></tr>
        <tr><td>{{ $sJenjang === null ? 'Kelebihan/Kekurangan' : ($sJenjang >= 0 ? 'Kelebihan' : 'Kekurangan') }} Angka Kredit yang harus dicapai untuk kenaikan jenjang</td><td></td><td class="a">{{ $sJenjang === null ? '-' : Format::ak3(abs($sJenjang)) }}</td></tr>
        @if($tujuan)
        <tr class="b"><td colspan="3" class="c">{{ $dapat ? 'DAPAT' : 'TIDAK DAPAT' }} DIPERTIMBANGKAN UNTUK KENAIKAN {{ $dapatJenjang || (! $dapat && $diUjung) ? 'JENJANG JABATAN' : 'PANGKAT' }} SETINGKAT LEBIH TINGGI MENJADI {{ mb_strtoupper($d['jabatan']) }} JENJANG {{ mb_strtoupper($tujuan) }}@if($tujuanGol) PANGKAT/GOLONGAN RUANG {{ mb_strtoupper(config('selaras.pangkat.'.$tujuanGol)) }}, {{ $tujuanGol }}@endif</td></tr>
        @endif
    </table>
    <div class="ttd">
        <div>ASLI Penetapan Angka Kredit untuk:<br>Jabatan Fungsional yang bersangkutan.<br><br>Tembusan disampaikan kepada:<ol><li>Pimpinan Instansi Pengusul;</li><li>Pejabat Penilai Kinerja;</li><li>Sekretaris Tim Penilai yang bersangkutan; dan</li><li>Pejabat Pimpinan Tinggi Pratama yang membidangi kepegawaian/Bagian yang membidangi kepegawaian yang bersangkutan.</li></ol></div>
        @include('selaras.pak._ttd')
    </div>
</section>

<section class="lembar">
    <h1>KONVERSI PREDIKAT KINERJA KE ANGKA KREDIT</h1>
    <p class="tengah">NOMOR {{ $pak->nomor_konversi ?: '........................................' }}</p>
    <div class="atas"><span>Instansi: {{ config('selaras.instansi') }}</span><span>Periode: {{ $pak->periode() }}</span></div>
    <table>
        <tr class="b"><td colspan="3" class="c">PEJABAT FUNGSIONAL YANG DINILAI</td></tr>
        @foreach($orang as $k => $isi)
            <tr><td class="n">{{ $loop->iteration }}</td><td style="width:36%">{{ $k }}</td><td>{{ $isi ?: '-' }}</td></tr>
        @endforeach
    </table>
    <table>
        <tr><th colspan="4">KONVERSI PREDIKAT KINERJA KE ANGKA KREDIT</th></tr>
        <tr><th colspan="2">Hasil Penilaian Kinerja</th><th rowspan="2">Koefisien per tahun</th><th rowspan="2">Angka Kredit yang didapat{{ $pak->jumlahBulan() < 12 ? ' ('.$pak->jumlahBulan().'/12 × kolom 2 × kolom 3)' : ' (kolom 2 × kolom 3)' }}</th></tr>
        <tr><th>PREDIKAT</th><th>PROSENTASE</th></tr>
        <tr><td class="c">1</td><td class="c">2</td><td class="c">3</td><td class="c">4</td></tr>
        <tr class="b"><td class="c">{{ $pak->predikat }}</td><td class="c">{{ $pak->persentase }}%</td><td class="c">{{ Format::ak($pak->koefisien) }}</td><td class="c">{{ Format::ak3($pak->ak_konversi) }}</td></tr>
    </table>
    <div class="ttd">
        <div>Tembusan disampaikan kepada:<ol><li>Jabatan Fungsional yang bersangkutan;</li><li>Ketatausahaan unit kerja;</li><li>Kepala Biro Kepegawaian; dan</li><li>Pejabat lain yang dianggap perlu.</li></ol></div>
        @include('selaras.pak._ttd')
    </div>
</section>
</body>
</html>
