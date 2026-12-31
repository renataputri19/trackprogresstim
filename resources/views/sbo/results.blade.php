@extends('new-homepage.layouts.app')

@section('title', 'Dashboard Survei Budaya Organisasi BPS 2026')

@section('styles')
    <link rel="stylesheet" href="{{ asset('css/new-homepage/omega.css') }}?v={{ $rkv }}">
    <link rel="stylesheet" href="{{ asset('css/new-homepage/sbo.css') }}?v={{ $rkv }}">
@endsection

@php
    $num = fn ($v, $d = 2) => number_format($v, $d, ',', '.');
    $participation = $total ? floor($filled / $total * 100) : 0;
    $hasResults = $stats['responses'] > 0;
@endphp

@section('content')
<main class="omega sbo">
    <section class="omega-hero">
        <div class="container mx-auto px-4 py-12 md:py-14">
            <span class="omega-badge"><span class="dot"></span> {{ $isClosed ? 'Pengisian ditutup' : 'Pengisian berlangsung' }}</span>
            <h1 class="omega-wordmark mt-4 text-3xl sm:text-5xl">Dashboard Survei Budaya Organisasi</h1>
            <div class="mt-8 grid max-w-4xl grid-cols-2 gap-4 lg:grid-cols-4">
                <div class="rounded-2xl bg-white/10 p-4">
                    <p class="text-3xl font-bold text-white">{{ $filled }}<span class="text-lg text-emerald-200/70">/{{ $total }}</span></p>
                    <p class="mt-1 text-sm text-emerald-100/80">Sudah mengisi ({{ $participation }}%)</p>
                </div>
                <div class="rounded-2xl bg-white/10 p-4">
                    <p class="text-3xl font-bold {{ $pending ? 'text-amber-300' : 'text-white' }}">{{ count($pending) }}</p>
                    <p class="mt-1 text-sm text-emerald-100/80">Belum mengisi</p>
                </div>
                <div class="rounded-2xl bg-white/10 p-4">
                    <p class="text-3xl font-bold text-white">{{ $hasResults ? $num($stats['overall']['mean']) : '–' }}<span class="text-lg text-emerald-200/70">/6</span></p>
                    <p class="mt-1 text-sm text-emerald-100/80">Rata-rata keseluruhan</p>
                </div>
                <div class="rounded-2xl bg-white/10 p-4">
                    <p class="text-3xl font-bold text-white">{{ $hasResults ? $num($stats['overall']['positive'], 0) . '%' : '–' }}</p>
                    <p class="mt-1 text-sm text-emerald-100/80">Jawaban Setuju atau Sangat Setuju</p>
                </div>
            </div>
        </div>
    </section>

    <section class="omega-section omega-tint">
        <div class="container mx-auto space-y-10 px-4">
            <a href="{{ route('sbo.index') }}" class="inline-flex items-center gap-2 text-sm font-semibold text-brand-700 dark:text-brand-300">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m15 18-6-6 6-6"/></svg>
                Kembali ke survei
            </a>

            {{-- ============ Who has not filled it in ============ --}}
            <div class="omega-card p-6">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="sbo-h">Belum mengisi ({{ count($pending) }})</h2>
                    @if ($pending)
                        <button type="button" class="omega-btn-ghost omega-btn--sm" id="sbo-copy">Salin daftar nama</button>
                    @endif
                </div>
                @if ($pending)
                    <ul class="sbo-names">
                        @foreach ($pending as $name)<li>{{ $name }}</li>@endforeach
                    </ul>
                @else
                    <p class="mt-2 text-[color:var(--text-muted)]">Semua pegawai sudah mengisi.</p>
                @endif
            </div>

            @unless ($hasResults)
                <div class="omega-card p-10 text-center">
                    <h2 class="sbo-h">Hasil belum ditampilkan</h2>
                    <p class="mx-auto mt-2 max-w-xl text-[color:var(--text-muted)]">
                        Hasil muncul setelah minimal {{ $minBatch }} jawaban terkumpul, supaya jawaban perorangan tidak bisa ditebak.
                        Saat ini ada {{ $stats['waiting'] }} jawaban.
                    </p>
                </div>
            @else
                <p class="sbo-note">
                    Hasil dihitung dari <strong>{{ $stats['responses'] }} jawaban anonim</strong>.
                    @if ($stats['waiting'])
                        {{ $stats['waiting'] }} jawaban baru belum ikut dihitung. Dashboard bertambah per kelompok minimal {{ $minBatch }} jawaban supaya jawaban perorangan tidak bisa ditebak.
                    @endif
                </p>

                {{-- ============ Per block ============ --}}
                <div class="omega-card p-6">
                    <h2 class="sbo-h">Rata-rata per blok</h2>
                    @include('sbo.partials.legend')
                    <div class="sbo-blocks">
                        @foreach ($stats['blocks'] as $key => $block)
                            <div class="sbo-block">
                                <div>
                                    <p class="sbo-block-title">Blok {{ $key }}. {{ $block['title'] }}</p>
                                    <p class="sbo-sub">{{ $block['items'] }} pernyataan</p>
                                </div>
                                @include('sbo.partials.likert', ['row' => $block, 'labels' => true, 'class' => 'is-tall'])
                                <p class="sbo-mean"><b>{{ $num($block['mean']) }}</b> / 6</p>
                            </div>
                        @endforeach
                    </div>
                </div>

                {{-- ============ Highlights ============ --}}
                <div class="grid gap-5 lg:grid-cols-3">
                    @foreach ([
                        ['Rata-rata tertinggi', 'Yang sudah kuat.', $highest, 'mean'],
                        ['Rata-rata terendah', 'Bahan perbaikan pertama.', $lowest, 'mean'],
                        ['Jawaban paling beragam', 'Pendapat pegawai paling berbeda. Angka 0 berarti semua menjawab sama; makin besar, makin berbeda.', $mostVaried, 'spread'],
                    ] as [$title, $sub, $rows, $field])
                        <div class="omega-card p-6">
                            <h2 class="sbo-h">{{ $title }}</h2>
                            <p class="sbo-sub">{{ $sub }}</p>
                            <ol class="sbo-top">
                                @foreach ($rows as $row)
                                    <li><span class="sbo-q-no">{{ $row['code'] }}</span><span>{{ $row['text'] }}</span><b>{{ $num($row[$field]) }}</b></li>
                                @endforeach
                            </ol>
                        </div>
                    @endforeach
                </div>

                {{-- ============ Every indicator ============ --}}
                <div class="omega-card p-6">
                    <h2 class="sbo-h">Rata-rata per indikator</h2>
                    <div class="omega-toolbar mt-4">
                        <select id="sbo-block" class="omega-field" aria-label="Pilih blok">
                            <option value="">Semua blok</option>
                            @foreach ($stats['blocks'] as $key => $block)
                                <option value="{{ $key }}">Blok {{ $key }}. {{ $block['title'] }}</option>
                            @endforeach
                        </select>
                        <select id="sbo-sort" class="omega-field" aria-label="Urutkan" aria-describedby="sbo-sort-help">
                            <option value="order">Urutan kuesioner</option>
                            <option value="low">Rata-rata terendah</option>
                            <option value="high">Rata-rata tertinggi</option>
                            <option value="spread">Jawaban paling beragam</option>
                        </select>
                    </div>
                    <p class="sbo-sort-help" id="sbo-sort-help" role="status"></p>
                    @include('sbo.partials.legend')
                    <div class="sbo-row sbo-row--head" aria-hidden="true">
                        <span>Pernyataan</span><span>Sebaran jawaban</span><span>Rata-rata</span><span>Setuju + Sangat Setuju</span>
                    </div>
                    <div id="sbo-rows">
                        @foreach ($stats['items'] as $i => $item)
                            <div class="sbo-row" data-block="{{ $item['block'] }}" data-order="{{ $i }}" data-mean="{{ $item['mean'] }}" data-spread="{{ $item['spread'] }}">
                                <p class="sbo-q-text"><span class="sbo-q-no">{{ $item['code'] }}</span><span>{{ $item['text'] }}</span></p>
                                @include('sbo.partials.likert', ['row' => $item])
                                <p class="sbo-mean"><b>{{ $num($item['mean']) }}</b><span class="sbo-only-sm"> rata-rata</span></p>
                                <p class="sbo-pos">{{ $num($item['positive'], 0) }}%<span class="sbo-only-sm"> setuju + sangat setuju</span></p>
                            </div>
                        @endforeach
                    </div>
                </div>

                <details class="omega-card p-6">
                    <summary class="sbo-h cursor-pointer">Tabel angka (jumlah jawaban per skor)</summary>
                    <div class="omega-table-wrap mt-4">
                        <table class="omega-table sbo-table">
                            <thead>
                                <tr>
                                    <th>No</th>
                                    @foreach ($scale as $score => $label)<th title="{{ $label }}">Skor {{ $score }}</th>@endforeach
                                    <th>Rata-rata</th><th>Simpangan baku</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($stats['items'] as $item)
                                    <tr>
                                        <td>{{ $item['code'] }}</td>
                                        @foreach ($item['counts'] as $count)<td>{{ $count }}</td>@endforeach
                                        <td>{{ $num($item['mean']) }}</td><td>{{ $num($item['spread']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>
            @endunless
        </div>
    </section>
    <div class="sbo-tip" id="sbo-tip" hidden></div>
</main>
@endsection

@section('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    /* Copy the names, ready to paste as a reminder */
    const copy = document.getElementById('sbo-copy');
    if (copy) {
        const names = @json($pending);
        const text = 'Belum mengisi Survei Budaya Organisasi BPS 2026 (' + names.length + ' pegawai):\n'
            + names.map((n, i) => (i + 1) + '. ' + n).join('\n')
            + '\n\nIsi di: ' + @json(route('sbo.index'));
        copy.addEventListener('click', async () => {
            try {
                await navigator.clipboard.writeText(text);
                copy.textContent = 'Tersalin';
            } catch (e) {
                window.prompt('Salin teks ini:', text);
            }
            setTimeout(() => { copy.textContent = 'Salin daftar nama'; }, 2000);
        });
    }

    /* Filter + sort the indicators */
    const rows = document.getElementById('sbo-rows');
    if (rows) {
        const block = document.getElementById('sbo-block');
        const sort = document.getElementById('sbo-sort');
        const by = {
            order: (a, b) => a.dataset.order - b.dataset.order,
            low: (a, b) => a.dataset.mean - b.dataset.mean || by.order(a, b),
            high: (a, b) => b.dataset.mean - a.dataset.mean || by.order(a, b),
            spread: (a, b) => b.dataset.spread - a.dataset.spread || by.order(a, b),
        };
        const help = {
            order: 'Sesuai urutan pernyataan di survei.',
            low: 'Rata-rata = jumlah semua skor dibagi jumlah jawaban. Yang teratas paling perlu diperbaiki.',
            high: 'Rata-rata = jumlah semua skor dibagi jumlah jawaban. Yang teratas sudah paling baik.',
            spread: 'Yang teratas paling berbeda jawabannya, misalnya sebagian setuju dan sebagian tidak. Kalau semua menjawab sama, posisinya paling bawah.',
        };
        const update = () => {
            document.getElementById('sbo-sort-help').textContent = help[sort.value];
            [...rows.children].sort(by[sort.value]).forEach(r => {
                r.hidden = !!block.value && r.dataset.block !== block.value;
                rows.append(r);
            });
        };
        block.addEventListener('change', update);
        sort.addEventListener('change', update);
        update(); // the browser may restore earlier choices on reload
    }

    /* Tooltip with all six counts */
    const tip = document.getElementById('sbo-tip');
    const show = el => {
        tip.textContent = el.dataset.tip;
        tip.hidden = false;
        const r = el.getBoundingClientRect();
        const left = Math.min(Math.max(8, r.left + r.width / 2 - tip.offsetWidth / 2), innerWidth - tip.offsetWidth - 8);
        const above = r.top - tip.offsetHeight - 8;
        tip.style.left = left + 'px';
        tip.style.top = (above > 72 ? above : r.bottom + 8) + 'px';
    };
    const hide = () => { tip.hidden = true; };
    document.querySelectorAll('[data-tip]').forEach(el => {
        el.addEventListener('mouseenter', () => show(el));
        el.addEventListener('focus', () => show(el));
        el.addEventListener('mouseleave', hide);
        el.addEventListener('blur', hide);
    });
    window.addEventListener('scroll', hide, { passive: true });
});
</script>
@endsection
