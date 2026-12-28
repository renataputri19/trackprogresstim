<?php

namespace App\Http\Controllers;

use App\Models\SelarasPak;
use App\Models\SelarasPegawai;
use App\Services\Selaras\Akses;
use App\Services\Selaras\Capaian;
use App\Services\Selaras\Format;
use App\Services\Selaras\HitungPak;
use App\Services\Selaras\Pesan;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Making, printing and deleting PAK. The manager writes, Kepala only reads. */
class SelarasPakController extends Controller
{
    public function __construct(private HitungPak $hitung)
    {
    }

    public function index(Request $request)
    {
        abort_unless(Akses::lihatSemua($request->user()), 403);

        $kelola = Akses::kelola($request->user());
        $pegawai = $kelola ? SelarasPegawai::with('pak')->orderBy('nama')->get() : collect();
        $pak = SelarasPak::with('pegawai')->orderByDesc('tahun')->orderByDesc('updated_at')->orderByDesc('id')->get();
        $terakhir = $pak->sortByDesc('updated_at')->first();

        return view('selaras.pak.index', [
            'kelola' => $kelola,
            'pegawai' => $pegawai,
            'pak' => $pak,
            'pilih' => $pegawai->firstWhere('id', (int) old('selaras_pegawai_id', $request->query('pegawai'))),
            'tahun' => (int) ($pegawai->max('ak_per')?->year ?? Capaian::hariIni()->year),
            // The signatory is remembered from the last PAK.
            'pejabat' => [
                'nama' => $terakhir?->pejabat_nama,
                'nip' => $terakhir?->pejabat_nip,
                'jabatan' => $terakhir?->pejabat_jabatan ?? 'Kepala BPS Kota Batam',
            ],
        ]);
    }

    /** AK before the chosen period, for the form's live calculation. */
    public function akLama(Request $request, SelarasPegawai $pegawai)
    {
        abort_unless(Akses::kelola($request->user()), 403);
        $in = $request->validate($this->aturanPeriode());

        return response()->json([
            'ak_lama' => $this->hitung->akLama($pegawai, (int) $in['tahun'], (int) $in['bulan_awal']),
            'ak' => $pegawai->angka_kredit,
            'ak_per' => Format::bulanTahun($pegawai->ak_per),
        ]);
    }

    public function store(Request $request)
    {
        abort_unless(Akses::kelola($request->user()), 403);

        $in = $request->validate($this->aturanPeriode() + [
            'selaras_pegawai_id' => ['required', Rule::exists('selaras_pegawai', 'id')],
            'bulan_akhir' => ['required', 'integer', 'between:1,12', 'gte:bulan_awal'],
            'predikat' => ['required', Rule::in(array_keys(config('selaras.predikat')))],
            'ak_lama' => ['required', 'numeric', 'min:0', 'max:9999'],
            'nomor' => ['nullable', 'string', 'max:100'],
            'nomor_konversi' => ['nullable', 'string', 'max:100'],
            'tanggal' => ['required', 'date_format:Y-m-d'],
            'pejabat_nama' => ['required', 'string', 'max:255'],
            'pejabat_nip' => ['nullable', 'digits:18'],
            'pejabat_jabatan' => ['nullable', 'string', 'max:255'],
        ], Pesan::VALIDASI + ['bulan_akhir.gte' => 'Bulan akhir tidak boleh sebelum bulan awal.'], [
            'selaras_pegawai_id' => 'pegawai', 'ak_lama' => 'AK lama', 'pejabat_nama' => 'nama pejabat',
            'pejabat_nip' => 'NIP pejabat', 'bulan_awal' => 'bulan awal', 'bulan_akhir' => 'bulan akhir',
        ]);

        $pak = $this->hitung->simpan(SelarasPegawai::findOrFail($in['selaras_pegawai_id']), $in, $request->user());

        return redirect()->route('selaras.pak')
            ->with('selaras_ok', 'PAK '.$pak->data['nama'].' ('.$pak->periode().') disimpan dengan total '.Format::ak($pak->ak_total).' AK.')
            ->with('selaras_cetak', $pak->id);
    }

    public function cetak(Request $request, SelarasPak $pak)
    {
        abort_unless(Akses::lihatSemua($request->user()), 403);

        return view('selaras.pak.cetak', ['pak' => $pak]);
    }

    public function destroy(Request $request, SelarasPak $pak)
    {
        abort_unless(Akses::kelola($request->user()), 403);
        $kembali = $this->hitung->hapus($pak, $request->user());

        return back()->with('selaras_ok', 'PAK '.$pak->data['nama'].' ('.$pak->periode().') dihapus. '.($kembali
            ? 'Angka kredit pegawai kembali ke nilai sebelum PAK dibuat.'
            : 'Angka kredit pegawai tidak diubah.'));
    }

    /** @return array<string, array<int, string>> */
    private function aturanPeriode(): array
    {
        return [
            'tahun' => ['required', 'integer', 'between:2023,2100'],
            'bulan_awal' => ['required', 'integer', 'between:1,12'],
        ];
    }
}
