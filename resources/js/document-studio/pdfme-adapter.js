import { installTextFields } from './text-fields.js';
import { Designer } from '@pdfme/ui';
import { normalizeStudioSchema } from './tables.js';
import { CERTIFICATE_STYLE_PRESETS } from './fonts.js';
import {
    PDFME_PLUGINS,
    buildBasePdfFromImageUrl,
    extractTemplateFontKeys,
    fetchBinaryCached,
    loadBrowserFonts,
    renderPdfmeTemplateToBytes,
    warmPdfmePreviewRuntime,
} from './pdfme-render.js';

export class PdfmeAdapter {
    constructor(container, options = {}) {
        this.container = container;
        this.options = options;
        this.designer = null;
        this.template = options.template || {
            basePdf: { width: 210, height: 297, padding: [10, 10, 10, 10] },
            schemas: [[]],
        };
        this.plugins = { ...PDFME_PLUGINS };
    }

    async mount() {
        if (!this.container) return;

        let schemas = this.template.schemas;
        if (!schemas && this.template.elements) {
            schemas = [this.template.elements.map((el, idx) => ({
                name: el.id || el.binding || `field_${idx}`,
                type: el.type === 'qr' ? 'qrcode' : (el.type || 'text'),
                position: { x: el.x || 10, y: el.y || 10 },
                width: el.width || 60,
                height: el.height || 10,
                fontSize: el.fontSize || 12,
                ...(el.fontName ? { fontName: el.fontName } : {}),
                ...(el.fontColor ? { fontColor: el.fontColor } : {}),
                alignment: el.textAlign || 'left',
                content: el.text || el.content || el.binding || '',
                binding: el.binding || '',
            }))];
        }
        if (!schemas || schemas.length === 0) {
            schemas = [[]];
        }

        // Promote any legacy full-canvas template_bg_* image schema into the underlying basePdf layer
        // so uploaded backgrounds never cover text boxes or steal clicks.
        let legacyBgUrl = null;
        if (Array.isArray(schemas[0])) {
            const bgField = schemas[0].find(f => String(f?.name || '').startsWith('template_bg_'));
            if (bgField) {
                if (bgField.asset_id && !this.template.background_asset_id) {
                    this.template.background_asset_id = bgField.asset_id;
                }
                const matched = bgField.asset_id ? this.options.assets?.find(item => Number(item.id) === Number(bgField.asset_id)) : null;
                legacyBgUrl = matched?.url || bgField.content || (bgField.asset_id ? `/admin/document-studio/assets/${bgField.asset_id}` : null);
                schemas = [schemas[0].filter(f => !String(f?.name || '').startsWith('template_bg_')), ...schemas.slice(1)];
            }
        }

        const pageWidthMm = this.template.page?.width_mm || (this.template.document_kind === 'cotc' ? 279.4 : 210);
        const pageHeightMm = this.template.page?.height_mm || (this.template.document_kind === 'cotc' ? 215.9 : 297);
        const neededFontKeys = extractTemplateFontKeys(schemas);

        const resolveBasePdf = async () => {
            if (this.template.basePdf) return this.template.basePdf;
            if (this.template.background_asset_id || legacyBgUrl) {
                const bgAsset = this.template.background_asset_id
                    ? this.options.assets?.find(item => Number(item.id) === Number(this.template.background_asset_id))
                    : null;
                const bgUrl = bgAsset?.url || (this.template.background_asset_id ? `/admin/document-studio/assets/${this.template.background_asset_id}` : legacyBgUrl);
                if (bgUrl) {
                    try {
                        return await buildBasePdfFromImageUrl(bgUrl, pageWidthMm, pageHeightMm);
                    } catch (err) {
                        console.warn('Could not build basePdf from background picture:', err);
                    }
                }
            }
            if (this.template.base_pdf_asset_id) {
                const asset = this.options.assets?.find(item => item.id === this.template.base_pdf_asset_id);
                if (!asset) throw new Error('The base PDF is unavailable.');
                const bytes = await fetchBinaryCached(asset.url);
                if (!bytes) throw new Error('Could not load the base PDF.');
                return bytes;
            }
            if (this.template.base_pdf_url || this.template.basePdfUrl) {
                try {
                    const url = this.template.base_pdf_url || this.template.basePdfUrl;
                    const bytes = await fetchBinaryCached(url);
                    if (bytes) return bytes;
                } catch (err) {
                    console.warn('Could not load base_pdf_url, falling back to dimensions', err);
                }
            }
            return {
                width: pageWidthMm,
                height: pageHeightMm,
                padding: [10, 10, 10, 10],
            };
        };

        // Load background PDF/artwork and required template fonts in parallel
        const [basePdf, designerFonts] = await Promise.all([
            resolveBasePdf(),
            loadBrowserFonts(neededFontKeys),
        ]);
        const hasLoadedFonts = Object.keys(designerFonts).length > 0;
        const normalizedSchemas = schemas.map(page => page.map(field => {
            const schema = normalizeStudioSchema(field, this.plugins);
            if (hasLoadedFonts) {
                if (schema.fontName && !designerFonts[schema.fontName]) {
                    schema.fontName = designerFonts.NotoSans ? 'NotoSans' : undefined;
                }
                if (schema.type === 'table') {
                    if (schema.headStyles?.fontName && !designerFonts[schema.headStyles.fontName]) {
                        schema.headStyles.fontName = designerFonts.NotoSans ? 'NotoSans' : undefined;
                    }
                    if (schema.bodyStyles?.fontName && !designerFonts[schema.bodyStyles.fontName]) {
                        schema.bodyStyles.fontName = designerFonts.NotoSans ? 'NotoSans' : undefined;
                    }
                }
            }
            return schema;
        }));

        const pdfmeTemplate = {
            basePdf,
            schemas: normalizedSchemas,
        };

        this.designer = new Designer({
            domContainer: this.container,
            template: pdfmeTemplate,
            plugins: this.plugins,
            options: {
                sidebarOpen: false,
                ...(hasLoadedFonts ? { font: designerFonts } : {}),
            },
        });

        this.refreshTextFields = installTextFields(this, document.getElementById('pdfme-text-tools'));
        this.installFieldLabels();
        this.installCanvasLoadingWatcher();
        this.options.onFieldsChange?.(this.getTextFields());
        this.designer.onChangeTemplate((updated) => {
            if (this.suppressOnChange) return;
            this.refreshTextFields?.();
            this.syncFieldLabels();
            this.options.onFieldsChange?.(this.getTextFields(updated));
            if (this.options.onChange) {
                this.options.onChange(this.getState(updated), { coalesceKey: 'pdfme:canvas', label: 'Canvas edit' });
            }
        });
        this.designer.onChangeSelection?.((selection) => {
            const selected = selection?.schemas?.[0];
            if (!selected?.name) return;
            const pageIndex = typeof selection.page === 'number'
                ? selection.page
                : (typeof this.designer?.getPageCursor === 'function' ? this.designer.getPageCursor() : 0);
            const fields = this.getTextFields();
            const matched = fields.find((f) => f.pageIndex === pageIndex && f.name === selected.name)
                || fields.find((f) => f.name === selected.name);
            if (matched) {
                this.options.onFieldSelect?.(matched.key);
            }
        });
        this.installCanvasSelectionSync();
        await this.waitForCanvasReady();
        this.scheduleIdleWarmup();
    }

    installCanvasSelectionSync() {
        if (!this.container || this.canvasSelectionBound) return;
        this.canvasSelectionBound = true;
        this.container.addEventListener('pointerup', (event) => {
            const box = event.target?.closest?.('.selectable[title]');
            const rawName = box?.getAttribute('title');
            if (!rawName) return;
            const fields = this.getTextFields();
            const matched = fields.find((f) => f.name === rawName);
            if (matched) {
                this.options.onFieldSelect?.(matched.key);
            }
        });
    }

    async applyState(state) {
        if (!this.designer || !state) return false;
        const cloned = structuredClone(state);
        const nextSchemas = Array.isArray(cloned.schemas) && cloned.schemas.length > 0 ? cloned.schemas : [[]];
        const neededFonts = extractTemplateFontKeys(nextSchemas);
        if (neededFonts.length > 0) {
            await this.ensureFontsLoaded(neededFonts);
        }

        const currentTemplate = this.designer.getTemplate();
        const prevBgAsset = this.template.background_asset_id ?? null;
        const nextBgAsset = cloned.background_asset_id ?? null;
        const prevBasePdfAsset = this.template.base_pdf_asset_id ?? null;
        const nextBasePdfAsset = cloned.base_pdf_asset_id ?? null;
        const prevBasePdfUrl = this.template.base_pdf_url ?? null;
        const nextBasePdfUrl = cloned.base_pdf_url ?? null;

        let nextBasePdf = currentTemplate.basePdf;
        const backgroundChanged =
            String(prevBgAsset ?? '') !== String(nextBgAsset ?? '')
            || String(prevBasePdfAsset ?? '') !== String(nextBasePdfAsset ?? '')
            || String(prevBasePdfUrl ?? '') !== String(nextBasePdfUrl ?? '');

        if (backgroundChanged) {
            const width = cloned.page?.width_mm || (cloned.document_kind === 'cotc' ? 279.4 : 210);
            const height = cloned.page?.height_mm || (cloned.document_kind === 'cotc' ? 215.9 : 297);
            if (nextBgAsset) {
                const bgAsset = this.options.assets?.find(item => Number(item.id) === Number(nextBgAsset));
                const bgUrl = bgAsset?.url || `/admin/document-studio/assets/${nextBgAsset}`;
                nextBasePdf = await buildBasePdfFromImageUrl(bgUrl, width, height);
            } else if (nextBasePdfAsset) {
                const asset = this.options.assets?.find(item => Number(item.id) === Number(nextBasePdfAsset));
                if (asset?.url) {
                    const bytes = await fetchBinaryCached(asset.url);
                    if (bytes) nextBasePdf = bytes;
                }
            } else if (nextBasePdfUrl) {
                const bytes = await fetchBinaryCached(nextBasePdfUrl);
                if (bytes) nextBasePdf = bytes;
            } else if (cloned.basePdf && typeof cloned.basePdf === 'object' && typeof cloned.basePdf.width === 'number') {
                nextBasePdf = cloned.basePdf;
            } else {
                nextBasePdf = { width, height, padding: [10, 10, 10, 10] };
            }
        }

        this.template = {
            ...this.template,
            ...cloned,
            background_asset_id: nextBgAsset || undefined,
            base_pdf_asset_id: nextBasePdfAsset || undefined,
            base_pdf_url: nextBasePdfUrl || undefined,
        };

        const normalizedSchemas = nextSchemas.map(page =>
            (page || []).map(field => normalizeStudioSchema(field, this.plugins))
        );
        const restored = {
            ...currentTemplate,
            basePdf: nextBasePdf,
            schemas: normalizedSchemas,
        };

        this.suppressOnChange = true;
        try {
            this.designer.updateTemplate(restored);
        } finally {
            this.suppressOnChange = false;
        }

        this.refreshTextFields?.();
        this.syncFieldLabels();
        this.options.onFieldsChange?.(this.getTextFields(restored));
        return true;
    }

    scheduleIdleWarmup() {
        setTimeout(() => {
            if (this.designer) warmPdfmePreviewRuntime();
        }, 60);

        const warmRemainingFonts = async () => {
            if (!this.designer) return;
            try {
                const allFonts = await loadBrowserFonts();
                if (this.designer && Object.keys(allFonts).length > 0 && typeof this.designer.updateOptions === 'function') {
                    this.designer.updateOptions({ font: allFonts });
                }
            } catch {
                // Non-fatal idle warmup
            }
        };
        if (typeof window.requestIdleCallback === 'function') {
            window.requestIdleCallback(() => warmRemainingFonts(), { timeout: 1200 });
        } else {
            setTimeout(() => warmRemainingFonts(), 250);
        }
    }

    async ensureFontsLoaded(fontNames = []) {
        const filtered = (fontNames || []).filter(Boolean);
        if (filtered.length === 0) return;
        const loaded = await loadBrowserFonts(filtered);
        if (this.designer && Object.keys(loaded).length > 0 && typeof this.designer.updateOptions === 'function') {
            this.designer.updateOptions({ font: loaded });
        }
    }

    isCanvasReadyNow() {
        if (!this.container) return false;
        if (this.container.querySelector('.pdfme-designer-background svg.lucide-loader-circle')) {
            return false;
        }
        const paper = this.container.querySelector('.pdfme-designer-background');
        if (paper && paper.getBoundingClientRect().width > 40) {
            return Boolean(paper.querySelector('canvas, img, .selectable') || paper.children.length > 0);
        }
        return Boolean(this.container.querySelector('canvas, .selectable'));
    }

    installCanvasLoadingWatcher() {
        if (!this.container) return;
        let lastLoading = false;
        this.canvasStateObserver?.disconnect();
        this.canvasStateObserver = new MutationObserver(() => {
            const pdfmeSpinning = Boolean(this.container?.querySelector('.pdfme-designer-background svg.lucide-loader-circle'));
            if (pdfmeSpinning && !lastLoading) {
                lastLoading = true;
                this.options.onCanvasLoading?.(true);
            } else if (!pdfmeSpinning && lastLoading && this.isCanvasReadyNow()) {
                lastLoading = false;
                window.requestAnimationFrame(() => this.options.onCanvasLoading?.(false));
            }
        });
        this.canvasStateObserver.observe(this.container, { childList: true, subtree: true });
    }

    waitForCanvasReady() {
        if (this.isCanvasReadyNow()) {
            return Promise.resolve();
        }
        return new Promise((resolve) => {
            let done = false;
            const check = () => {
                if (!done && this.isCanvasReadyNow()) finish();
            };
            const obs = new MutationObserver(check);
            const timer = setTimeout(() => finish(), 4000);
            function finish() {
                if (done) return;
                done = true;
                obs.disconnect();
                clearTimeout(timer);
                window.requestAnimationFrame(() => resolve());
            }
            obs.observe(this.container, { childList: true, subtree: true });
        });
    }

    formatFieldLabel(name = '') {
        const trimmed = String(name || '').trim();
        if (!trimmed) return '';
        if (trimmed.startsWith('template_bg_')) return 'Background Artwork';
        return trimmed.charAt(0).toUpperCase() + trimmed.slice(1);
    }

    syncFieldLabels() {
        if (!this.container) return;
        const boxes = this.container.querySelectorAll('.selectable[title]');
        boxes.forEach((box) => {
            const rawName = box.getAttribute('title') || '';
            const label = this.formatFieldLabel(rawName);
            if (!label) {
                box.removeAttribute('data-studio-label');
                box.removeAttribute('data-label-inside');
                return;
            }
            if (box.dataset.studioLabel !== label) {
                box.dataset.studioLabel = label;
            }
            const topPx = Number.parseFloat(box.style.top || '999');
            const isFullBg = rawName.startsWith('template_bg_');
            if (isFullBg || topPx < 20) {
                box.dataset.labelInside = 'true';
            } else {
                box.removeAttribute('data-label-inside');
            }
        });
    }

    installFieldLabels() {
        const scheduleSync = () => {
            window.requestAnimationFrame(() => this.syncFieldLabels());
        };
        scheduleSync();
        setTimeout(scheduleSync, 150);
        setTimeout(scheduleSync, 500);

        this.labelObserver?.disconnect();
        this.labelObserver = new MutationObserver(() => scheduleSync());
        this.labelObserver.observe(this.container, {
            childList: true,
            subtree: true,
            attributes: true,
            attributeFilter: ['title', 'style'],
        });

        const toggleBtn = document.getElementById('btn-toggle-field-labels');
        if (toggleBtn && !toggleBtn.dataset.boundLabelToggle) {
            toggleBtn.dataset.boundLabelToggle = '1';
            toggleBtn.addEventListener('click', () => {
                const enabled = this.container.classList.toggle('show-field-labels');
                toggleBtn.setAttribute('aria-pressed', enabled ? 'true' : 'false');
            });
        }
    }

    getState(currentTemplate = null) {
        const tmpl = currentTemplate || (this.designer ? this.designer.getTemplate() : this.template);
        const hasExternalBase = Boolean(this.template.background_asset_id || this.template.base_pdf_asset_id || this.template.base_pdf_url);
        const isBinaryBase = tmpl.basePdf instanceof Uint8Array || ArrayBuffer.isView(tmpl.basePdf);
        const cleanBasePdf = hasExternalBase || isBinaryBase
            ? undefined
            : (tmpl.basePdf && typeof tmpl.basePdf === 'object' && typeof tmpl.basePdf.width === 'number'
                ? tmpl.basePdf
                : {
                    width: this.template.page?.width_mm || 210,
                    height: this.template.page?.height_mm || 297,
                    padding: [10, 10, 10, 10],
                });

        return {
            ...this.template,
            schema_version: '1.0',
            engine: 'pdfme',
            page: {
                width_mm: (!isBinaryBase && tmpl.basePdf?.width) || this.template.page?.width_mm || 210,
                height_mm: (!isBinaryBase && tmpl.basePdf?.height) || this.template.page?.height_mm || 297,
            },
            basePdf: cleanBasePdf,
            background_asset_id: this.template.background_asset_id || undefined,
            base_pdf_asset_id: this.template.base_pdf_asset_id || undefined,
            base_pdf_url: (this.template.base_pdf_asset_id || this.template.background_asset_id) ? undefined : (this.template.base_pdf_url || undefined),
            schemas: tmpl.schemas,
        };
    }

    uniqueFieldName(page, rawName) {
        const base = String(rawName || 'field').replace(/[^\w.-]/g, '_').replace(/^_+|_+$/g, '') || 'field';
        const used = new Set((page || []).map(item => String(item?.name || '')));
        if (!used.has(base)) return base;
        let idx = 2;
        while (used.has(`${base}_${idx}`)) idx++;
        return `${base}_${idx}`;
    }

    addField(field) {
        if (!this.designer) return;
        const current = structuredClone(this.designer.getTemplate());
        const schemas = current.schemas ? [...current.schemas] : [[]];
        const page0 = schemas[0] ? [...schemas[0]] : [];
        const uniqueName = this.uniqueFieldName(page0, field.name || field.binding || `field_${page0.length + 1}`);

        const newSchema = normalizeStudioSchema({
            name: uniqueName,
            type: field.type || 'text',
            position: { x: 20, y: 20 + ((page0.length % 14) * 10) },
            width: field.width || 60,
            height: field.height || 10,
            fontSize: 12,
            alignment: 'left',
            content: field.binding || field.content || '',
            binding: field.binding || '',
            ...(field.asset_id ? { asset_id: field.asset_id } : {}),
        }, this.plugins);

        page0.push(newSchema);
        schemas[0] = page0;
        const updated = { ...current, schemas };
        this.suppressOnChange = true;
        try {
            this.designer.updateTemplate(updated);
        } finally {
            this.suppressOnChange = false;
        }
        this.refreshTextFields?.();
        this.syncFieldLabels();
        this.options.onFieldsChange?.(this.getTextFields(updated));
        this.options.onChange?.(this.getState(updated), { label: 'Add field' });
    }

    async setBasePdf(asset) {
        const bytes = await fetchBinaryCached(asset.url);
        if (!bytes) throw new Error('Could not load the base PDF.');
        this.template.base_pdf_asset_id = asset.id;
        this.template.background_asset_id = undefined;
        this.template.base_pdf_url = undefined;
        const updated = { ...this.designer.getTemplate(), basePdf: bytes };
        this.suppressOnChange = true;
        try {
            this.designer.updateTemplate(updated);
        } finally {
            this.suppressOnChange = false;
        }
        this.options.onChange?.(this.getState(updated), { label: 'Update base PDF' });
    }

    async setBackgroundImage(url, assetId) {
        if (!this.designer) return;
        const current = structuredClone(this.designer.getTemplate());
        const width = this.template.page?.width_mm || (this.template.document_kind === 'cotc' ? 279.4 : 210);
        const height = this.template.page?.height_mm || (this.template.document_kind === 'cotc' ? 215.9 : 297);

        this.template.background_asset_id = assetId;
        this.template.base_pdf_asset_id = undefined;
        this.template.base_pdf_url = undefined;

        const basePdf = await buildBasePdfFromImageUrl(url, width, height);
        const schemas = current.schemas && current.schemas.length > 0 ? [...current.schemas] : [[]];
        schemas[0] = (schemas[0] || []).filter(field => !String(field.name || '').startsWith('template_bg_'));

        const updated = { ...current, basePdf, schemas };
        this.suppressOnChange = true;
        try {
            this.designer.updateTemplate(updated);
        } finally {
            this.suppressOnChange = false;
        }
        this.options.onChange?.(this.getState(updated), { label: 'Update background picture' });
        this.options.onFieldsChange?.(this.getTextFields(updated));
    }

    getTextFields(currentTemplate = null) {
        const tmpl = currentTemplate || (this.designer ? this.designer.getTemplate() : this.template);
        const fields = [];
        (tmpl.schemas || []).forEach((page, pageIndex) => {
            (page || []).forEach((field) => {
                if (field.type !== 'text' && field.type !== 'table') return;
                const rawLabel = field.binding || field.content || field.name;
                const cleanLabel = String(rawLabel).replace(/\s+/g, ' ').slice(0, 34);
                fields.push({
                    key: `${pageIndex}:${field.name}`,
                    pageIndex,
                    name: field.name,
                    type: field.type,
                    label: `${field.name} (${cleanLabel})`,
                    fontName: field.fontName || field.headStyles?.fontName || 'NotoSans',
                    fontSize: field.fontSize || field.bodyStyles?.fontSize || 12,
                    fontColor: field.fontColor || '#111827',
                    alignment: field.alignment || 'left',
                });
            });
        });
        return fields;
    }

    async updateFieldStyle(fieldKey, style = {}, meta = {}) {
        if (!this.designer || !fieldKey) return false;
        const sep = fieldKey.indexOf(':');
        if (sep === -1) return false;
        const pageIndex = Number(fieldKey.slice(0, sep));
        const fieldName = fieldKey.slice(sep + 1);

        if (style.fontName) {
            await this.ensureFontsLoaded([style.fontName]);
        }

        const current = structuredClone(this.designer.getTemplate());
        const page = current.schemas?.[pageIndex];
        if (!page) return false;
        const field = page.find(item => item.name === fieldName);
        if (!field) return false;

        if (field.type === 'table') {
            if (style.fontName !== undefined) {
                field.bodyStyles = { ...(field.bodyStyles || {}), fontName: style.fontName };
                field.headStyles = { ...(field.headStyles || {}), fontName: style.fontName };
            }
            if (style.fontSize !== undefined) {
                field.bodyStyles = { ...(field.bodyStyles || {}), fontSize: Number(style.fontSize) };
                field.headStyles = { ...(field.headStyles || {}), fontSize: Number(style.fontSize) };
            }
            if (style.fontColor !== undefined) {
                field.bodyStyles = { ...(field.bodyStyles || {}), fontColor: style.fontColor };
            }
        } else {
            if (style.fontName !== undefined) field.fontName = style.fontName;
            if (style.fontSize !== undefined) field.fontSize = Number(style.fontSize);
            if (style.fontColor !== undefined) field.fontColor = style.fontColor;
            if (style.alignment !== undefined) field.alignment = style.alignment;
        }

        this.suppressOnChange = true;
        try {
            this.designer.updateTemplate(current);
        } finally {
            this.suppressOnChange = false;
        }
        this.options.onFieldsChange?.(this.getTextFields(current));
        this.options.onChange?.(this.getState(current), {
            coalesceKey: meta.coalesceKey || null,
            label: meta.label || 'Change font style',
        });
        return true;
    }

    addImage(url, assetId) {
        this.addField({
            name: `image_${assetId}_${Date.now()}`,
            type: 'image',
            content: url,
            width: 40,
            height: 30,
            asset_id: assetId,
        });
    }

    async applyTypographyPreset(presetKey) {
        if (!this.designer) return false;
        const preset = CERTIFICATE_STYLE_PRESETS[presetKey];
        if (!preset) return false;

        const roles = preset.roles;
        await this.ensureFontsLoaded(Object.values(roles));

        const current = structuredClone(this.designer.getTemplate());

        current.schemas = (current.schemas || []).map((page) =>
            page.map((field) => {
                if (field.type !== 'text') return field;
                const key = `${field.name || ''} ${field.binding || ''}`.toLowerCase();
                let fontName = roles.default;
                if (key.includes('trainee_name') || key.includes('name_text')) {
                    fontName = roles.name;
                } else if (key.includes('training_program') || key.includes('program_text')) {
                    fontName = roles.program;
                } else if (key.includes('statement')) {
                    fontName = roles.statement;
                } else if (key.includes('release_date') || key.includes('certificate_number') || key.includes('doc_number') || key.includes('role')) {
                    fontName = roles.meta;
                } else if (key.includes('date')) {
                    fontName = roles.date;
                } else if (key.includes('registrar') || key.includes('trainer') || key.includes('signatory')) {
                    fontName = roles.signatory;
                }
                return { ...field, fontName };
            })
        );

        this.suppressOnChange = true;
        try {
            this.designer.updateTemplate(current);
        } finally {
            this.suppressOnChange = false;
        }
        this.options.onFieldsChange?.(this.getTextFields(current));
        this.options.onChange?.(this.getState(current), { label: 'Apply typography preset' });
        return true;
    }

    renderPreviewPdf(values = {}) {
        return renderPdfmeTemplateToBytes({
            templateState: this.template,
            designerTemplate: this.designer ? this.designer.getTemplate() : null,
            values,
            assets: this.options.assets || [],
            plugins: this.plugins,
        });
    }

    isSoaSignatoryField(field) {
        if (!field || typeof field !== 'object') return false;
        const name = String(field.name || '').toLowerCase();
        const text = String(field.content || '').toLowerCase();
        const y = Number(field.position?.y ?? 0);
        if (name.startsWith('soa_signatory_')) return true;
        if (
            text.includes('prepared')
            || text.includes('noted by')
            || text.includes('salvacion')
            || text.includes('maricris')
            || text.includes('accountant')
            || text.includes('administrator')
            || (y >= 225 && (text.includes('accounts') || text.includes('administration')))
        ) {
            return true;
        }
        return field.type === 'line' && y >= 230;
    }

    getSoaSectionFlags(currentTemplate = null) {
        const tmpl = currentTemplate || (this.designer ? this.designer.getTemplate() : this.template);
        const page0 = tmpl?.schemas?.[0] || [];
        const showTraineeId = page0.some((f) => {
            const combined = `${f?.content || ''} ${f?.binding || ''}`.toLowerCase();
            return combined.includes('{{trainee_id_number}}') || combined.includes('trainee id no');
        });
        const showSignatories = page0.some((f) => this.isSoaSignatoryField(f));
        return { showTraineeId, showSignatories };
    }

    setSoaTraineeIdVisible(enabled) {
        if (!this.designer) return false;
        const current = structuredClone(this.designer.getTemplate());
        const page0 = current.schemas?.[0];
        if (!Array.isArray(page0)) return false;

        let changed = false;
        for (const field of page0) {
            if (field?.type !== 'text') continue;
            const raw = String(field.content || '');
            const lower = raw.toLowerCase();
            if (enabled) {
                if (lower.includes('enrollment no')) {
                    field.content = raw.replace(/enrollment\s*no\.?\s*:?/i, 'Trainee ID No.:');
                    changed = true;
                } else if (raw.includes('{{enrollment_number}}') || String(field.binding || '').includes('{{enrollment_number}}')) {
                    field.content = raw.replace(/\{\{\s*enrollment_number\s*\}\}/g, '{{trainee_id_number}}');
                    if (field.binding) field.binding = String(field.binding).replace(/\{\{\s*enrollment_number\s*\}\}/g, '{{trainee_id_number}}');
                    changed = true;
                }
            } else {
                if (lower.includes('trainee id no')) {
                    field.content = raw.replace(/trainee\s*id\s*no\.?\s*:?/i, 'Enrollment No.:');
                    changed = true;
                } else if (raw.includes('{{trainee_id_number}}') || String(field.binding || '').includes('{{trainee_id_number}}')) {
                    field.content = raw.replace(/\{\{\s*trainee_id_number\s*\}\}/g, '{{enrollment_number}}');
                    if (field.binding) field.binding = String(field.binding).replace(/\{\{\s*trainee_id_number\s*\}\}/g, '{{enrollment_number}}');
                    changed = true;
                }
            }
        }

        if (!changed && enabled) {
            page0.push(normalizeStudioSchema({
                name: this.uniqueFieldName(page0, 'soa_trainee_id'),
                type: 'text',
                position: { x: 50, y: 63.5 },
                width: 66,
                height: 7.5,
                fontSize: 9.5,
                fontColor: '#4b1b5f',
                alignment: 'left',
                content: '{{trainee_id_number}}',
                binding: '{{trainee_id_number}}',
            }, this.plugins));
            changed = true;
        }

        if (!changed) return false;

        this.suppressOnChange = true;
        try {
            this.designer.updateTemplate(current);
        } finally {
            this.suppressOnChange = false;
        }
        this.refreshTextFields?.();
        this.syncFieldLabels();
        this.options.onFieldsChange?.(this.getTextFields(current));
        this.options.onChange?.(this.getState(current), { label: enabled ? 'Enable Trainee ID on SOA' : 'Hide Trainee ID on SOA' });
        return true;
    }

    setSoaSignatoriesVisible(enabled) {
        if (!this.designer) return false;
        const current = structuredClone(this.designer.getTemplate());
        const page0 = current.schemas?.[0];
        if (!Array.isArray(page0)) return false;

        if (!enabled) {
            const removed = page0.filter((f) => this.isSoaSignatoryField(f));
            if (removed.length === 0) return false;
            this.cachedSoaSignatories = structuredClone(removed);
            current.schemas[0] = page0.filter((f) => !this.isSoaSignatoryField(f));
        } else {
            if (page0.some((f) => this.isSoaSignatoryField(f))) return false;
            const defaults = this.cachedSoaSignatories?.length
                ? structuredClone(this.cachedSoaSignatories)
                : [
                    { name: 'soa_signatory_left_label', type: 'text', position: { x: 16, y: 235 }, width: 82, height: 5, fontSize: 9, fontColor: '#505050', content: 'Prepared and Certified Correct by:' },
                    { name: 'soa_signatory_left_line', type: 'line', position: { x: 16, y: 253 }, width: 82, height: 0.4, color: '#b4b4b4' },
                    { name: 'soa_signatory_left_name', type: 'text', position: { x: 16, y: 255 }, width: 82, height: 5, fontSize: 10, fontColor: '#141414', content: 'SALVACION A. COLLAO' },
                    { name: 'soa_signatory_left_role', type: 'text', position: { x: 16, y: 260 }, width: 82, height: 4.5, fontSize: 8.5, fontColor: '#646464', content: 'TVI Accountant' },
                    { name: 'soa_signatory_right_label', type: 'text', position: { x: 118, y: 235 }, width: 82, height: 5, fontSize: 9, fontColor: '#505050', content: 'Noted by:' },
                    { name: 'soa_signatory_right_line', type: 'line', position: { x: 118, y: 253 }, width: 82, height: 0.4, color: '#b4b4b4' },
                    { name: 'soa_signatory_right_name', type: 'text', position: { x: 118, y: 255 }, width: 82, height: 5, fontSize: 10, fontColor: '#141414', content: 'MARICRIS N. COLLAO' },
                    { name: 'soa_signatory_right_role', type: 'text', position: { x: 118, y: 260 }, width: 82, height: 4.5, fontSize: 8.5, fontColor: '#646464', content: 'TVI Administrator' },
                ];
            defaults.forEach((item) => {
                page0.push(normalizeStudioSchema({
                    ...item,
                    name: this.uniqueFieldName(page0, item.name || 'soa_signatory'),
                }, this.plugins));
            });
        }

        this.suppressOnChange = true;
        try {
            this.designer.updateTemplate(current);
        } finally {
            this.suppressOnChange = false;
        }
        this.refreshTextFields?.();
        this.syncFieldLabels();
        this.options.onFieldsChange?.(this.getTextFields(current));
        this.options.onChange?.(this.getState(current), { label: enabled ? 'Enable Signatories on SOA' : 'Hide Signatories on SOA' });
        return true;
    }

    destroy() {
        this.labelObserver?.disconnect();
        this.labelObserver = null;
        this.canvasStateObserver?.disconnect();
        this.canvasStateObserver = null;
        if (this.designer) {
            this.designer.destroy();
            this.designer = null;
        }
    }
}
