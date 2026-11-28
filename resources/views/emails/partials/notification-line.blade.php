<div style="margin:0 0 14px;color:#526176;font-size:15px;line-height:1.75;overflow-wrap:break-word;">
    {!! $line instanceof \Illuminate\Contracts\Support\Htmlable ? $line->toHtml() : \Illuminate\Mail\Markdown::parse(e($line)) !!}
</div>
