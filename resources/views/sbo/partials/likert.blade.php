{{-- Diverging distribution bar: scores 1–3 left of the shared centre line, 4–6 right.
     $row: summary from SboSurvey, $leftSpan: width reserved on the left (percent points). --}}
@php
    $p = $row['percent'];
    $total = $leftSpan + 100;
    $x = $leftSpan - $p[1] - $p[2] - $p[3];
    $tip = collect(config('sbo.scale'))->map(fn ($label, $s) => $s . '. ' . $label . ': ' . $row['counts'][$s] . ' (' . number_format($p[$s], 0) . '%)')->implode("\n");
@endphp
<div class="sbo-bar {{ $class ?? '' }}" tabindex="0" role="img" aria-label="{{ str_replace("\n", '; ', $tip) }}" data-tip="{{ $tip }}">
    <i class="sbo-bar-mid" style="left:{{ round($leftSpan / $total * 100, 3) }}%"></i>
    @foreach ($p as $score => $percent)
        @if ($percent > 0)
            <span class="sbo-seg s{{ $score }} {{ $percent < 22 ? 'is-narrow' : '' }}" style="left:{{ round($x / $total * 100, 3) }}%;width:{{ round($percent / $total * 100, 3) }}%">@if (($labels ?? false) && $percent >= 9){{ number_format($percent, 0) }}%@endif</span>
        @endif
        @php $x += $percent; @endphp
    @endforeach
</div>
