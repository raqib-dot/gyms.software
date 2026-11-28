const tokenFromMeta = () => {
    const meta = document.querySelector('meta[name="csrf-token"]');

    return meta instanceof HTMLMetaElement ? meta.content : '';
};

const clone = (value) => JSON.parse(JSON.stringify(value ?? null));

const defaultEditorPages = [
    { key: 'home', label: 'Home' },
    { key: 'facilities', label: 'Facilities' },
    { key: 'classes', label: 'Classes' },
    { key: 'memberships', label: 'Memberships' },
    { key: 'contact', label: 'Contact' },
];

const normalizeEditorPages = (pages = []) => {
    const normalized = Array.isArray(pages)
        ? pages
            .map((page) => ({
                key: String(page?.key || ''),
                label: String(page?.label || page?.key || ''),
            }))
            .filter((page) => page.key !== '')
        : [];

    return normalized.length > 0 ? normalized : defaultEditorPages;
};

const normalizeAssignment = (assignment = {}) => ({
    source: String(assignment.source || 'default'),
    assetId: String(assignment.asset_id || assignment.assetId || ''),
    token: String(assignment.token || ''),
    previewUrl: String(assignment.preview_url || assignment.previewUrl || ''),
    label: String(assignment.label || ''),
});

const normalizeCatalogAsset = (asset = {}) => ({
    id: String(asset.id || ''),
    source: 'catalog',
    previewUrl: String(asset.local_path || asset.preview_url || ''),
    orientation: String(asset.orientation || 'landscape'),
    photographer: String(asset.photographer || ''),
    sourceName: String(asset.source || 'catalog'),
    sourceLabel: String(asset.source === 'pexels' ? 'Pexels local' : asset.source || 'Catalog'),
    tags: Array.isArray(asset.tags) ? asset.tags.map((tag) => String(tag)) : [],
    label: String(asset.alt || asset.photographer || asset.id || 'Catalog image'),
});

const normalizeLibraryAsset = (asset = {}) => ({
    id: String(asset.id || ''),
    source: 'library',
    previewUrl: String(asset.preview_url || ''),
    orientation: String(asset.orientation || 'landscape'),
    originalName: String(asset.original_name || asset.id || ''),
    label: String(asset.original_name || asset.id || 'Library image'),
});

const normalizeStagedAsset = (asset = {}) => ({
    token: String(asset.token || ''),
    source: 'staged',
    previewUrl: String(asset.preview_url || ''),
    orientation: String(asset.orientation || 'landscape'),
    originalName: String(asset.original_name || asset.token || ''),
    label: String(asset.original_name || asset.token || 'Uploaded image'),
});

const stringifyAssignmentMap = (assignments) => {
    const normalized = {};

    Object.entries(assignments || {}).forEach(([slotId, assignment]) => {
        const value = normalizeAssignment(assignment);

        if (!['catalog', 'library', 'staged', 'legacy'].includes(value.source)) {
            return;
        }

        normalized[slotId] = {
            source: value.source,
            assetId: value.assetId,
            token: value.token,
            previewUrl: value.previewUrl,
        };
    });

    return JSON.stringify(normalized);
};

// Where an Insert button puts its block in a page's HTML. A whole page must get
// it inside <body>: a block in front of <!DOCTYPE html> makes the saved page a
// fragment, and the sanitizer then drops the page's head and structure. The
// cursor is used only when the source box is on screen and the cursor is inside
// the body; otherwise the block goes at the end of <main>, or of <body>.
const snippetInsertRange = (html, selectionStart, selectionEnd, useCursor) => {
    const value = String(html || '');
    const start = Number.isInteger(selectionStart) ? selectionStart : value.length;
    const end = Number.isInteger(selectionEnd) ? selectionEnd : start;
    const bodyOpen = /<body\b[^>]*>/i.exec(value);
    const isDocument = bodyOpen !== null || /<!doctype|<html\b/i.test(value);

    if (!isDocument) {
        return useCursor ? { start, end } : { start: value.length, end: value.length };
    }

    const lowered = value.toLowerCase();
    const bodyStart = bodyOpen ? bodyOpen.index + bodyOpen[0].length : 0;
    const bodyClose = lowered.lastIndexOf('</body');
    const htmlClose = lowered.lastIndexOf('</html');
    const bodyEnd = bodyClose >= bodyStart ? bodyClose : (htmlClose >= bodyStart ? htmlClose : value.length);

    if (useCursor && bodyOpen && start >= bodyStart && end <= bodyEnd) {
        return { start, end };
    }

    const mainClose = lowered.lastIndexOf('</main', bodyEnd);
    const position = mainClose >= bodyStart ? mainClose : bodyEnd;

    return { start: position, end: position };
};

const websiteMediaStudio = (config = {}) => ({
    selectedTemplateKey: String(config.selectedTemplateKey || ''),
    slots: Array.isArray(config.slots) ? config.slots : [],
    defaults: config.defaults || {},
    templates: Array.isArray(config.templates) ? config.templates : [],
    endpoints: config.endpoints || {},
    previewUrls: config.previewUrls || {},
    defaultSourceUrls: config.defaultSourceUrls || {},
    loadingTemplateDefaults: false,
    templateDefaultsError: '',
    assignments: {},
    initialAssignments: {},
    clearLegacySlots: {},
    libraryAssets: [],
    stagedAssets: [],
    catalogCache: {},
    catalogError: '',
    uploadError: '',
    loadingCatalog: false,
    uploading: false,
    editorPages: normalizeEditorPages(config.editorPages),
    websiteEditorMode: 'design',
    websiteEditorDevice: 'desktop',
    websiteEditorPage: 'home',
    richEditorLoadedPages: {},
    fullPageEditorOpen: false,
    fpePage: 'home',
    fpeDevice: 'desktop',
    fpeReady: false,
    fpeUnsaved: false,
    drawerOpen: false,
    activeSlotId: null,
    activeTab: 'recommended',
    catalogSearch: '',
    orientationFilter: 'all',
    catalogBatchSize: 12,
    catalogVisibleCount: 12,

    init() {
        this.assignments = this.normalizeAssignmentMap(config.assignments || {});
        this.initialAssignments = this.normalizeAssignmentMap(config.assignments || {});
        this.libraryAssets = Array.isArray(config.library)
            ? config.library.map((asset) => normalizeLibraryAsset(asset))
            : [];
        this.stagedAssets = Array.isArray(config.staged)
            ? config.staged.map((asset) => normalizeStagedAsset(asset))
            : [];
        this.activeSlotId = this.slots[0]?.id || null;
        this.websiteEditorPage = this.editorPages[0]?.key || 'home';

        if (!this.selectedTemplateKey && this.templates[0]) {
            this.selectedTemplateKey = String(this.templates[0].key || '');
        }

        this.$watch('selectedTemplateKey', () => {
            this.catalogCache = {};
            this.catalogSearch = '';
            this.orientationFilter = 'all';
            this.catalogVisibleCount = this.catalogBatchSize;

            if (this.drawerOpen && this.activeSlotId) {
                void this.loadCatalog(this.activeSlotId);
            }
        });

        const beforeUnloadHandler = (event) => {
            if (!this.hasUnsavedMediaChanges()) {
                return;
            }

            event.preventDefault();
            event.returnValue = '';
        };

        window.addEventListener('beforeunload', beforeUnloadHandler);
        this.$watch('fullPageEditorOpen', (open) => document.documentElement.classList.toggle('fpe-open', open));
        this.$nextTick(() => this.initRichEditorTracking());
    },

    normalizeAssignmentMap(assignments = {}) {
        const normalized = {};

        Object.entries(assignments).forEach(([slotId, assignment]) => {
            const value = normalizeAssignment(assignment);

            if (!['catalog', 'library', 'staged', 'legacy'].includes(value.source)) {
                return;
            }

            normalized[slotId] = value;
        });

        return normalized;
    },

    openDrawer(slotId) {
        this.activeSlotId = slotId;
        this.drawerOpen = true;
        this.activeTab = 'recommended';
        this.catalogVisibleCount = this.catalogBatchSize;
        this.catalogError = '';
        this.uploadError = '';
        void this.loadCatalog(slotId);
    },

    closeDrawer() {
        this.drawerOpen = false;
        this.catalogError = '';
        this.uploadError = '';
    },

    async loadCatalog(slotId) {
        if (!slotId) {
            return;
        }

        const cacheKey = `${this.selectedTemplateKey}:${slotId}`;
        if (this.catalogCache[cacheKey]) {
            return;
        }

        this.loadingCatalog = true;
        this.catalogError = '';

        try {
            const url = new URL(this.endpoints.catalog, window.location.origin);
            url.searchParams.set('template_key', this.selectedTemplateKey);
            url.searchParams.set('slot_id', slotId);

            const response = await fetch(url.toString(), {
                headers: {
                    Accept: 'application/json',
                },
                credentials: 'same-origin',
            });

            if (!response.ok) {
                throw new Error(`Catalog request failed with status ${response.status}`);
            }

            const payload = await response.json();
            this.catalogCache[cacheKey] = {
                recommended: Array.isArray(payload.recommended)
                    ? payload.recommended.map((asset) => normalizeCatalogAsset(asset))
                    : [],
                assets: Array.isArray(payload.assets)
                    ? payload.assets.map((asset) => normalizeCatalogAsset(asset))
                    : [],
            };
            this.catalogVisibleCount = this.catalogBatchSize;
        } catch (error) {
            this.catalogError = 'The image catalog could not be loaded right now.';
        } finally {
            this.loadingCatalog = false;
        }
    },

    slotAssignment(slotId) {
        return this.assignments[slotId] || null;
    },

    slotPreview(slotId) {
        const assignment = this.slotAssignment(slotId);

        if (assignment && assignment.previewUrl) {
            return assignment.previewUrl;
        }

        const fallback = this.defaults?.[this.selectedTemplateKey]?.[slotId];

        return String(fallback?.preview_url || '');
    },

    templateMeta(key = this.selectedTemplateKey) {
        const templateKey = String(key || '');

        return this.templates.find((template) => String(template.key || '') === templateKey) || null;
    },

    templateText(field, fallback = '') {
        const value = this.templateMeta()?.[field];

        return value ? String(value) : String(fallback || '');
    },

    templateHighlights() {
        const highlights = this.templateMeta()?.highlights;

        return Array.isArray(highlights) ? highlights : [];
    },

    templateName(key = this.selectedTemplateKey) {
        const template = this.templateMeta(key);

        return String(template?.name || key || 'Template');
    },

    slotSourceLabel(slotId) {
        const assignment = this.slotAssignment(slotId);

        if (!assignment) {
            return 'Template default';
        }

        if (assignment.source === 'catalog') {
            return 'Premade catalog';
        }

        if (assignment.source === 'library') {
            return 'Gym library';
        }

        if (assignment.source === 'staged') {
            return 'Pending upload';
        }

        if (assignment.source === 'legacy') {
            return 'Current upload';
        }

        return 'Template default';
    },

    slotLabel(slotId) {
        const slot = this.slots.find((item) => item.id === slotId);

        return slot ? slot.label : slotId;
    },

    activeSlot() {
        return this.slots.find((slot) => slot.id === this.activeSlotId) || null;
    },

    recommendedAssets() {
        const cacheKey = `${this.selectedTemplateKey}:${this.activeSlotId}`;
        const assets = this.catalogCache[cacheKey]?.recommended || [];

        return this.filterAssets(assets);
    },

    catalogAssets() {
        const cacheKey = `${this.selectedTemplateKey}:${this.activeSlotId}`;
        const assets = this.catalogCache[cacheKey]?.assets || [];

        return this.filterAssets(assets);
    },

    visibleCatalogAssets() {
        return this.catalogAssets().slice(0, this.catalogVisibleCount);
    },

    hasMoreCatalogAssets() {
        return this.catalogVisibleCount < this.catalogAssets().length;
    },

    showCatalogTab(scroller = null) {
        this.activeTab = 'catalog';
        this.resetCatalogScroll(scroller);
    },

    showMoreCatalogAssets() {
        this.catalogVisibleCount += this.catalogBatchSize;
    },

    resetCatalogScroll(scroller = null) {
        this.catalogVisibleCount = this.catalogBatchSize;

        if (scroller instanceof HTMLElement) {
            scroller.scrollTop = 0;
        }
    },

    handleCatalogScroll(event) {
        if (this.activeTab !== 'catalog' || !this.hasMoreCatalogAssets()) {
            return;
        }

        const scroller = event.target;

        if (!(scroller instanceof HTMLElement)) {
            return;
        }

        const remaining = scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight;

        if (remaining < 420) {
            this.catalogVisibleCount += this.catalogBatchSize;
        }
    },

    libraryItems() {
        return this.filterAssets([
            ...this.stagedAssets,
            ...this.libraryAssets,
        ]);
    },

    filterAssets(items) {
        const query = this.catalogSearch.trim().toLowerCase();

        return items.filter((asset) => {
            if (this.orientationFilter !== 'all' && asset.orientation !== this.orientationFilter) {
                return false;
            }

            if (query === '') {
                return true;
            }

            const haystack = [
                asset.label,
                asset.photographer,
                asset.originalName,
                asset.id,
                ...(Array.isArray(asset.tags) ? asset.tags : []),
            ]
                .filter(Boolean)
                .join(' ')
                .toLowerCase();

            return haystack.includes(query);
        });
    },

    selectCatalogAsset(asset) {
        if (!this.activeSlotId) {
            return;
        }

        this.assignments[this.activeSlotId] = {
            source: 'catalog',
            assetId: asset.id,
            token: '',
            previewUrl: asset.previewUrl,
            label: asset.label,
        };

        delete this.clearLegacySlots[this.activeSlotId];
    },

    selectLibraryAsset(asset) {
        if (!this.activeSlotId) {
            return;
        }

        if (asset.source === 'staged') {
            this.assignments[this.activeSlotId] = {
                source: 'staged',
                assetId: '',
                token: asset.token,
                previewUrl: asset.previewUrl,
                label: asset.label,
            };
        } else {
            this.assignments[this.activeSlotId] = {
                source: 'library',
                assetId: asset.id,
                token: '',
                previewUrl: asset.previewUrl,
                label: asset.label,
            };
        }

        delete this.clearLegacySlots[this.activeSlotId];
    },

    useDefault(slotId = this.activeSlotId) {
        if (!slotId) {
            return;
        }

        const initial = this.initialAssignments[slotId] || null;

        if (initial && initial.source === 'legacy') {
            this.clearLegacySlots[slotId] = true;
        } else {
            delete this.clearLegacySlots[slotId];
        }

        delete this.assignments[slotId];
    },

    async uploadAsset(event) {
        const input = event.target;
        const file = input instanceof HTMLInputElement ? input.files?.[0] : null;

        if (!(file instanceof File)) {
            return;
        }

        this.uploading = true;
        this.uploadError = '';

        try {
            const formData = new FormData();
            formData.append('file', file);

            const response = await fetch(this.endpoints.stage, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': tokenFromMeta(),
                },
                body: formData,
                credentials: 'same-origin',
            });

            if (!response.ok) {
                throw new Error(`Upload failed with status ${response.status}`);
            }

            const payload = normalizeStagedAsset(await response.json());
            this.stagedAssets = [payload, ...this.stagedAssets.filter((asset) => asset.token !== payload.token)];
            this.selectLibraryAsset(payload);
            this.activeTab = 'library';
            input.value = '';
        } catch (error) {
            this.uploadError = 'The upload could not be staged. Try another image.';
        } finally {
            this.uploading = false;
        }
    },

    async removeStagedAsset(token) {
        if (!token) {
            return;
        }

        const destroyUrl = String(this.endpoints.destroy || '').replace('__TOKEN__', encodeURIComponent(token));

        try {
            await fetch(destroyUrl, {
                method: 'DELETE',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': tokenFromMeta(),
                },
                credentials: 'same-origin',
            });
        } catch (error) {
            // Keep the UI responsive even if cleanup fails.
        }

        this.stagedAssets = this.stagedAssets.filter((asset) => asset.token !== token);

        Object.entries(clone(this.assignments) || {}).forEach(([slotId, assignment]) => {
            if (assignment.source !== 'staged' || assignment.token !== token) {
                return;
            }

            this.useDefault(slotId);
        });
    },

    isAssetSelected(asset) {
        const assignment = this.slotAssignment(this.activeSlotId);

        if (!assignment) {
            return false;
        }

        if (asset.source === 'catalog') {
            return assignment.source === 'catalog' && assignment.assetId === asset.id;
        }

        if (asset.source === 'staged') {
            return assignment.source === 'staged' && assignment.token === asset.token;
        }

        return assignment.source === 'library' && assignment.assetId === asset.id;
    },

    websiteEditorPageMeta(pageKey = this.websiteEditorPage) {
        const key = String(pageKey || '');

        return this.editorPages.find((page) => page.key === key) || this.editorPages[0] || defaultEditorPages[0];
    },

    websiteEditorPageLabel(pageKey = this.websiteEditorPage) {
        return this.websiteEditorPageMeta(pageKey).label;
    },

    setWebsiteEditorPage(pageKey) {
        const key = String(pageKey || '');

        if (!this.editorPages.some((page) => page.key === key)) {
            return;
        }

        if (this.websiteEditorMode === 'rich') {
            this._richSyncToTextarea(this.websiteEditorPage);
        }

        this.websiteEditorPage = key;

        if (this.websiteEditorMode === 'rich') {
            this.$nextTick(() => this._richSyncFromTextarea(key));
        }
    },

    setWebsiteEditorMode(mode) {
        if (!['design', 'rich', 'split', 'code'].includes(mode)) {
            return;
        }

        if (this.websiteEditorMode === 'rich' && mode !== 'rich') {
            this._richSyncToTextarea(this.websiteEditorPage);
        }

        this.websiteEditorMode = mode;

        if (mode === 'rich') {
            this.$nextTick(() => this._richSyncFromTextarea(this.websiteEditorPage));
        }
    },

    setWebsiteEditorDevice(device) {
        if (['desktop', 'mobile'].includes(device)) {
            this.websiteEditorDevice = device;
        }
    },

    websiteEditorTextareaId(pageKey = this.websiteEditorPage) {
        return `page_override_${String(pageKey || 'home')}`;
    },

    websiteEditorTextarea(pageKey = this.websiteEditorPage) {
        const textarea = document.getElementById(this.websiteEditorTextareaId(pageKey));

        return textarea instanceof HTMLTextAreaElement ? textarea : null;
    },

    markWebsitePageEdited(pageKey = this.websiteEditorPage) {
        const key = String(pageKey || 'home');
        const enabled = document.querySelector(`[data-page-override-enabled="${key}"]`);
        const restore = document.querySelector(`[data-page-override-restore="${key}"]`);

        if (enabled instanceof HTMLInputElement) {
            enabled.checked = true;
        }

        if (restore instanceof HTMLInputElement) {
            restore.checked = false;
        }
    },

    // Puts the selected template's own HTML for a page back in the editor and
    // ticks "restore on save", so saving without further edits clears the
    // saved full-page edit instead of freezing a copy of the defaults.
    async loadTemplateDefaults(pageKey = this.websiteEditorPage) {
        const key = String(pageKey || 'home');
        const endpoint = String(this.defaultSourceUrls[key] || '');
        const textarea = this.websiteEditorTextarea(key);

        if (endpoint === '' || !textarea || this.loadingTemplateDefaults) {
            return;
        }

        if (!window.confirm(`Replace the ${this.websiteEditorPageLabel(key)} page HTML in the editor with the template defaults? Unsaved edits to this page will be lost.`)) {
            return;
        }

        this.loadingTemplateDefaults = true;
        this.templateDefaultsError = '';

        try {
            const url = new URL(endpoint, window.location.origin);

            if (this.selectedTemplateKey) {
                url.searchParams.set('template_key', this.selectedTemplateKey);
            }

            const response = await fetch(url.toString(), {
                headers: {
                    Accept: 'application/json',
                },
                credentials: 'same-origin',
            });

            if (!response.ok) {
                throw new Error(`Default source request failed with status ${response.status}`);
            }

            const payload = await response.json();

            textarea.value = String(payload.html || '');

            const enabled = document.querySelector(`[data-page-override-enabled="${key}"]`);
            const restore = document.querySelector(`[data-page-override-restore="${key}"]`);

            if (enabled instanceof HTMLInputElement) {
                enabled.checked = false;
            }

            if (restore instanceof HTMLInputElement) {
                restore.checked = true;
            }

            if (this.websiteEditorMode === 'rich' && this.websiteEditorPage === key) {
                this._richSyncFromTextarea(key);
            }
        } catch (error) {
            this.templateDefaultsError = 'The template defaults could not be loaded right now.';
        } finally {
            this.loadingTemplateDefaults = false;
        }
    },

    websiteEditorPreviewUrl(pageKey = this.websiteEditorPage) {
        const key = String(pageKey || 'home');
        const url = String(this.previewUrls[key] || this.previewUrls.home || '');

        return url !== '' ? url : 'about:blank';
    },

    // The CSP build of Alpine refuses to bind anything on an iframe, so the
    // preview frame's src is set here, from an x-effect on its wrapper.
    syncWebsiteEditorPreview(container) {
        const frame = container?.querySelector('iframe[data-website-editor-frame]');
        const url = this.websiteEditorPreviewUrl(this.websiteEditorPage);

        if (frame instanceof HTMLIFrameElement && frame.getAttribute('src') !== url) {
            frame.setAttribute('src', url);
        }
    },

    editorSnippet(type) {
        const snippets = {
            heading: '<section><h2>Train stronger this week</h2><p>Invite visitors into a clear offer, trial, or coaching result.</p></section>',
            callout: '<section><h3>Small group strength coaching</h3><p>Focused sessions, clear progression, and coach-led accountability from warm-up to final set.</p></section>',
            list: '<section><h3>What members get</h3><ul><li>Measured strength progress</li><li>Technique coaching</li><li>Flexible session options</li></ul></section>',
            image: '<section><h3>Inside the training floor</h3><img src="/images/website-templates/strength-preview.jpg" alt="Strength training floor"></section>',
            link: '<p><a href="/contact">Book a consultation</a></p>',
        };

        return snippets[type] || snippets.heading;
    },

    insertEditorSnippet(type) {
        const snippet = this.editorSnippet(type);

        if (this.websiteEditorMode === 'rich') {
            this._richExecOnDoc('insertHTML', snippet);
            return;
        }

        const textarea = this.websiteEditorTextarea();

        if (!textarea) {
            return;
        }

        // Design mode hides the source box, so its cursor is wherever the page
        // loaded it. Show the box, and do not trust that cursor.
        const sourceVisible = this.websiteEditorMode === 'code' || this.websiteEditorMode === 'split';

        if (!sourceVisible) {
            this.setWebsiteEditorMode('split');
        }

        const { start, end } = snippetInsertRange(textarea.value, textarea.selectionStart, textarea.selectionEnd, sourceVisible);
        const text = textarea.value.trim() === '' ? snippet : `\n${snippet}\n`;

        textarea.setRangeText(text, start, end, 'select');
        textarea.dispatchEvent(new Event('input', { bubbles: true }));
        this.$nextTick(() => textarea.focus());
    },

    templatePreview(slotId) {
        return this.defaults?.[this.selectedTemplateKey]?.[slotId]?.preview_url || '';
    },

    hiddenAssignments() {
        const savable = ['catalog', 'library', 'staged'];
        const posted = Object.entries(this.assignments)
            .filter(([, assignment]) => savable.includes(assignment.source))
            .map(([slotId, assignment]) => ({
                slotId,
                source: assignment.source,
                assetId: assignment.assetId,
                token: assignment.token,
            }));

        // A slot set back to the template default has no entry left. The
        // server keeps a slot it hears nothing about, so say 'default' for it
        // or the old image stays on the public site.
        Object.entries(this.initialAssignments)
            .filter(([slotId, assignment]) => ['catalog', 'library'].includes(assignment.source)
                && !savable.includes(this.assignments[slotId]?.source))
            .forEach(([slotId]) => posted.push({ slotId, source: 'default', assetId: '', token: '' }));

        return posted;
    },

    hiddenPromoteTokens() {
        return Array.from(new Set(
            Object.values(this.assignments)
                .filter((assignment) => assignment.source === 'staged')
                .map((assignment) => String(assignment.token || ''))
                .filter((token) => token !== '')
        ));
    },

    hiddenClearLegacySlots() {
        return Object.keys(this.clearLegacySlots).filter((slotId) => this.clearLegacySlots[slotId]);
    },

    hasUnsavedMediaChanges() {
        if (stringifyAssignmentMap(this.assignments) !== stringifyAssignmentMap(this.initialAssignments)) {
            return true;
        }

        if (this.hiddenClearLegacySlots().length > 0) {
            return true;
        }

        return this.stagedAssets.length > 0;
    },

    // ─── Rich Text Editor (iframe-based, designMode) ───────────────────────────

    initRichEditorTracking() {
        // Toolbar state is refreshed by _richAttachIframeListeners per-iframe.
        // Nothing to do on the main document level.
    },

    _richGetIframe(pageKey) {
        const el = document.getElementById(`rich_iframe_${pageKey}`);
        return el instanceof HTMLIFrameElement ? el : null;
    },

    _richDoc(pageKey) {
        const iframe = this._richGetIframe(pageKey);
        return iframe?.contentDocument || null;
    },

    _richSyncFromTextarea(pageKey) {
        const textarea = this.websiteEditorTextarea(pageKey);
        const iframe = this._richGetIframe(pageKey);

        if (!textarea || !iframe) {
            return;
        }

        const html = textarea.value.trim();
        this.richEditorLoadedPages[pageKey] = html;

        const content = html || '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>body{font-family:sans-serif;padding:1.5rem;line-height:1.7;color:#111}</style></head><body><p></p></body></html>';

        iframe.onload = () => {
            const doc = iframe.contentDocument;

            if (!doc) {
                return;
            }

            try {
                doc.designMode = 'on';
            } catch (e) {
                // ignore
            }

            this._richAttachIframeListeners(pageKey);
        };

        iframe.srcdoc = content;
    },

    _richAttachIframeListeners(pageKey) {
        const iframe = this._richGetIframe(pageKey);
        const doc = iframe?.contentDocument;

        if (!doc) {
            return;
        }

        const sync = () => this._richSyncToTextarea(pageKey);
        const refresh = () => this._richRefreshToolbar(pageKey);

        doc.addEventListener('input', sync);
        doc.addEventListener('keyup', (e) => {
            // catch undo/redo which don't always fire input
            if ((e.ctrlKey || e.metaKey) && (e.key === 'z' || e.key === 'y')) {
                sync();
            }
        });
        doc.addEventListener('selectionchange', refresh);
    },

    _richSyncToTextarea(pageKey) {
        const textarea = this.websiteEditorTextarea(pageKey);
        const doc = this._richDoc(pageKey);

        if (!textarea || !doc || !doc.documentElement) {
            return;
        }

        const newHtml = '<!DOCTYPE html>\n' + doc.documentElement.outerHTML;

        if (textarea.value !== newHtml) {
            textarea.value = newHtml;
            textarea.dispatchEvent(new Event('input', { bubbles: true }));
        }
    },

    _richRefreshToolbar(pageKey) {
        if (this.websiteEditorPage !== pageKey || this.websiteEditorMode !== 'rich') {
            return;
        }

        const doc = this._richDoc(pageKey);

        if (!doc) {
            return;
        }

        // Bold / italic active state
        ['bold', 'italic'].forEach((cmd) => {
            const btn = document.querySelector(`[data-rich-cmd="${cmd}"]`);

            if (btn instanceof HTMLElement) {
                try {
                    btn.classList.toggle('is-active', doc.queryCommandState(cmd));
                } catch (e) {
                    // ignore
                }
            }
        });

        // Format select
        const formatSelect = document.querySelector('[data-rich-format-select]');

        if (!(formatSelect instanceof HTMLSelectElement)) {
            return;
        }

        const sel = doc.getSelection();

        if (!sel || sel.rangeCount === 0) {
            return;
        }

        let el = sel.anchorNode;

        if (el && el.nodeType === Node.TEXT_NODE) {
            el = el.parentElement;
        }

        const blockTags = ['h2', 'h3', 'h4', 'p', 'blockquote'];

        while (el instanceof HTMLElement) {
            const tag = el.tagName.toLowerCase();

            if (blockTags.includes(tag)) {
                formatSelect.value = tag;
                return;
            }

            el = el.parentElement;
        }

        formatSelect.value = 'p';
    },

    _richExecOnDoc(command, value = null) {
        const doc = this._richDoc(this.websiteEditorPage);

        if (!doc) {
            return;
        }

        try {
            doc.execCommand(command, false, value);
        } catch (e) {
            // ignore
        }

        this._richRefreshToolbar(this.websiteEditorPage);
        this._richSyncToTextarea(this.websiteEditorPage);
    },

    richExec(command, value = null) {
        this._richExecOnDoc(command, value);
    },

    richFormatBlock(tag) {
        this._richExecOnDoc('formatBlock', tag);
    },

    richFormatBlockFrom(select) {
        this.richFormatBlock(select.value);
        this.$nextTick(() => select.blur());
    },

    richInsertLink() {
        const doc = this._richDoc(this.websiteEditorPage);

        if (!doc) {
            return;
        }

        const sel = doc.getSelection();
        const selectedText = sel ? sel.toString().trim() : '';
        const url = prompt('Enter link URL:', 'https://');

        if (!url || url.trim() === '' || url.trim() === 'https://') {
            return;
        }

        const safeUrl = url.trim().replace(/"/g, '&quot;');

        if (selectedText) {
            doc.execCommand('createLink', false, url.trim());
            const link = doc.querySelector(`a[href="${url.trim()}"]`);

            if (link) {
                link.setAttribute('target', '_blank');
                link.setAttribute('rel', 'noopener noreferrer');
            }
        } else {
            const text = (prompt('Enter link text:', 'Learn more') || 'Learn more').trim();
            const safeText = text.replace(/</g, '&lt;').replace(/>/g, '&gt;');
            doc.execCommand('insertHTML', false,
                `<a href="${safeUrl}" target="_blank" rel="noopener noreferrer">${safeText}</a>`);
        }

        this._richSyncToTextarea(this.websiteEditorPage);
    },

    richInsertImage() {
        const url = prompt('Enter image URL:', 'https://');

        if (!url || url.trim() === '' || url.trim() === 'https://') {
            return;
        }

        const alt = (prompt('Enter image description (alt text):', '') || '').trim();
        const safeUrl = url.trim().replace(/"/g, '&quot;');
        const safeAlt = alt.replace(/"/g, '&quot;');

        this._richExecOnDoc('insertHTML', `<img src="${safeUrl}" alt="${safeAlt}" loading="lazy">`);
    },

    richInsertHR() {
        this._richExecOnDoc('insertHTML', '<hr>');
    },

    // ─── Full-Page Editor (Flatsome-style) ────────────────────────────────────

    openFullPageEditor(pageKey) {
        const key = String(pageKey || this.websiteEditorPage || 'home');
        this.fpePage = key;
        this.fpeDevice = 'desktop';
        this.fpeReady = false;
        this.fpeUnsaved = false;
        this.fullPageEditorOpen = true;
        document.documentElement.classList.add('fpe-open');
        this.$nextTick(() => {
            this.fpeSetDevice(this.fpeDevice);
            this._fpeLoad(key);
        });
    },

    closeFullPageEditor() {
        if (this.fpeUnsaved) {
            this._fpeSyncBack(this.fpePage);
        }

        this.fullPageEditorOpen = false;
        document.documentElement.classList.remove('fpe-open');
        this._fpeHideFloatingBar();
    },

    fpeSaveAndClose() {
        this._fpeSyncBack(this.fpePage);
        this._fpeMarkEdited(this.fpePage);
        this.closeFullPageEditor();
    },

    fpeSave() {
        this._fpeSyncBack(this.fpePage);
        this._fpeMarkEdited(this.fpePage);
        this.fpeUnsaved = false;
    },

    fpeSwitchPage(pageKey) {
        const key = String(pageKey || 'home');

        if (key === this.fpePage) {
            return;
        }

        this._fpeSyncBack(this.fpePage);
        this.fpePage = key;
        this.fpeReady = false;
        this._fpeHideFloatingBar();
        this.$nextTick(() => this._fpeLoad(key));
    },

    fpeSetDevice(device) {
        this.fpeDevice = device;
        const iframe = this._fpeGetIframe();

        if (!iframe) {
            return;
        }

        if (device === 'mobile') {
            iframe.style.maxWidth = '390px';
            iframe.style.margin = '0 auto';
            iframe.parentElement.style.display = 'flex';
            iframe.parentElement.style.justifyContent = 'center';
            iframe.parentElement.style.background = '#f1f5f9';
        } else {
            iframe.style.maxWidth = '';
            iframe.style.margin = '';

            if (iframe.parentElement) {
                iframe.parentElement.style.display = '';
                iframe.parentElement.style.justifyContent = '';
                iframe.parentElement.style.background = '';
            }
        }
    },

    _fpeGetIframe() {
        const el = document.getElementById('fpe_iframe');
        return el instanceof HTMLIFrameElement ? el : null;
    },

    _fpeDoc() {
        return this._fpeGetIframe()?.contentDocument || null;
    },

    _fpeLoad(pageKey) {
        const textarea = this.websiteEditorTextarea(pageKey);
        const iframe = this._fpeGetIframe();

        if (!iframe) {
            return;
        }

        this.fpeReady = false;
        this._fpeHideFloatingBar();

        const html = textarea?.value?.trim() || '';
        const content = html !== '' ? html : [
            '<!DOCTYPE html><html><head><meta charset="UTF-8">',
            '<style>body{font-family:sans-serif;padding:3rem 2rem;line-height:1.7;color:#0f172a;max-width:900px;margin:0 auto}</style>',
            '</head><body><h2>Start editing</h2><p>Click on any text to edit it. Use the toolbar above to format content.</p></body></html>',
        ].join('');

        const self = this;

        iframe.onload = () => {
            const doc = iframe.contentDocument;

            if (!doc) {
                return;
            }

            try {
                doc.designMode = 'on';
            } catch (e) {
                // ignore
            }

            self._fpeInjectStyles(doc);
            self._fpeAttachListeners(pageKey, iframe, doc);
            self.fpeReady = true;
        };

        iframe.srcdoc = content;
    },

    _fpeInjectStyles(doc) {
        const id = '__fpe_styles__';
        const prev = doc.getElementById(id);

        if (prev) {
            prev.remove();
        }

        const style = doc.createElement('style');
        style.id = id;
        style.textContent = [
            // Scripts cannot run in the editing sandbox, so scroll-reveal
            // content needs an editor-only visible state.
            '[data-reveal], [data-strength-reveal] { opacity: 1 !important; transform: none !important; }',
            'body { cursor: default; }',
            'p, h1, h2, h3, h4, h5, h6, li, td, th, span, div:not([class*="nav"]):not([class*="menu"]), a, blockquote { cursor: text; }',
            'img { cursor: pointer; display: block; }',
            '::selection { background: rgba(99,102,241,0.2); }',
            '',
            /* element hover glow */
            'p:hover, h1:hover, h2:hover, h3:hover, h4:hover, li:hover, blockquote:hover {',
            '  outline: 1px dashed rgba(99,102,241,0.4);',
            '  outline-offset: 3px;',
            '}',
            'img:hover { outline: 2px dashed rgba(99,102,241,0.7); outline-offset: 3px; }',
            'section:hover, div:hover { outline: 1px dashed rgba(148,163,184,0.3); outline-offset: 2px; }',
            /* focused element */
            '*:focus { outline: 2px solid rgba(99,102,241,0.6) !important; outline-offset: 3px; }',
            /* selection cursor */
            '*[contenteditable] { outline: none !important; }',
        ].join('\n');

        if (doc.head) {
            doc.head.appendChild(style);
        } else {
            doc.body?.insertAdjacentElement('beforebegin', style);
        }
    },

    _fpeAttachListeners(pageKey, iframe, doc) {
        const self = this;

        doc.addEventListener('input', () => {
            self.fpeUnsaved = true;
            self._fpeSyncBack(pageKey);
        });

        doc.addEventListener('keyup', (e) => {
            if ((e.ctrlKey || e.metaKey) && (e.key === 'z' || e.key === 'y')) {
                self._fpeSyncBack(pageKey);
            }
        });

        doc.addEventListener('keydown', (e) => {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
                e.preventDefault();
                self.fpeSave();
            }
        });

        doc.addEventListener('selectionchange', () => {
            self._fpeScheduleToolbarUpdate(iframe, doc);
        });

        doc.addEventListener('mouseup', () => {
            self._fpeScheduleToolbarUpdate(iframe, doc);
        });

        doc.addEventListener('mousedown', () => {
            // Brief hide while selecting
            self._fpeHideFloatingBar();
        });
    },

    _fpeToolbarTimer: null,

    _fpeScheduleToolbarUpdate(iframe, doc) {
        clearTimeout(this._fpeToolbarTimer);
        this._fpeToolbarTimer = setTimeout(() => {
            this._fpeUpdateFloatingBar(iframe, doc);
            this._fpeRefreshHeaderState(doc);
        }, 80);
    },

    _fpeSyncBack(pageKey) {
        const textarea = this.websiteEditorTextarea(pageKey);
        const doc = this._fpeDoc();

        if (!textarea || !doc || !doc.documentElement) {
            return;
        }

        const savedDocument = doc.documentElement.cloneNode(true);
        savedDocument.querySelectorAll('style#__fpe_styles__').forEach((style) => style.remove());
        const newHtml = '<!DOCTYPE html>\n' + savedDocument.outerHTML;

        if (textarea.value !== newHtml) {
            textarea.value = newHtml;
            textarea.dispatchEvent(new Event('input', { bubbles: true }));
        }
    },

    _fpeMarkEdited(pageKey) {
        const enabledEl = document.querySelector(`[data-page-override-enabled="${pageKey}"]`);
        const restoreEl = document.querySelector(`[data-page-override-restore="${pageKey}"]`);

        if (enabledEl instanceof HTMLInputElement) {
            enabledEl.checked = true;
        }

        if (restoreEl instanceof HTMLInputElement) {
            restoreEl.checked = false;
        }
    },

    _fpeUpdateFloatingBar(iframe, doc) {
        const bar = document.getElementById('fpe_floating_bar');

        if (!bar) {
            return;
        }

        const sel = doc?.getSelection();

        if (!sel || sel.rangeCount === 0 || sel.isCollapsed) {
            this._fpeHideFloatingBar();
            return;
        }

        try {
            const range = sel.getRangeAt(0);
            const selRect = range.getBoundingClientRect();

            if (!selRect || (selRect.width === 0 && selRect.height === 0)) {
                this._fpeHideFloatingBar();
                return;
            }

            const iframeRect = iframe.getBoundingClientRect();
            bar.style.visibility = 'hidden';
            bar.style.display = 'flex';

            const barH = bar.offsetHeight || 44;
            const barW = bar.offsetWidth || 460;
            const margin = 10;

            const selTop = iframeRect.top + selRect.top;
            const selCenterX = iframeRect.left + selRect.left + selRect.width / 2;

            let top = selTop - barH - margin;
            let arrowClass = 'fpe-bar-arrow-down';

            // If too close to top, show below the selection
            if (top < iframeRect.top + 8) {
                top = iframeRect.top + selRect.bottom + margin;
                arrowClass = 'fpe-bar-arrow-up';
            }

            const left = Math.max(margin, Math.min(selCenterX - barW / 2, window.innerWidth - barW - margin));

            bar.style.top = top + 'px';
            bar.style.left = left + 'px';
            bar.style.visibility = 'visible';

            // Update arrow direction
            const arrowEl = bar.querySelector('[data-fpe-arrow]');

            if (arrowEl instanceof HTMLElement) {
                arrowEl.className = arrowClass;
                arrowEl.style.left = (selCenterX - left) + 'px';
            }

            this._fpeRefreshBarState(doc);
        } catch (e) {
            this._fpeHideFloatingBar();
        }
    },

    _fpeHideFloatingBar() {
        const bar = document.getElementById('fpe_floating_bar');

        if (bar) {
            bar.style.display = 'none';
        }
    },

    _fpeRefreshBarState(doc) {
        ['bold', 'italic'].forEach((cmd) => {
            const btn = document.querySelector(`[data-fpe-cmd="${cmd}"]`);

            if (btn instanceof HTMLElement) {
                try {
                    btn.classList.toggle('is-active', doc.queryCommandState(cmd));
                } catch (e) {
                    // ignore
                }
            }
        });

        const sel = doc?.getSelection();

        if (!sel || sel.rangeCount === 0) {
            return;
        }

        const formatSelect = document.querySelector('[data-fpe-format-select]');

        if (!(formatSelect instanceof HTMLSelectElement)) {
            return;
        }

        let el = sel.anchorNode;

        if (el?.nodeType === Node.TEXT_NODE) {
            el = el.parentElement;
        }

        const blockTags = ['h2', 'h3', 'h4', 'p', 'blockquote'];

        while (el instanceof HTMLElement) {
            const tag = el.tagName.toLowerCase();

            if (blockTags.includes(tag)) {
                formatSelect.value = tag;
                return;
            }

            el = el.parentElement;
        }

        formatSelect.value = 'p';
    },

    _fpeRefreshHeaderState(doc) {
        this._fpeRefreshBarState(doc);

        ['bold', 'italic'].forEach((cmd) => {
            const btn = document.querySelector(`[data-fpe-header-cmd="${cmd}"]`);

            if (btn instanceof HTMLElement) {
                try {
                    btn.classList.toggle('is-active', doc.queryCommandState(cmd));
                } catch (e) {
                    // ignore
                }
            }
        });
    },

    _fpeExec(cmd, val = null) {
        const doc = this._fpeDoc();

        if (!doc) {
            return;
        }

        try {
            doc.execCommand(cmd, false, val);
        } catch (e) {
            // ignore
        }

        this._fpeRefreshBarState(doc);
        this._fpeSyncBack(this.fpePage);
        this.fpeUnsaved = true;
    },

    fpeExec(cmd, val = null) {
        this._fpeExec(cmd, val);
    },

    fpeFormatBlock(tag) {
        this._fpeExec('formatBlock', tag);
    },

    fpeFormatBlockFrom(select) {
        this.fpeFormatBlock(select.value);
        this.$nextTick(() => select.blur());
    },

    fpeInsertLink() {
        const doc = this._fpeDoc();

        if (!doc) {
            return;
        }

        const sel = doc.getSelection();
        const selectedText = sel?.toString()?.trim() || '';
        const url = prompt('Enter link URL:', 'https://');

        if (!url || url.trim() === '' || url.trim() === 'https://') {
            return;
        }

        const safeUrl = url.trim().replace(/"/g, '&quot;');

        if (selectedText) {
            doc.execCommand('createLink', false, url.trim());

            const link = doc.querySelector(`a[href="${url.trim()}"]`);

            if (link) {
                link.setAttribute('target', '_blank');
                link.setAttribute('rel', 'noopener noreferrer');
            }
        } else {
            const text = (prompt('Enter link text:', 'Learn more') || 'Learn more').trim();
            const safeText = text.replace(/</g, '&lt;').replace(/>/g, '&gt;');
            doc.execCommand('insertHTML', false,
                `<a href="${safeUrl}" target="_blank" rel="noopener noreferrer">${safeText}</a>`);
        }

        this._fpeSyncBack(this.fpePage);
        this.fpeUnsaved = true;
    },

    fpeInsertHR() {
        this._fpeExec('insertHTML', '<hr>');
    },

    fpeInsertImage() {
        const url = prompt('Enter image URL:', 'https://');

        if (!url || url.trim() === '' || url.trim() === 'https://') {
            return;
        }

        const alt = (prompt('Enter image alt text (optional):', '') || '').trim();
        const safeUrl = url.trim().replace(/"/g, '&quot;');
        const safeAlt = alt.replace(/"/g, '&quot;');
        this._fpeExec('insertHTML', `<img src="${safeUrl}" alt="${safeAlt}" loading="lazy">`);
    },
});

// The page loads the CSP build of Alpine, which cannot call a global function
// from x-data, so the component is registered by name and reads its config
// from the JSON block the Blade view renders.
const websiteMediaStudioConfig = () => {
    const source = document.getElementById('website-media-studio-config');

    if (!source) {
        return {};
    }

    try {
        return JSON.parse(source.textContent || '{}') || {};
    } catch (error) {
        return {};
    }
};

const registerWebsiteMediaStudio = (Alpine) => {
    Alpine.data('websiteMediaStudio', () => websiteMediaStudio(websiteMediaStudioConfig()));
};

if (window.Alpine) {
    registerWebsiteMediaStudio(window.Alpine);
} else {
    document.addEventListener('alpine:init', () => registerWebsiteMediaStudio(window.Alpine));
}
