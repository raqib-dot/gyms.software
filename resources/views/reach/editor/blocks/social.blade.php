@php
    $icons = $values['icons'] ?? [];
    $size = $values['size'] ?? '32px';
    $spacing = $values['spacing'] ?? '8px';
    $colors = [
        'facebook' => '#1877F2',
        'twitter' => '#1DA1F2',
        'x' => '#000000',
        'instagram' => '#E1306C',
        'linkedin' => '#0A66C2',
        'youtube' => '#FF0000',
        'pinterest' => '#E60023',
        'tiktok' => '#000000',
    ];
@endphp
<div style="text-align:{{ $values['align'] ?? 'center' }};">
    @foreach($icons as $icon)
        @php
            $network = $icon['network'] ?? 'link';
            $href = $icon['href'] ?? '#';
            $bg = $colors[$network] ?? '#888888';
            $letter = strtoupper(substr($network, 0, 1));
        @endphp
        <a href="{{ $href }}" target="_blank" style="display:inline-block;margin:0 {{ $spacing }};text-decoration:none;">
            <span style="display:inline-block;width:{{ $size }};height:{{ $size }};background:{{ $bg }};border-radius:50%;line-height:{{ $size }};text-align:center;color:#fff;font-size:14px;font-weight:bold;">
                {{ $letter }}
            </span>
        </a>
    @endforeach
</div>
