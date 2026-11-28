<div style="text-align:{{ $values['align'] ?? 'center' }};">
    <a
        href="{{ $values['href'] ?? '#' }}"
        target="{{ $values['target'] ?? '_blank' }}"
        style="display:inline-block;background-color:{{ $values['backgroundColor'] ?? '#3b82f6' }};color:{{ $values['textColor'] ?? '#ffffff' }};border-radius:{{ $values['borderRadius'] ?? '4px' }};padding:{{ $values['paddingTop'] ?? '12px' }} {{ $values['paddingRight'] ?? '24px' }} {{ $values['paddingBottom'] ?? '12px' }} {{ $values['paddingLeft'] ?? '24px' }};text-decoration:none;font-weight:bold;"
    >
        {{ $values['text'] ?? 'Click Here' }}
    </a>
</div>
