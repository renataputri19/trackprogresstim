@extends('new-homepage.layouts.app')

@section('title', config('sbo.title'))

@section('styles')
    <link rel="stylesheet" href="{{ asset('css/new-homepage/omega.css') }}?v={{ $rkv }}">
    <link rel="stylesheet" href="{{ asset('css/new-homepage/sbo.css') }}?v={{ $rkv }}">
@endsection

@php
    $scale = config('sbo.scale');
    $canFill = $employee && ! $hasFilled && ! $isClosed;
    $initials = $employee
        ? \Illuminate\Support\Str::of($employee)->explode(' ')->take(2)->map(fn ($w) => mb_substr($w, 0, 1))->implode('')
        : '';
@endphp

@section('content')
<main class="omega sbo">
    <section class="omega-hero">
        <div class="container mx-auto px-4 py-12 md:py-14">
            <p class="omega-kicker omega-reveal"><span>BPS Kota Batam</span></p>
            <h1 class="omega-wordmark omega-reveal mt-4 text-4xl sm:text-5xl" data-delay="1">Survei Budaya Organisasi<br>BPS 2026</h1>
            <p class="omega-reveal mt-4 max-w-2xl text-emerald-50/80" data-delay="1">
                {{ $totalQuestions }} pernyataan tentang budaya kerja, pimpinan, dan lingkungan organisasi di unit kerja kita.
                Jawaban disimpan tanpa nama.
            </p>
        </div>
    </section>

    <section id="survei" class="omega-section omega-tint scroll-mt-20">
        <div class="container mx-auto px-4">
            <div class="mx-auto max-w-3xl">

                @if ($errors->any())
                    <div class="omega-alert omega-alert--warn mb-6" role="alert">
                        <div>@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
                    </div>
                @endif

                @if (! $employee)
                    <div class="omega-card p-8 text-center">
                        <h2 class="omega-h2">Akun belum terdaftar sebagai peserta</h2>
                        <p class="mt-3 text-[color:var(--text-muted)]">
                            Nama akun <strong>{{ auth()->user()->name }}</strong> tidak ditemukan di daftar pegawai BPS Kota Batam.
                            Hubungi Tim IT bila Anda seharusnya ikut mengisi.
                        </p>
                    </div>
                @elseif ($hasFilled)
                    <div class="omega-thanks p-8 sm:p-10 omega-reveal">
                        <div class="omega-thanks-check">
                            <svg xmlns="http://www.w3.org/2000/svg" width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>
                        </div>
                        <h2 class="mt-5 text-2xl font-bold text-white">Survei Anda sudah terkirim</h2>
                        <p class="mt-2 text-emerald-100/80">
                            Terima kasih, <strong class="text-white">{{ $employee }}</strong>.
                            Sistem hanya mencatat bahwa Anda sudah mengisi. Jawaban Anda tersimpan terpisah tanpa nama.
                        </p>
                        <a href="{{ route('welcome') }}" class="omega-hero-cta mt-7">Kembali ke Dashboard</a>
                    </div>
                @elseif ($isClosed)
                    <div class="omega-card p-8 text-center">
                        <h2 class="omega-h2">Pengisian sudah ditutup</h2>
                        <p class="mt-3 text-[color:var(--text-muted)]">Survei Budaya Organisasi BPS 2026 tidak lagi menerima jawaban.</p>
                    </div>
                @else
                    <form method="POST" action="{{ route('sbo.submit') }}" id="sbo-form" class="omega-wizard omega-reveal" novalidate>
                        @csrf

                        <div class="sbo-progress">
                            <ol class="sbo-steps" aria-label="Bagian survei">
                                <li><button type="button" data-step-label="0">Blok I<span class="sr-only"></span></button></li>
                                @foreach ($blocks as $key => $block)
                                    <li><button type="button" data-step-label="{{ $loop->iteration }}">Blok {{ $key }}<span class="sr-only"></span></button></li>
                                @endforeach
                            </ol>
                            <div class="omega-wizard-progress">
                                <div class="omega-progress-track"><div class="omega-progress-fill" id="sbo-bar"></div></div>
                                <span class="omega-progress-label"><b id="sbo-answered">0</b> / {{ $totalQuestions }} terjawab</span>
                            </div>
                            <p class="sbo-saved" id="sbo-saved" role="status" hidden></p>
                        </div>

                        {{-- Blok I: identity, taken from the account --}}
                        <div class="omega-panel is-active" data-panel>
                            <div class="omega-panel-head">
                                <span class="omega-panel-kicker">Blok I</span>
                                <h2 class="omega-panel-team" tabindex="-1">Identitas</h2>
                                <p class="omega-panel-hint">Terisi otomatis dari akun Anda.</p>
                            </div>
                            <div class="omega-identity-verified">
                                <span class="omega-chip-av">{{ $initials }}</span>
                                <dl class="sbo-identity">
                                    <div><dt>Nama</dt><dd>{{ $employee }}</dd></div>
                                    <div><dt>Email</dt><dd>{{ auth()->user()->email }}</dd></div>
                                    <div><dt>Unit kerja</dt><dd>{{ config('sbo.unit_kerja') }}</dd></div>
                                    @if ($teams)
                                        <div><dt>Tim</dt><dd>{{ implode(', ', $teams) }}</dd></div>
                                    @endif
                                </dl>
                            </div>
                            <p class="sbo-privacy">
                                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="11" x="3" y="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                                <span>Identitas dipakai untuk mencatat siapa yang sudah mengisi dan tidak disimpan bersama jawaban. Karena itu, jawaban tidak bisa dilihat atau diubah lagi setelah dikirim. Isian yang belum dikirim tersimpan otomatis di browser ini saja, jadi lanjutkan di perangkat yang sama.</span>
                            </p>
                        </div>

                        {{-- Blok II–IV --}}
                        @foreach ($blocks as $key => $block)
                            <div class="omega-panel" data-panel>
                                <div class="omega-panel-head">
                                    <span class="omega-panel-kicker">Blok {{ $key }}</span>
                                    <h2 class="omega-panel-team" tabindex="-1">{{ $block['title'] }}</h2>
                                    <p class="omega-panel-hint">{{ $block['hint'] }} Pilih satu jawaban untuk setiap pernyataan.</p>
                                </div>
                                @foreach ($block['items'] as $code => $text)
                                    @php $qid = 'q-' . str_replace('.', '-', $code); @endphp
                                    <div class="sbo-q" id="{{ $qid }}" role="radiogroup" aria-labelledby="{{ $qid }}-t" data-question>
                                        <p class="sbo-q-text" id="{{ $qid }}-t"><span class="sbo-q-no">{{ $code }}</span><span>{{ $text }}</span></p>
                                        <div class="sbo-scale">
                                            @foreach ($scale as $score => $label)
                                                <label class="sbo-opt">
                                                    <input type="radio" name="answers[{{ $code }}]" value="{{ $score }}" @checked((string) (old('answers', [])[$code] ?? '') === (string) $score)>
                                                    <span class="sbo-opt-num">{{ $score }}</span>
                                                    <span class="sbo-opt-label">{{ $label }}</span>
                                                </label>
                                            @endforeach
                                        </div>
                                        <div class="sbo-ends" aria-hidden="true"><span>{{ $scale[1] }}</span><span>{{ $scale[6] }}</span></div>
                                    </div>
                                @endforeach
                            </div>
                        @endforeach

                        <p class="sbo-warn" id="sbo-warn" role="alert" hidden></p>

                        {{-- Blok IV only, while answers are missing: says why "Kirim survei" is off. --}}
                        <div class="sbo-left" id="sbo-left" hidden>
                            <p>Tombol Kirim survei aktif setelah semua pernyataan dijawab. Belum lengkap:</p>
                            <div>
                                @foreach ($blocks as $key => $block)
                                    <button type="button" data-jump="{{ $loop->iteration }}">Blok {{ $key }} (<b></b>)</button>
                                @endforeach
                            </div>
                        </div>

                        <div class="omega-nav">
                            <button type="button" class="omega-btn-ghost" id="sbo-back" hidden>Kembali</button>
                            <button type="button" class="omega-btn ml-auto" id="sbo-next">Mulai mengisi</button>
                            <button type="submit" class="omega-submit ml-auto" id="sbo-submit" aria-describedby="sbo-left" hidden disabled>Kirim survei</button>
                        </div>
                    </form>
                @endif

                @if ($canViewResults)
                    <p class="mt-8 text-center">
                        <a href="{{ route('sbo.results') }}" class="inline-flex items-center gap-2 text-sm font-semibold text-brand-700 dark:text-brand-300">
                            @include('new-homepage.partials.icon', ['name' => 'chart', 'class' => 'h-4 w-4'])
                            Buka dashboard survei
                        </a>
                    </p>
                @endif
            </div>
        </div>
    </section>
</main>
@endsection

@section('scripts')
@if (! $canFill)
{{-- Sent or closed: the unsent copy in this browser is no longer needed. --}}
<script>try { localStorage.removeItem(@json($draftKey)); } catch (e) {}</script>
@else
<script>
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('sbo-form');
    const panels = [...form.querySelectorAll('[data-panel]')];
    const labels = [...form.querySelectorAll('[data-step-label]')];
    const questions = [...form.querySelectorAll('[data-question]')];
    const back = document.getElementById('sbo-back');
    const next = document.getElementById('sbo-next');
    const submit = document.getElementById('sbo-submit');
    const warn = document.getElementById('sbo-warn');
    const last = panels.length - 1;
    const saved = document.getElementById('sbo-saved');
    const left = document.getElementById('sbo-left');
    const jumps = [...left.querySelectorAll('[data-jump]')];
    const DRAFT = @json($draftKey);
    let step = 0;
    let sent = false;
    let draftSaved = false;

    const answered = q => !!q.querySelector('input:checked');
    const unanswered = panel => [...panel.querySelectorAll('[data-question]')].filter(q => !answered(q));

    function progress() {
        const n = questions.filter(answered).length;
        document.getElementById('sbo-answered').textContent = n;
        document.getElementById('sbo-bar').style.width = (n / questions.length * 100) + '%';
        labels.forEach((l, k) => {
            const done = !unanswered(panels[k]).length;
            l.classList.toggle('is-done', done);
            l.querySelector('.sr-only').textContent = done ? ' (lengkap)' : ' (belum lengkap)';
        });
        jumps.forEach(j => {
            const missing = unanswered(panels[j.dataset.jump]).length;
            j.hidden = missing === 0;
            j.querySelector('b').textContent = missing;
        });
        submit.disabled = n < questions.length;
        left.hidden = step !== last || !submit.disabled;
    }

    /* ---- Autosave: stays in this browser, also after a reload or logout ---- */
    const picked = () => Object.fromEntries([...form.querySelectorAll('[data-question] input:checked')].map(i => [i.name, i.value]));

    function save() {
        const answers = picked();
        if (!Object.keys(answers).length) return;
        try {
            localStorage.setItem(DRAFT, JSON.stringify({ step, answers }));
            draftSaved = true;
            saved.textContent = 'Tersimpan otomatis di browser ini.';
            saved.hidden = false;
        } catch (e) {
            draftSaved = false; // storage blocked or full: warn before leaving instead
            saved.hidden = true;
        }
    }

    // Returns the block the employee was in, or 0.
    function restore() {
        let draft = null;
        try { draft = JSON.parse(localStorage.getItem(DRAFT)); } catch (e) {}
        if (!draft || typeof draft.answers !== 'object' || !draft.answers) return 0;
        // Answers the server just sent back (after an error) are newer than the draft.
        if (Object.keys(picked()).length) return 0;
        form.querySelectorAll('[data-question] input').forEach(i => { i.checked = draft.answers[i.name] === i.value; });
        if (!Object.keys(picked()).length) return 0;
        draftSaved = true;
        saved.textContent = 'Isian sebelumnya dipulihkan.';
        saved.hidden = false;
        return Math.min(Math.max(parseInt(draft.step, 10) || 0, 0), last);
    }

    function show(i, scroll = true) {
        step = i;
        panels.forEach((p, k) => p.classList.toggle('is-active', k === i));
        labels.forEach((l, k) => {
            l.classList.toggle('is-current', k === i);
            if (k === i) l.setAttribute('aria-current', 'step'); else l.removeAttribute('aria-current');
        });
        back.hidden = i === 0;
        next.hidden = i === last;
        submit.hidden = i !== last;
        next.textContent = i === 0 ? 'Mulai mengisi' : 'Lanjut';
        warn.hidden = true;
        progress();
        if (scroll) {
            save();
            document.getElementById('survei').scrollIntoView();
            panels[i].querySelector('h2').focus({ preventScroll: true });
        }
    }

    // Marks what is missing in this panel and jumps to the first one.
    function complete(i) {
        const missing = unanswered(panels[i]);
        missing.forEach(q => q.classList.add('is-missing'));
        warn.hidden = missing.length === 0;
        if (!missing.length) return true;
        warn.textContent = missing.length + ' pernyataan di bagian ini belum dijawab.';
        missing[0].scrollIntoView({ block: 'center', behavior: 'smooth' });
        missing[0].querySelector('input').focus({ preventScroll: true });
        return false;
    }

    form.addEventListener('change', e => {
        const q = e.target.closest('[data-question]');
        if (!q) return;
        q.classList.remove('is-missing');
        if (!unanswered(panels[step]).length) warn.hidden = true;
        progress();
        save();
    });
    // Blocks can be visited in any order; only sending needs every answer.
    labels.forEach((l, k) => l.addEventListener('click', () => show(k)));
    jumps.forEach(j => j.addEventListener('click', () => { show(+j.dataset.jump); complete(step); }));
    next.addEventListener('click', () => show(step + 1));
    back.addEventListener('click', () => show(step - 1));
    form.addEventListener('submit', e => {
        if (sent) return e.preventDefault();
        // Enter inside an earlier block means "next", not "send".
        if (step !== last) { e.preventDefault(); return next.click(); }
        const gap = panels.findIndex(p => unanswered(p).length);
        if (gap !== -1) { e.preventDefault(); if (gap !== step) show(gap); return complete(gap); }
        sent = true;
        submit.disabled = true;
        submit.textContent = 'Mengirim…';
    });
    window.addEventListener('beforeunload', e => {
        if (!sent && !draftSaved && questions.some(answered)) e.preventDefault();
    });
    // Coming back with the browser's Back button restores a page that was sent.
    window.addEventListener('pageshow', e => { if (e.persisted) location.reload(); });

    show(restore(), false);
});
</script>
@endif
@endsection
