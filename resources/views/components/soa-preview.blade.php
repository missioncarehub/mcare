@props([
    'url',
    'lazy' => true,
    'autoMedia' => null,
    'revision' => '',
    'label' => 'Official Statement of Account',
])

<div
    {{ $attributes->class(['flex min-h-0 flex-1 flex-col overflow-hidden rounded-xl bg-slate-900']) }}
    data-pdf-canvas-viewer
    data-pdf-url="{{ $url }}"
    data-pdf-fit-mode="width"
    data-pdf-revision="{{ $revision }}"
    data-pdf-kind="soa"
    @if ($lazy && ! $autoMedia) data-pdf-lazy @endif
    @if ($autoMedia) data-pdf-auto-media="{{ $autoMedia }}" @endif
>
    <div class="flex flex-nowrap items-center justify-between gap-1 border-b border-slate-700 px-2 py-1.5 sm:px-3 sm:py-2 text-xs text-white" aria-label="SOA document controls">
        <div class="flex items-center gap-1 sm:gap-2 shrink-0">
            <button type="button" class="inline-flex min-h-10 min-w-9 sm:min-w-10 items-center justify-center rounded px-1.5 sm:px-2 hover:bg-slate-700 disabled:opacity-40" data-pdf-prev disabled aria-label="Previous page">&larr;</button>
            <span class="whitespace-nowrap text-[11px] sm:text-xs"><span class="hidden sm:inline">Page </span><span data-pdf-current-page>1</span> / <span data-pdf-total-pages>&ndash;</span></span>
            <button type="button" class="inline-flex min-h-10 min-w-9 sm:min-w-10 items-center justify-center rounded px-1.5 sm:px-2 hover:bg-slate-700 disabled:opacity-40" data-pdf-next disabled aria-label="Next page">&rarr;</button>
        </div>
        <div class="flex items-center gap-0.5 sm:gap-1 shrink-0">
            <button type="button" class="inline-flex min-h-10 min-w-9 sm:min-w-10 items-center justify-center rounded hover:bg-slate-700" data-pdf-zoom-out aria-label="Zoom out">&minus;</button>
            <span class="min-w-9 sm:min-w-10 text-center text-[11px] sm:text-xs tabular-nums" data-pdf-zoom-level>Fit</span>
            <button type="button" class="inline-flex min-h-10 min-w-9 sm:min-w-10 items-center justify-center rounded hover:bg-slate-700" data-pdf-zoom-in aria-label="Zoom in">+</button>
            <button type="button" class="inline-flex min-h-10 items-center justify-center rounded px-2 hover:bg-slate-700 text-[11px] sm:text-xs" data-pdf-fit-width><span class="hidden sm:inline">Fit Width</span><span class="sm:hidden">Fit</span></button>
        </div>
    </div>
    <div class="relative min-h-[16rem] sm:min-h-[24rem] flex-1 overflow-auto bg-slate-100 p-2 sm:p-4" data-pdf-canvas-container>
        <div class="flex min-h-full min-w-full items-center justify-center" data-pdf-scroll-sizer>
            <div class="relative m-auto inline-block bg-white shadow" data-pdf-page-wrapper>
                <canvas class="block bg-white" data-pdf-canvas role="img" aria-label="{{ $label }}. Use Open PDF or Download for the original file."></canvas>
            </div>
        </div>
        <div class="absolute inset-0 flex items-center justify-center bg-slate-900/90 p-4 text-center text-white" data-pdf-loading role="status" aria-live="polite">
            <span data-pdf-loading-text>Loading Statement of Account...</span>
        </div>
    </div>
</div>
