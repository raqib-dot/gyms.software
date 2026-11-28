@php
    $src = $values['src'] ?? '';
    $alt = $values['alt'] ?? '';
    $link = $values['link']['href'] ?? '';
    $target = $values['link']['target'] ?? '_blank';
@endphp
<div style="text-align:{{ $values['align'] ?? 'center' }};">
    @if($link)
        <a href="{{ $link }}" target="{{ $target }}">
            <img src="{{ $src }}" alt="{{ $alt }}" width="{{ $values['width'] ?? '100%' }}" style="border-radius:{{ $values['borderRadius'] ?? '0px' }};max-width:100%;display:block;" />
        </a>
    @else
        <img src="{{ $src }}" alt="{{ $alt }}" width="{{ $values['width'] ?? '100%' }}" style="border-radius:{{ $values['borderRadius'] ?? '0px' }};max-width:100%;display:block;" />
    @endif
</div>
