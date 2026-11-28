<button {{ $attributes->merge([
    'type' => 'submit',
    'class' => 'inline-flex items-center justify-center gap-2 px-4 py-2.5 bg-neutral-900 hover:bg-neutral-800 active:bg-black text-white text-sm font-semibold rounded-lg transition-all duration-200 focus:outline-none focus:ring-2 focus:ring-neutral-800/50 focus:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed'
]) }}
    style="box-shadow: rgba(255,255,255,0.15) 0px 2px 0px inset, rgba(34,42,53,0.08) 0px 0px 0px 1px;"
>
    {{ $slot }}
</button>
