{!! $subject !!}

{!! $greeting ?: __('Hello!') !!}

@foreach($introLines as $line)
{!! $line instanceof \Illuminate\Contracts\Support\Htmlable ? html_entity_decode(strip_tags($line->toHtml()), ENT_QUOTES, 'UTF-8') : $line !!}

@endforeach
@isset($actionText)
{!! $actionText !!}: {!! $actionUrl !!}

@endisset
@foreach($outroLines as $line)
{!! $line instanceof \Illuminate\Contracts\Support\Htmlable ? html_entity_decode(strip_tags($line->toHtml()), ENT_QUOTES, 'UTF-8') : $line !!}

@endforeach
{!! $salutation ? ($salutation instanceof \Illuminate\Contracts\Support\Htmlable ? html_entity_decode(strip_tags($salutation->toHtml()), ENT_QUOTES, 'UTF-8') : $salutation) : __('Regards,')."\n".$emailBrand['name'] !!}
