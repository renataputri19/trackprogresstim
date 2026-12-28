<?php

namespace App\Http\Controllers;

use App\Models\SelarasPegawai;
use App\Models\User;
use App\Services\Selaras\Akses;
use App\Services\Selaras\Format;
use App\Services\Selaras\ImporPegawai;
use App\Services\Selaras\PencocokAkun;
use App\Services\Selaras\Pesan;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** Employee data in SELARAS: only for the manager (Kasubbag Umum). */
class SelarasPegawaiController extends Controller
{
    public function __construct()
    {
        $this->middleware(function (Request $request, $next) {
            abort_unless(Akses::kelola($request->user()), 403);

            return $next($request);
        });
    }

    public function create()
    {
        return $this->form(new SelarasPegawai(['ak_per' => SelarasPegawai::max('ak_per') ?: Carbon::now('Asia/Jakarta')->startOfMonth()]));
    }

    public function store(Request $request, PencocokAkun $pencocok)
    {
        $data = $this->validasi($request);
        $data['user_id'] ??= $pencocok->cari($data['nama']);
        $p = SelarasPegawai::create($data + ['updated_by' => $request->user()->id]);

        return redirect()->route('selaras.pegawai.show', $p)->with('selaras_ok', $p->nama.' ditambahkan.');
    }

    public function edit(SelarasPegawai $pegawai)
    {
        return $this->form($pegawai);
    }

    public function update(Request $request, SelarasPegawai $pegawai)
    {
        $pegawai->update($this->validasi($request, $pegawai) + ['updated_by' => $request->user()->id]);

        return redirect()->route('selaras.pegawai.show', $pegawai)->with('selaras_ok', 'Data '.$pegawai->nama.' disimpan.');
    }

    /** The one number that changes regularly, editable without the full form. */
    public function updateAk(Request $request, SelarasPegawai $pegawai)
    {
        $data = $request->validate($this->aturanAk(), Pesan::VALIDASI, $this->nama());
        $lama = $pegawai->angka_kredit;
        $pegawai->update([
            'angka_kredit' => $data['angka_kredit'],
            'ak_per' => Carbon::createFromFormat('!Y-m', $data['ak_per']),
            'updated_by' => $request->user()->id,
        ]);

        return back()->with('selaras_ok', 'Angka kredit '.$pegawai->nama.': '.Format::ak($lama).' → '.Format::ak($pegawai->angka_kredit).' (per '.Format::bulanTahun($pegawai->ak_per).').');
    }

    public function destroy(SelarasPegawai $pegawai)
    {
        $pegawai->delete();

        return redirect()->route('selaras.pegawai')->with('selaras_ok', $pegawai->nama.' dan PAK-nya dihapus dari SELARAS.');
    }

    public function import(Request $request, ImporPegawai $impor)
    {
        $request->validate(
            ['berkas' => ['required', 'file', 'max:5120', 'mimes:xlsx']],
            ['berkas.*' => 'Pilih berkas Excel (.xlsx), maksimal 5 MB.']
        );

        return redirect()->route('selaras.pegawai')
            ->with('selaras_impor', $impor->jalankan($request->file('berkas')->getRealPath(), $request->user()));
    }

    private function form(SelarasPegawai $pegawai)
    {
        $terpakai = SelarasPegawai::whereNotNull('user_id')->where('id', '!=', $pegawai->id ?? 0)->pluck('user_id');

        return view('selaras.pegawai.form', [
            'p' => $pegawai,
            'akun' => User::query()->whereNotIn('id', $terpakai)->orderBy('name')->get(['id', 'name', 'email']),
        ]);
    }

    /** @return array<string, mixed> */
    private function validasi(Request $request, ?SelarasPegawai $pegawai = null): array
    {
        $request->merge(['nip' => preg_replace('/\s+/', '', (string) $request->input('nip'))]);
        $data = $request->validate($this->aturanAk() + [
            'nama' => ['required', 'string', 'max:255'],
            'nip' => ['required', 'digits:18', Rule::unique('selaras_pegawai', 'nip')->ignore($pegawai?->id)],
            'nip_bps' => ['nullable', 'string', 'max:20'],
            'user_id' => ['nullable', 'integer', Rule::exists('users', 'id'), Rule::unique('selaras_pegawai', 'user_id')->ignore($pegawai?->id)],
            'jabatan' => ['required', Rule::in(config('selaras.jabatan'))],
            'jenjang' => ['required', Rule::in(array_keys(config('selaras.jenjang')))],
            'tmt_jabatan' => ['nullable', 'date_format:Y-m-d'],
            'golongan' => ['required', Rule::in(array_keys(config('selaras.pangkat')))],
            'tmt_golongan' => ['required', 'date_format:Y-m-d'],
            'pendidikan' => ['nullable', 'string', 'max:255'],
            'karpeg' => ['nullable', 'string', 'max:50'],
            'tempat_lahir' => ['nullable', 'string', 'max:100'],
            'koefisien' => ['required', 'numeric', 'gt:0', 'max:100'],
            'target_pangkat' => ['nullable', 'numeric', 'gt:0', 'max:9999'],
            'target_jenjang' => ['nullable', 'numeric', 'gt:0', 'max:9999'],
        ], Pesan::VALIDASI, $this->nama());
        $data['ak_per'] = Carbon::createFromFormat('!Y-m', $data['ak_per']);

        return $data;
    }

    /** @return array<string, array<int, mixed>> */
    private function aturanAk(): array
    {
        return [
            'angka_kredit' => ['required', 'numeric', 'min:0', 'max:9999'],
            'ak_per' => ['required', 'date_format:Y-m'],
        ];
    }

    /** @return array<string, string> */
    private function nama(): array
    {
        return [
            'angka_kredit' => 'angka kredit', 'ak_per' => 'bulan angka kredit', 'nip' => 'NIP', 'nip_bps' => 'NIP BPS',
            'user_id' => 'akun RENTAK', 'tmt_jabatan' => 'TMT jabatan', 'tmt_golongan' => 'TMT golongan',
            'karpeg' => 'nomor seri Karpeg', 'tempat_lahir' => 'tempat lahir', 'target_pangkat' => 'target kenaikan pangkat',
            'target_jenjang' => 'target kenaikan jenjang',
        ];
    }
}
