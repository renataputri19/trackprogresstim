@php([$slTeks, $slNada] = \App\Services\Selaras\Capaian::label($status, $jenjang ?? false))
<span class="sl-pill is-{{ $slNada }}">@include('selaras._ikon', ['n' => $slNada]){{ $slTeks }}</span>
