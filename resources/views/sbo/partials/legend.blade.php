<ul class="sbo-legend">
    @foreach (config('sbo.scale') as $score => $label)
        <li><i class="s{{ $score }}"></i>{{ $score }} {{ $label }}</li>
    @endforeach
</ul>
