@php
    $label = $type === \App\Models\OfficialDocument::TYPE_COTC ? 'COTC' : 'TOR';
    $isCotc = $type === \App\Models\OfficialDocument::TYPE_COTC;
    $isTor = $type === \App\Models\OfficialDocument::TYPE_TOR;
    $checksComplete = (bool) ($eligibility['eligible'] ?? false);
    $isGraduated = (bool) ($eligibility['graduated'] ?? false)
        || $record->learning_status === \App\Models\EnrollmentApplication::LEARNING_GRADUATED;
    $canIssueTor = (bool) ($eligibility['can_issue_tor'] ?? ($isGraduated && $checksComplete));
    $canAct = $isTor ? $canIssueTor : $checksComplete;
    $torBlockers = [];
    if ($isTor && ! $canIssueTor) {
        if (! $isGraduated) {
            $torBlockers[] = 'Graduate the trainee first';
        }
        if (! $checksComplete) {
            $torBlockers[] = 'Finish all completion checks';
        }
    }
    $textAction = 'training-record-text-action';
    $activeVersion = $activeVersion ?? null;
    $isFallbackRendered = $document && (bool) data_get($document->metadata, 'rendered_via_fallback', false);
    $needsBrowserPdfme = $document && (bool) data_get($document->metadata, 'needs_browser_pdfme_render', false);
    $isOutdatedDesign = $document
        && $activeVersion
        && in_array($document->status, ['generated', 'released', 'downloaded'], true)
        && ((int) $document->document_template_version_id !== (int) $activeVersion->id || $isFallbackRendered || $needsBrowserPdfme);
    $canAutoBrowserSync = $document
        && $activeVersion
        && $activeVersion->engine === \App\Models\DocumentTemplate::ENGINE_PDFME
        && ($document->status === 'generated' || $needsBrowserPdfme || $isFallbackRendered);
    $shouldAutoSyncOnLoad = $canAutoBrowserSync && ($needsBrowserPdfme || $isFallbackRendered);
    $needsSyncOnClick = $canAutoBrowserSync && $isOutdatedDesign;
@endphp

<div class="training-record-actions"
     @if($document && $canAutoBrowserSync)
         data-studio-sync-doc
         data-doc-id="{{ $document->id }}"
         data-studio-render-payload-url="{{ route('admin.learning.documents.render-payload', $document, false) }}"
         data-auto-sync="{{ $shouldAutoSyncOnLoad ? '1' : '0' }}"
         data-needs-studio-sync="{{ $needsSyncOnClick ? '1' : '0' }}"
     @endif>
    @if($document)
        <div class="flex flex-wrap items-center gap-1.5">
            <span class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">{{ str($document->status)->headline() }}</span>
            @if($needsBrowserPdfme || $isFallbackRendered)
                <span data-studio-design-badge class="inline-flex items-center rounded bg-indigo-50 px-1.5 py-0.5 text-[10px] font-semibold text-indigo-700" title="Syncing with your active Document Studio PDFme design">Syncing design…</span>
            @elseif($isOutdatedDesign)
                <span data-studio-design-badge class="inline-flex items-center rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-bold text-amber-800" title="Active template is v{{ $activeVersion->version_number }}">Older design</span>
            @elseif($activeVersion && (int) $document->document_template_version_id === (int) $activeVersion->id)
                <span data-studio-design-badge class="inline-flex items-center rounded bg-emerald-50 px-1.5 py-0.5 text-[10px] font-semibold text-emerald-700" title="Generated with the active Document Studio version">Design v{{ $activeVersion->version_number }}</span>
            @endif
        </div>
    @endif

    @if($isTor && ! $canIssueTor)
        <p class="max-w-[14rem] text-[11px] font-medium leading-4 text-amber-800">
            {{ implode(' · ', $torBlockers) }}.
        </p>
    @endif

    @if(!$document)
        <form method="POST" action="{{ route('admin.learning.documents.generate', [$record, $type]) }}">
            @csrf
            <button class="{{ $textAction }}" @disabled(! $canAct) title="{{ $isTor && ! $canAct ? implode('. ', $torBlockers) : '' }}">Generate {{ $label }}</button>
        </form>
    @elseif($document->status === 'queued')
        <form method="POST" action="{{ route('admin.learning.documents.generate', [$record, $type]) }}">
            @csrf
            <button class="{{ $textAction }}" @disabled(! $canAct)>Generate {{ $label }} now</button>
        </form>
    @elseif($isCotc && $document->status === 'generated')
        <a class="{{ $textAction }}" data-studio-sync-link href="{{ route('admin.learning.documents.preview', $document) }}">Review PDF</a>
        @if($isOutdatedDesign)
            <form method="POST" data-studio-refresh-form action="{{ route('admin.learning.documents.refresh-template', $document) }}">
                @csrf
                <button class="{{ $textAction }} text-amber-800">Update to latest design</button>
            </form>
        @endif
        <form method="POST" action="{{ route('admin.learning.documents.release', $document) }}">
            @csrf
            @method('PATCH')
            <button class="{{ $textAction }}">Release to trainee</button>
        </form>
    @elseif($isCotc && in_array($document->status, ['released', 'downloaded']))
        <a class="{{ $textAction }}" data-studio-sync-link href="{{ route('admin.learning.documents.download', $document) }}">Admin copy</a>
        <button type="button" data-dashboard-dialog-open="reissue-{{ $type }}-{{ $record->id }}" class="{{ $textAction }}">Reissue</button>
        @if($isOutdatedDesign && $activeVersion && ! $needsBrowserPdfme)
            <span class="text-[11px] text-amber-700">Reissue to apply v{{ $activeVersion->version_number }}</span>
        @endif
    @elseif($isTor && in_array($document->status, ['generated', 'released', 'downloaded']))
        @if($canIssueTor)
            <a class="{{ $textAction }}" data-studio-sync-link href="{{ route('admin.learning.documents.preview', $document) }}">Preview</a>
            <a class="{{ $textAction }}" data-studio-sync-link href="{{ route('admin.learning.documents.download', $document) }}">Download</a>
            @if($document->status === 'generated' && $isOutdatedDesign)
                <form method="POST" data-studio-refresh-form action="{{ route('admin.learning.documents.refresh-template', $document) }}">
                    @csrf
                    <button class="{{ $textAction }} text-amber-800">Update to latest design</button>
                </form>
            @endif
            <button type="button" data-dashboard-dialog-open="reissue-{{ $type }}-{{ $record->id }}" class="{{ $textAction }}">Reissue</button>
            @if($document->status !== 'generated' && $isOutdatedDesign && $activeVersion && ! $needsBrowserPdfme)
                <span class="text-[11px] text-amber-700">Reissue to apply v{{ $activeVersion->version_number }}</span>
            @endif
        @else
            <button type="button" class="{{ $textAction }}" disabled>Preview</button>
            <button type="button" class="{{ $textAction }}" disabled>Download</button>
        @endif
    @elseif($document->status === 'failed')
        @if($canAct)
            <button type="button" data-dashboard-dialog-open="reissue-{{ $type }}-{{ $record->id }}" class="{{ $textAction }}">Retry as new version</button>
        @else
            <button type="button" class="{{ $textAction }}" disabled>Retry as new version</button>
        @endif
    @else
        <span class="text-sm text-slate-500">Queue status: {{ str($document->status)->headline() }}</span>
    @endif
</div>
