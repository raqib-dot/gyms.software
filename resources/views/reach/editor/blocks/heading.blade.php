@php
    $level = $values['level'] ?? 'h2';
    if (!in_array($level, ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true)) {
        $level = 'h2';
    }
@endphp
<{{ $level }} style="font-size:{{ $values['fontSize'] ?? '28px' }};color:{{ $values['color'] ?? '#000000' }};text-align:{{ $values['align'] ?? 'left' }};margin:0;">
    {{ $values['text'] ?? '' }}
</{{ $level }}>
