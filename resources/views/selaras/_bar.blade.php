{{-- $persen, $nama; colour follows how close the target is --}}
<div class="sl-bar {{ $persen >= 100 ? 'is-ok' : ($persen >= config('selaras.ambang_hampir') ? 'is-warn' : '') }}" role="progressbar" aria-valuenow="{{ $persen }}" aria-valuemin="0" aria-valuemax="100" aria-label="{{ $nama }}"><i style="width:{{ $persen }}%"></i></div>
