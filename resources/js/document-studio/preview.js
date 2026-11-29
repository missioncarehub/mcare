import { loadPdfJs } from '../pdf-loader.js';

const previewBytesCache = new Map();

export function invalidatePreviewCache(endpoint = null) {
    if (!endpoint) {
        previewBytesCache.clear();
        return;
    }
    try {
        const url = new URL(endpoint, location.href);
        previewBytesCache.delete(url.pathname + url.search);
    } catch {
        previewBytesCache.delete(String(endpoint));
    }
}

// A PDF is fetched as private data, never navigated to or embedded in a frame.
export class StudioPreview {
    constructor(dialog) {
        this.dialog = dialog;
        this.inline = !dialog.showModal;
        this.status = dialog.querySelector('[data-preview-status]');
        this.canvas = dialog.querySelector('canvas');
        this.body = dialog.querySelector('[data-preview-body]');
        this.epoch = 0;
        dialog.addEventListener('close', () => { if (!dialog.open) this.release(); });
        dialog.addEventListener('click', event => {
            const action = event.target.closest('[data-preview-action]')?.dataset.previewAction;
            if (action === 'close') this.close();
            if (action === 'previous' && this.page > 1) { this.page--; this.render(); }
            if (action === 'next' && this.pdf && this.page < this.pdf.numPages) { this.page++; this.render(); }
            if (action === 'fit') { this.zoom = 1; this.render(); }
            if (action === 'in') { this.zoom = Math.min(3, this.zoom + .25); this.render(); }
            if (action === 'out') { this.zoom = Math.max(.25, this.zoom - .25); this.render(); }
            if (action === 'download' && this.blob) {
                const url = URL.createObjectURL(this.blob);
                const link = document.createElement('a');
                link.href = url; link.download = 'document-preview.pdf'; link.click();
                setTimeout(() => URL.revokeObjectURL(url), 1000);
            }
        });
        this.resize = new ResizeObserver(() => { if (this.pdf && (dialog.open || this.inline)) this.render(); });
        this.resize.observe(this.body);
    }

    controls(ready) {
        this.dialog.querySelectorAll('[data-preview-action]').forEach(button => {
            button.disabled = button.dataset.previewAction !== 'close' && !ready;
        });
        this.dialog.querySelector('[data-preview-action="previous"]').disabled = !ready || this.page <= 1;
        this.dialog.querySelector('[data-preview-action="next"]').disabled = !ready || this.page >= (this.pdf?.numPages ?? 0);
    }

    release() {
        this.epoch++;
        this.abort?.abort();
        clearTimeout(this.timeout);
        this.task?.cancel(); this.task = null;
        this.loading?.destroy().catch(() => {}); this.loading = null;
        this.pdf = null; this.blob = null;
        this.canvas.width = this.canvas.height = 0;
        this.canvas.hidden = true;
        this.controls(false);
    }

    close() { this.release(); if (this.inline) this.dialog.hidden = true; else this.dialog.close(); }

    async open(endpoint, fallbackKey = null) {
        this.release();
        const epoch = this.epoch;
        this.page = 1; this.zoom = 1;
        this.status.textContent = 'Loading preview…';
        const directLink = document.getElementById('preview-direct-link');
        if (directLink) directLink.href = endpoint;
        if (this.inline) this.dialog.hidden = false;
        else if (!this.dialog.open) this.dialog.showModal();
        this.abort = new AbortController();
        this.timeout = setTimeout(() => this.abort?.abort(), 90000);
        try {
            const url = new URL(endpoint, location.href);
            if (url.origin !== location.origin) throw new Error('Preview must come from MCARE.');
            const cacheKey = url.pathname + url.search;
            const cached = previewBytesCache.get(cacheKey);
            if (cached?.bytes) {
                const cloned = new Uint8Array(cached.bytes);
                const blob = new Blob([cloned], { type: 'application/pdf' });
                await this.loadPdfBytes(cloned, blob, epoch);
                return { usedServerFallback: Boolean(cached.usedServerFallback), usedClientCache: true };
            }
            const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', signal: this.abort.signal, headers: { Accept: 'application/pdf' } });
            if (response.redirected || response.status === 401 || response.status === 419) throw new Error('Your session expired. Sign in again, then retry.');
            if (response.status === 429) {
                const delay = Number(response.headers.get('Retry-After'));
                const wait = Number.isFinite(delay) && delay > 0 && delay <= 86400 ? ` in ${Math.ceil(delay)} seconds` : ' shortly';
                throw new Error(`Preview limit reached. Try again${wait}.`);
            }
            if (response.status === 422 && response.headers.get('content-type')?.toLowerCase().startsWith('application/json')) {
                const data = await response.json();
                throw new Error(typeof data.message === 'string' ? data.message.slice(0, 500) : 'This layout needs review before previewing.');
            }
            if (!response.ok) throw new Error(response.status === 403 ? 'You do not have permission to preview this document.' : 'Preview could not be generated. Please retry.');
            if (!response.headers.get('content-type')?.toLowerCase().startsWith('application/pdf')) throw new Error('The server did not return a PDF. Sign in again or retry.');
            const usedServerFallback = response.headers.get('x-mcare-preview-fallback') === 'fpdf';
            if (usedServerFallback && fallbackKey) {
                const localBytes = await renderFallbackPdfBytes(fallbackKey);
                if (localBytes && epoch === this.epoch) {
                    previewBytesCache.set(cacheKey, { bytes: new Uint8Array(localBytes), usedServerFallback: false });
                    const blob = new Blob([localBytes], { type: 'application/pdf' });
                    await this.loadPdfBytes(localBytes, blob, epoch);
                    return { usedServerFallback: false, usedClientFallback: true };
                }
            }
            const limit = 50 * 1024 * 1024;
            const reader = response.body.getReader(); const chunks = []; let size = 0;
            while (true) {
                const { done, value } = await reader.read(); if (done) break;
                size += value.byteLength;
                if (size > limit) { await reader.cancel(); throw new Error('The preview exceeds 50 MB.'); }
                chunks.push(value);
            }
            if (epoch !== this.epoch) return;
            const blob = new Blob(chunks, { type: 'application/pdf' });
            const bytes = new Uint8Array(await blob.arrayBuffer());
            if (new TextDecoder().decode(bytes.slice(0, 5)) !== '%PDF-') throw new Error('The preview is not a valid PDF.');
            previewBytesCache.set(cacheKey, { bytes: new Uint8Array(bytes), usedServerFallback });
            await this.loadPdfBytes(bytes, blob, epoch);
            return { usedServerFallback };
        } catch (error) {
            if (epoch !== this.epoch) return;
            if (fallbackKey && error.name !== 'AbortError') {
                try {
                    const localBytes = await renderFallbackPdfBytes(fallbackKey);
                    if (localBytes && epoch === this.epoch) {
                        const blob = new Blob([localBytes], { type: 'application/pdf' });
                        await this.loadPdfBytes(localBytes, blob, epoch);
                        return { usedServerFallback: false, usedClientFallback: true };
                    }
                } catch {
                    // Fall through to error status
                }
            }
            this.release();
            this.status.textContent = error.name === 'AbortError' ? 'Preview timed out. Please retry.' : error.message;
            throw error;
        } finally { if (epoch === this.epoch) clearTimeout(this.timeout); }
    }

    showLoading(label = 'live preview') {
        this.release();
        this.page = 1;
        this.zoom = 1;
        this.status.textContent = `Generating ${label}…`;
        if (this.inline) this.dialog.hidden = false;
        else if (!this.dialog.open) this.dialog.showModal();
    }

    async openBytes(bytes, label = 'Live template preview') {
        this.release();
        const epoch = this.epoch;
        this.page = 1; this.zoom = 1;
        this.status.textContent = `Rendering ${label}…`;
        if (this.inline) this.dialog.hidden = false;
        else if (!this.dialog.open) this.dialog.showModal();
        try {
            const pdfBytes = bytes instanceof Uint8Array ? bytes : new Uint8Array(bytes);
            if (new TextDecoder().decode(pdfBytes.slice(0, 5)) !== '%PDF-') throw new Error('Generated preview is not a valid PDF.');
            const blob = new Blob([pdfBytes], { type: 'application/pdf' });
            await this.loadPdfBytes(pdfBytes, blob, epoch);
        } catch (error) {
            if (epoch !== this.epoch) return;
            this.release();
            this.status.textContent = error.message || 'Could not display generated preview.';
            throw error;
        }
    }

    async loadPdfBytes(bytes, blob, epoch) {
        const pdfjs = await loadPdfJs();
        if (epoch !== this.epoch) return;
        const task = pdfjs.getDocument({ data: bytes, isEvalSupported: false, enableXfa: false });
        this.loading = task;
        const pdf = await task.promise;
        if (epoch !== this.epoch) { await task.destroy(); return; }
        if (pdf.numPages > 200) throw new Error('This preview exceeds 200 pages.');
        this.pdf = pdf; this.blob = blob;
        await this.render();
    }

    async render() {
        if (!this.pdf) return;
        const pdf = this.pdf, epoch = this.epoch, serial = this.renderSerial = (this.renderSerial ?? 0) + 1;
        const prior = this.task; prior?.cancel();
        try {
            await prior?.promise.catch(() => {});
            const page = await pdf.getPage(this.page);
            if (epoch !== this.epoch || serial !== this.renderSerial) return;
            const unit = page.getViewport({ scale: 1 });
            const scale = Math.max(.1, (this.body.clientWidth - 32) / unit.width) * this.zoom;
            const ratio = Math.min(Math.max(devicePixelRatio || 1, 1.5), 2, Math.sqrt(16000000 / Math.max(1, unit.width * scale * unit.height * scale)));
            const viewport = page.getViewport({ scale });
            this.canvas.width = Math.ceil(viewport.width * ratio); this.canvas.height = Math.ceil(viewport.height * ratio);
            this.canvas.style.width = `${viewport.width}px`; this.canvas.style.height = `${viewport.height}px`;
            this.canvas.hidden = false;
            const ctx = this.canvas.getContext('2d');
            if (ctx) {
                ctx.imageSmoothingEnabled = true;
                ctx.imageSmoothingQuality = 'high';
            }
            this.task = page.render({ canvasContext: ctx, viewport, transform: [ratio, 0, 0, ratio, 0, 0] });
            await this.task.promise;
            if (epoch !== this.epoch || serial !== this.renderSerial) return;
            this.status.textContent = `Page ${this.page} of ${pdf.numPages} · ${Math.round(this.zoom * 100)}%`;
            this.controls(true);
        } catch (error) {
            if (error.name !== 'RenderingCancelledException' && epoch === this.epoch && serial === this.renderSerial) {
                this.canvas.hidden = true; this.controls(false); this.status.textContent = 'This PDF page could not be displayed. Close and retry.';
            }
        }
    }
}

async function renderFallbackPdfBytes(fallbackKey) {
    if (!fallbackKey) return null;
    const config = window.DOCUMENT_STUDIO_PREVIEW_FALLBACKS?.[fallbackKey];
    if (!config || !config.state) return null;
    const { renderPdfmeTemplateToBytes } = await import('./pdfme-render.js');
    return renderPdfmeTemplateToBytes({
        templateState: config.state,
        values: config.samplePayload || {},
        assets: config.assets || [],
    });
}

let viewer;
export function previewDocument(endpoint, fallbackKey = null) {
    viewer ??= new StudioPreview(document.getElementById('preview-modal'));
    return viewer.open(endpoint, fallbackKey);
}
export function showPreviewLoading(label = 'live preview') {
    viewer ??= new StudioPreview(document.getElementById('preview-modal'));
    viewer.showLoading(label);
}
export function previewPdfBytes(bytes, label) {
    viewer ??= new StudioPreview(document.getElementById('preview-modal'));
    return viewer.openBytes(bytes, label);
}
document.addEventListener('click', event => {
    const button = event.target.closest('[data-document-preview]');
    if (button) { event.preventDefault(); previewDocument(button.dataset.documentPreview, button.dataset.pdfmeFallbackKey || null).catch(() => {}); }
});

const original = document.getElementById('studio-original');
if (original) {
    const comparison = new StudioPreview(original);
    document.getElementById('btn-compare-original')?.addEventListener('click', () => comparison.open(original.dataset.endpoint));
    window.addEventListener('pagehide', () => comparison.release(), { once: true });
}

async function renderLiveThumbnails() {
    const canvases = document.querySelectorAll('canvas[data-live-pdf-thumbnail]');
    if (!canvases.length) return;
    let pdfjs = null;
    try {
        pdfjs = await loadPdfJs();
    } catch {
        return;
    }

    await Promise.all([...canvases].map(async (canvas) => {
        const endpoint = canvas.dataset.livePdfThumbnail;
        const fallbackKey = canvas.dataset.pdfmeFallbackKey || null;
        const container = canvas.parentElement;
        const loader = container?.querySelector('[data-live-pdf-loading]');
        if (!endpoint || endpoint === '#') {
            if (loader) loader.textContent = 'No template preview available';
            return;
        }
        try {
            let bytes = null;
            let cacheKey = null;
            try {
                const url = new URL(endpoint, location.href);
                if (url.origin !== location.origin) return;
                cacheKey = url.pathname + url.search;
                const cached = previewBytesCache.get(cacheKey);
                if (cached?.bytes) {
                    bytes = new Uint8Array(cached.bytes);
                } else {
                    const res = await fetch(url, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/pdf' } });
                    if (res.ok && res.headers.get('content-type')?.toLowerCase().startsWith('application/pdf')) {
                        if (res.headers.get('x-mcare-preview-fallback') === 'fpdf' && fallbackKey) {
                            bytes = await renderFallbackPdfBytes(fallbackKey);
                        }
                        if (!bytes) {
                            bytes = new Uint8Array(await res.arrayBuffer());
                        }
                    }
                }
            } catch {
                // Fall back to client PDFme generator when available
            }
            if (!bytes && fallbackKey) {
                bytes = await renderFallbackPdfBytes(fallbackKey);
            }
            if (!bytes) {
                throw new Error('Unavailable');
            }
            if (cacheKey) {
                previewBytesCache.set(cacheKey, { bytes: new Uint8Array(bytes), usedServerFallback: false });
            }
            const task = pdfjs.getDocument({ data: bytes, isEvalSupported: false, enableXfa: false });
            const pdf = await task.promise;
            const page = await pdf.getPage(1);
            const targetWidth = Math.min(Math.max(container?.clientWidth || 440, 440), 560);
            const unit = page.getViewport({ scale: 1 });
            const pixelRatio = Math.min(Math.max(window.devicePixelRatio || 1, 1.5), 2);
            const scale = (targetWidth / unit.width) * pixelRatio;
            const viewport = page.getViewport({ scale });
            canvas.width = Math.ceil(viewport.width);
            canvas.height = Math.ceil(viewport.height);
            const ctx = canvas.getContext('2d');
            if (ctx) {
                ctx.imageSmoothingEnabled = true;
                ctx.imageSmoothingQuality = 'high';
            }
            await page.render({ canvasContext: ctx, viewport }).promise;
            loader?.remove();
            await task.destroy();
        } catch {
            if (loader) {
                loader.innerHTML = '<span class="px-3 text-center">Click to open full PDF preview</span>';
            }
        }
    }));
}

function initConfirmDialogs() {
    const dialog = document.getElementById('studio-confirm-modal');
    if (!dialog || dialog.dataset.bound === '1') return;
    dialog.dataset.bound = '1';

    const titleEl = document.getElementById('studio-confirm-title');
    const messageEl = document.getElementById('studio-confirm-message');
    const acceptBtn = document.getElementById('studio-confirm-accept');
    let pendingForm = null;

    if (!('closedBy' in HTMLDialogElement.prototype)) {
        const outside = (e) => {
            const r = dialog.getBoundingClientRect();
            return e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom;
        };
        let pressedOutside = false;
        dialog.addEventListener('pointerdown', (e) => { pressedOutside = outside(e); });
        dialog.addEventListener('pointerup', (e) => { if (pressedOutside && outside(e)) dialog.close(''); });
    }

    dialog.addEventListener('close', () => {
        const confirmed = dialog.returnValue === 'confirm';
        dialog.returnValue = '';
        const form = pendingForm;
        pendingForm = null;
        if (confirmed && form) {
            form.dataset.studioConfirmed = '1';
            form.requestSubmit ? form.requestSubmit() : form.submit();
        }
    });

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-studio-confirm')) return;
        if (form.dataset.studioConfirmed === '1') {
            delete form.dataset.studioConfirmed;
            return;
        }
        event.preventDefault();
        pendingForm = form;
        if (titleEl) titleEl.textContent = form.dataset.confirmTitle || 'Confirm Action';
        if (messageEl) messageEl.textContent = form.dataset.confirmMessage || 'Are you sure you want to continue?';
        if (acceptBtn) acceptBtn.textContent = form.dataset.confirmAccept || 'Continue';
        dialog.returnValue = '';
        dialog.showModal();
    });
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => { renderLiveThumbnails(); initConfirmDialogs(); });
} else {
    renderLiveThumbnails();
    initConfirmDialogs();
}

window.addEventListener('pageshow', (event) => {
    if (event.persisted) {
        renderLiveThumbnails();
    }
});
