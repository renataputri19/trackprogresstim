<?php

namespace App\Http\Controllers;

use App\Models\SelarasPak;
use App\Models\SelarasPegawai;
use App\Services\Selaras\Akses;
use App\Services\Selaras\AturanTarget;
use App\Services\Selaras\Capaian;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * SELARAS pages everyone may read within their rights: the dashboard for the
 * manager and Kepala, and a personal page for each Statistisi / Prakom.
 */
class SelarasController extends Controller
{
    public function index(Request $request)
    {
        if (! Akses::lihatSemua($request->user())) {
            return $this->saya($request);
        }

        $pegawai = $this->semua();
        $tahunPak = (int) ($pegawai->max('ak_per')?->year ?? Capaian::hariIni()->year);

        return view('selaras.dashboard', [
            'pegawai' => $pegawai,
            'tahunPak' => $tahunPak,
            'pakJadi' => SelarasPak::where('tahun', $tahunPak)->distinct()->count('selaras_pegawai_id'),
            'perJenjang' => $this->perJenjang($pegawai),
            'perTahun' => $this->perTahun($pegawai),
            'prioritas' => $pegawai->filter(fn ($p) => $p->capaian()->siap() || $p->capaian()->hampir())
                ->sortBy([
                    fn ($a, $b) => $b->capaian()->siap() <=> $a->capaian()->siap(),
                    fn ($a, $b) => $b->capaian()->persenTertinggi() <=> $a->capaian()->persenTertinggi(),
                    fn ($a, $b) => strcasecmp($a->nama, $b->nama),
                ])->take(8),
        ]);
    }

    /**
     * The personal page: only your own data and no edit buttons, also for the
     * manager and Kepala (they switch here from the page with everyone).
     */
    public function saya(Request $request)
    {
        $saya = SelarasPegawai::where('user_id', $request->user()->id)->first();

        return $saya
            ? view('selaras.pegawai.show', ['p' => $saya, 'pribadi' => true, 'catatan' => null])
            : view('selaras.kosong');
    }

    public function pegawai(Request $request)
    {
        abort_unless(Akses::lihatSemua($request->user()), 403);

        return view('selaras.pegawai.index', ['pegawai' => $this->semua()->load('user:id,name,email')]);
    }

    public function show(Request $request, SelarasPegawai $pegawai)
    {
        $semua = Akses::lihatSemua($request->user());
        $milik = $pegawai->user_id !== null && $pegawai->user_id === $request->user()->id;
        abort_unless($semua || $milik, 403);

        return view('selaras.pegawai.show', [
            'p' => $pegawai,
            'pribadi' => ! $semua,
            'catatan' => Akses::kelola($request->user()) ? AturanTarget::catatan($pegawai) : null,
        ]);
    }

    public function monitoring(Request $request)
    {
        abort_unless(Akses::lihatSemua($request->user()), 403);

        $pegawai = $this->semua()->sortByDesc(fn ($p) => $p->capaian()->persenTertinggi());

        return view('selaras.monitoring', [
            'siap' => $pegawai->filter(fn ($p) => $p->capaian()->siap()),
            'hampir' => $pegawai->filter(fn ($p) => $p->capaian()->hampir()),
            'proses' => $pegawai->reject(fn ($p) => $p->capaian()->siap() || $p->capaian()->hampir()),
        ]);
    }

    public function panduan()
    {
        return view('selaras.panduan');
    }

    /** @return Collection<int, SelarasPegawai> */
    private function semua(): Collection
    {
        return SelarasPegawai::query()->orderBy('nama')->get();
    }

    /** @return array<string, int> "Statistisi Ahli Muda" => 9, in jenjang order */
    private function perJenjang(Collection $pegawai): array
    {
        $jumlah = $pegawai->countBy(fn ($p) => $p->namaJabatan());
        $hasil = [];
        foreach (config('selaras.jabatan') as $jabatan) {
            foreach (array_reverse(array_keys(config('selaras.jenjang'))) as $jenjang) {
                if ($n = $jumlah->get("$jabatan $jenjang")) {
                    $hasil["$jabatan $jenjang"] = $n;
                }
            }
        }

        return $hasil;
    }

    /**
     * In which year each employee reaches the AK for the next jenjang.
     *
     * @return array<string, array<int, string>> "Sudah" | year => names
     */
    private function perTahun(Collection $pegawai): array
    {
        $hasil = ['Sudah' => []];
        $tahun = [];
        foreach ($pegawai as $p) {
            $c = $p->capaian();
            if ($c->statusJenjang() === Capaian::SIAP) {
                $hasil['Sudah'][] = $p->nama;
            } elseif ($kapan = $c->perkiraanJenjang()) {
                $tahun[$kapan->year][] = $p->nama;
            }
        }
        if ($tahun) {
            // Keep the empty years, so the time axis stays even.
            foreach (range(min(array_keys($tahun)), max(array_keys($tahun))) as $y) {
                $hasil[(string) $y] = $tahun[$y] ?? [];
            }
        }

        return $hasil;
    }
}
