import { renderPdfmeTemplateToBytes } from './pdfme-render.js';

const inFlightByDocId = new Map();

function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
}

function showSyncBanner(message, tone = 'info') {
    const banner = document.querySelector('[data-studio-sync-banner]');
    if (!banner) return;

    banner.hidden = false;
    banner.textContent = message;
    banner.className = 'rounded-xl border px-4 py-3 text-sm font-medium ' + (
        tone === 'error'
            ? 'border-amber-200 bg-amber-50 text-amber-900'
            : tone === 'success'
                ? 'border-emerald-200 bg-emerald-50 text-emerald-900'
                : 'border-indigo-200 bg-indigo-50 text-indigo-900'
    );
}

async function renderAndStoreDocument(docId, payloadUrl, container = null) {
    const key = String(docId);
    if (inFlightByDocId.has(key)) {
        return inFlightByDocId.get(key);
    }

    const task = (async () => {
        const badge = container?.querySelector('[data-studio-design-badge]');
        if (badge) {
            badge.textContent = 'Applying PDFme design…';
            badge.className = 'inline-flex items-center rounded bg-indigo-50 px-1.5 py-0.5 text-[10px] font-semibold text-indigo-700';
        }

        const payloadRes = await fetch(payloadUrl, {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { Accept: 'application/json' },
        });

        if (!payloadRes.ok) {
            const errData = await payloadRes.json().catch(() => ({}));
            throw new Error(errData.message || `Could not load Document Studio template (HTTP ${payloadRes.status}).`);
        }

        const payload = await payloadRes.json();
        const pdfBytes = await renderPdfmeTemplateToBytes({
            templateState: payload.templateState || {},
            values: payload.values || {},
            assets: payload.assets || [],
        });

        const pdfBlob = new Blob([pdfBytes], { type: 'application/pdf' });
        const formData = new FormData();
        formData.append('pdf', pdfBlob, `${payload.document_number || 'document'}.pdf`);
        formData.append('template_version_id', String(payload.template_version_id));

        const storeRes = await fetch(payload.storeUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
            },
            body: formData,
        });

        const storeData = await storeRes.json().catch(() => ({}));
        if (!storeRes.ok || !storeData.ok) {
            const firstErr = storeData.errors ? Object.values(storeData.errors).flat()[0] : null;
            throw new Error(firstErr || storeData.message || `Could not save rendered PDF (HTTP ${storeRes.status}).`);
        }

        if (container) {
            container.dataset.needsStudioSync = '0';
            container.dataset.autoSync = '0';
            if (badge) {
                badge.textContent = `Design v${storeData.version_number || payload.template_version_number || 1}`;
                badge.className = 'inline-flex items-center rounded bg-emerald-50 px-1.5 py-0.5 text-[10px] font-semibold text-emerald-700';
                badge.title = 'Generated with your active Document Studio PDFme design';
            }
            const refreshForm = container.querySelector('[data-studio-refresh-form]');
            if (refreshForm) {
                refreshForm.remove();
            }
        }

        return storeData;
    })().finally(() => {
        inFlightByDocId.delete(key);
    });

    inFlightByDocId.set(key, task);
    return task;
}

function initTrainingRecordsStudioRenderer() {
    const root = document.querySelector('[data-training-records-studio-root]');
    if (!root) return;

    const pendingDocId = root.dataset.pendingStudioRenderId || '';
    const pendingPayloadUrl = root.dataset.pendingStudioPayloadUrl || '';
    const containers = Array.from(document.querySelectorAll('[data-studio-sync-doc]'));

    // 1. Automatically sync any document that fell back on server render or was just queued/released
    const autoTargets = new Map();
    for (const container of containers) {
        const docId = container.dataset.docId;
        const payloadUrl = container.dataset.studioRenderPayloadUrl;
        if (!docId || !payloadUrl) continue;
        if (container.dataset.autoSync === '1' || (pendingDocId && docId === pendingDocId)) {
            autoTargets.set(docId, { docId, payloadUrl, container });
        }
    }
    if (pendingDocId && pendingPayloadUrl && !autoTargets.has(pendingDocId)) {
        autoTargets.set(pendingDocId, { docId: pendingDocId, payloadUrl: pendingPayloadUrl, container: null });
    }

    if (autoTargets.size > 0) {
        showSyncBanner('Applying your active Document Studio PDFme design to the generated document…', 'info');
        Promise.allSettled(
            Array.from(autoTargets.values()).map(({ docId, payloadUrl, container }) =>
                renderAndStoreDocument(docId, payloadUrl, container)
            )
        ).then((results) => {
            const failures = results.filter(r => r.status === 'rejected');
            if (failures.length === 0) {
                const lastOk = results.find(r => r.status === 'fulfilled')?.value;
                const docRef = lastOk?.document_number ? ` (${lastOk.document_number})` : '';
                showSyncBanner(`Document Studio design applied and saved cleanly${docRef}.`, 'success');
            } else {
                const reason = failures[0].reason?.message || 'Unable to apply Document Studio design.';
                showSyncBanner(`Document Studio render could not complete: ${reason}`, 'error');
            }
        });
    }

    // 2. Intercept Review PDF / Preview / Download clicks when a document still needs active PDFme sync
    for (const container of containers) {
        const docId = container.dataset.docId;
        const payloadUrl = container.dataset.studioRenderPayloadUrl;
        if (!docId || !payloadUrl) continue;

        container.querySelectorAll('[data-studio-sync-link]').forEach((link) => {
            link.addEventListener('click', async (event) => {
                if (container.dataset.needsStudioSync !== '1' && !inFlightByDocId.has(String(docId))) {
                    return;
                }
                event.preventDefault();
                const href = link.getAttribute('href');
                const target = link.getAttribute('target');
                const originalLabel = link.textContent;
                link.textContent = 'Preparing PDF…';
                link.style.pointerEvents = 'none';
                try {
                    await renderAndStoreDocument(docId, payloadUrl, container);
                    if (href) {
                        if (target === '_blank') {
                            window.open(href, '_blank', 'noopener');
                        } else {
                            window.location.href = href;
                        }
                    }
                } catch (err) {
                    showSyncBanner(`Could not apply Document Studio design: ${err.message || 'Render error'}`, 'error');
                } finally {
                    link.textContent = originalLabel;
                    link.style.pointerEvents = '';
                }
            });
        });

        const refreshForm = container.querySelector('[data-studio-refresh-form]');
        if (refreshForm) {
            refreshForm.addEventListener('submit', async (event) => {
                event.preventDefault();
                const btn = refreshForm.querySelector('button');
                const originalText = btn?.textContent || 'Update to latest design';
                if (btn) {
                    btn.disabled = true;
                    btn.textContent = 'Updating…';
                }
                try {
                    const saved = await renderAndStoreDocument(docId, payloadUrl, container);
                    showSyncBanner(`Updated ${saved.document_number || 'document'} to your latest Document Studio design.`, 'success');
                } catch (err) {
                    showSyncBanner(`Could not update document design: ${err.message || 'Render error'}`, 'error');
                    if (btn) {
                        btn.disabled = false;
                        btn.textContent = originalText;
                    }
                }
            });
        }
    }
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initTrainingRecordsStudioRenderer);
} else {
    initTrainingRecordsStudioRenderer();
}
