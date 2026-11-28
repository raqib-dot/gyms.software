<button {{ $attributes->merge([
    'type' => 'button',
    'class' => 'inline-flex items-center justify-center gap-2 px-4 py-2.5 bg-white text-neutral-800 border border-neutral-300 hover:bg-neutral-50 hover:border-neutral-400 hover:text-neutral-900 text-sm font-semibold rounded-lg transition-all duration-200 focus:outline-none focus:ring-2 focus:ring-neutral-400/30 focus:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed'
]) }}
    style="box-shadow: rgba(19,19,22,0.7) 0px 1px 5px -4px, rgba(34,42,53,0.08) 0px 0px 0px 1px, rgba(34,42,53,0.05) 0px 4px 8px 0px;"
>
    {{ $slot }}
</button>
