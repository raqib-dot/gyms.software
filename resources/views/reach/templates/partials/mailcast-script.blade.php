@once
    @if(!empty($mailcastEditor['script_url']))
        <script @cspNonce src="{{ $mailcastEditor['script_url'] }}"></script>
    @endif
@endonce

<script @cspNonce>
    (() => {
        const form = document.getElementById(@json($formId));
        const container = document.getElementById(@json($containerId));
        const stateInput = document.getElementById('editor_state_json');
        const htmlInput = document.getElementById('html');
        const statusEl = document.getElementById(@json($statusId));
        const alertEl = document.getElementById(@json($alertId));
        const config = @json($mailcastEditor);
        const editorRequired = config?.required !== false;
        const initialDesign = config && config.initial_design && typeof config.initial_design === 'object'
            ? config.initial_design
            : null;
        const previewReplacementPairs = Array.isArray(config?.merge_tags)
            ? config.merge_tags
                .filter((tag) => tag && typeof tag.name === 'string' && typeof tag.value === 'string')
                .map((tag) => ({
                    token: '{' + '{' + tag.name + '}' + '}',
                    preview: tag.value,
                }))
                .filter((pair) => pair.preview !== pair.token)
                .sort((left, right) => right.preview.length - left.preview.length)
            : [];

        if (!form || !container || !stateInput || !htmlInput || !config) {
            return;
        }

        let editor = null;
        let submitting = false;
        let editorReady = false;
        let mergeTagsApplied = false;
        let designLoadAttempts = 0;
        let designLoadScheduled = false;
        let activeSaveToken = 0;
        let saveFallbackTimer = null;

        const setStatus = (message, tone = 'muted') => {
            if (!statusEl) return;

            statusEl.textContent = message;
            statusEl.className = 'text-xs font-medium';

            if (tone === 'success') {
                statusEl.classList.add('text-green-600');
                return;
            }

            if (tone === 'warning') {
                statusEl.classList.add('text-amber-600');
                return;
            }

            if (tone === 'danger') {
                statusEl.classList.add('text-red-600');
                return;
            }

            statusEl.classList.add('text-gray-500');
        };

        const showAlert = (message) => {
            if (!alertEl) return;

            alertEl.textContent = message;
            alertEl.classList.remove('hidden');
        };

        const hideAlert = () => {
            if (!alertEl) return;

            alertEl.textContent = '';
            alertEl.classList.add('hidden');
        };

        const submitWithPayload = (design, html) => {
            const normalizedDesign = restoreStoredTokens(design);
            const normalizedHtml = restoreStoredTokens(html);

            stateInput.value = JSON.stringify({
                provider: 'mailcast',
                design: normalizedDesign,
            });
            htmlInput.value = typeof normalizedHtml === 'string' ? normalizedHtml : String(normalizedHtml ?? '');

            submitting = false;
            setStatus('Saving template...', 'success');
            form.submit();
        };

        const isPromiseLike = (value) => value && typeof value.then === 'function';

        const clearSaveFallback = () => {
            if (saveFallbackTimer) {
                window.clearTimeout(saveFallbackTimer);
                saveFallbackTimer = null;
            }
        };

        const replaceTokenValues = (value, direction = 'preview') => {
            if (typeof value === 'string') {
                let output = value;
                for (const pair of previewReplacementPairs) {
                    if (!pair.preview || !pair.token) {
                        continue;
                    }

                    if (direction === 'preview') {
                        output = output.split(pair.token).join(pair.preview);
                    } else {
                        output = output.split(pair.preview).join(pair.token);
                    }
                }

                return output;
            }

            if (Array.isArray(value)) {
                return value.map((item) => replaceTokenValues(item, direction));
            }

            if (value && typeof value === 'object') {
                const output = {};

                for (const [key, item] of Object.entries(value)) {
                    output[key] = replaceTokenValues(item, direction);
                }

                return output;
            }

            return value;
        };

        const hydratePreviewTokens = (value) => replaceTokenValues(value, 'preview');
        const restoreStoredTokens = (value) => replaceTokenValues(value, 'stored');

        const looksLikeDesign = (value) => {
            if (!value || typeof value !== 'object' || Array.isArray(value)) {
                return false;
            }

            return Boolean(
                value.schemaVersion
                || value.body
                || value.rows
                || (value.id && value.type)
            );
        };

        const normalizeSavePayload = (...args) => {
            let design = null;
            let html = null;

            const inspect = (value) => {
                if (value == null) {
                    return;
                }

                if (typeof value === 'string') {
                    if (html === null) {
                        html = value;
                    }

                    return;
                }

                if (Array.isArray(value)) {
                    value.forEach(inspect);
                    return;
                }

                if (typeof value !== 'object') {
                    return;
                }

                if (design === null && value.design && typeof value.design === 'object') {
                    design = value.design;
                }

                if (html === null) {
                    for (const key of ['html', 'renderedHtml', 'rendered_html', 'exportedHtml', 'exported_html', 'content']) {
                        if (typeof value[key] === 'string') {
                            html = value[key];
                            break;
                        }
                    }
                }

                if (design === null && looksLikeDesign(value)) {
                    design = value;
                }

                if (design === null && value.projectData && typeof value.projectData === 'object') {
                    design = value.projectData;
                }

                if (design === null && value.data && typeof value.data === 'object') {
                    inspect(value.data);
                }

                if (design === null && value.payload && typeof value.payload === 'object') {
                    inspect(value.payload);
                }

                if (design === null && value.document && typeof value.document === 'object') {
                    inspect(value.document);
                }

                if (design === null && value.result && typeof value.result === 'object') {
                    inspect(value.result);
                }
            };

            inspect(args);

            if (args.length >= 2) {
                if (design === null && args[0] && typeof args[0] === 'object') {
                    design = args[0];
                }

                if (html === null && typeof args[1] === 'string') {
                    html = args[1];
                }
            }

            return { design, html };
        };

        const callEditorMethod = async (methodName, ...args) => {
            if (!editor || typeof editor[methodName] !== 'function') {
                return null;
            }

            try {
                const result = editor[methodName](...args);

                if (isPromiseLike(result)) {
                    return await result;
                }

                return result;
            } catch (error) {
                return null;
            }
        };

        const collectEditorPayload = async () => {
            const exportedDesign = normalizeSavePayload(await callEditorMethod('exportDesign'));
            const exportHtmlResult = await callEditorMethod('exportHtml');
            const exportedHtml = normalizeSavePayload(exportHtmlResult);

            if (typeof exportHtmlResult === 'string' && !exportedHtml.html) {
                exportedHtml.html = exportHtmlResult;
            }

            return {
                design:
                    exportedDesign.design
                    ?? exportedHtml.design
                    ?? null,
                html:
                    typeof exportedHtml.html === 'string'
                        ? exportedHtml.html
                        : null,
            };
        };

        const finalizeEditorSave = (payload, saveToken = activeSaveToken) => {
            if (!submitting || saveToken !== activeSaveToken) {
                return true;
            }

            if (!payload?.design || typeof payload.html !== 'string' || payload.html.trim() === '') {
                return false;
            }

            clearSaveFallback();
            hideAlert();
            submitWithPayload(payload.design, payload.html);

            return true;
        };

        const failSave = (message) => {
            clearSaveFallback();
            submitting = false;
            setStatus('Save failed', 'danger');
            showAlert(message);
        };

        const handleSaveResult = (saveToken, ...args) => {
            const payload = normalizeSavePayload(...args);

            if (finalizeEditorSave(payload, saveToken)) {
                return;
            }

            clearSaveFallback();
            saveFallbackTimer = window.setTimeout(async () => {
                if (!submitting || saveToken !== activeSaveToken) {
                    return;
                }

                const exportedPayload = await collectEditorPayload();

                if (!finalizeEditorSave(exportedPayload, saveToken)) {
                    failSave('Mailcast did not return the updated template content. Please try saving again.');
                }
            }, 300);
        };

        const applyMergeTags = () => {
            if (!editor || mergeTagsApplied) {
                return;
            }

            if (!Array.isArray(config.merge_tags) || config.merge_tags.length === 0) {
                mergeTagsApplied = true;
                return;
            }

            try {
                editor.setMergeTags(config.merge_tags);
                mergeTagsApplied = true;
            } catch (error) {
                window.setTimeout(applyMergeTags, 150);
            }
        };

        const tryLoadInitialDesign = () => {
            if (!editor || !editorReady || !initialDesign) {
                return;
            }

            designLoadAttempts += 1;
            setStatus(designLoadAttempts === 1 ? 'Loading template...' : 'Retrying template load...');

            try {
                editor.load(hydratePreviewTokens(initialDesign));

                if (designLoadAttempts < 3) {
                    window.setTimeout(tryLoadInitialDesign, 250);
                } else {
                    setStatus('Editor ready', 'success');
                }
            } catch (error) {
                if (designLoadAttempts < 4) {
                    window.setTimeout(tryLoadInitialDesign, 200 * designLoadAttempts);
                    return;
                }

                showAlert('Mailcast loaded, but the saved design could not be restored. The template HTML is still safe on the server.');
                setStatus('Template load failed', 'warning');
            }
        };

        const scheduleInitialDesignLoad = () => {
            if (!initialDesign || designLoadScheduled) {
                return;
            }

            designLoadScheduled = true;

            window.setTimeout(() => {
                tryLoadInitialDesign();
            }, 0);
        };

        const bootstrapEditor = () => {
            if (!editor || !editorReady) {
                return;
            }

            hideAlert();
            applyMergeTags();

            if (initialDesign) {
                scheduleInitialDesignLoad();
                return;
            }

            setStatus('Editor ready', 'success');
        };

        const handleMessage = (event) => {
            if (!event || typeof event !== 'object') {
                return;
            }

            if (event.origin !== config.base_url) {
                return;
            }

            const payload = event.data || {};

            if (payload.type === 'MC_READY') {
                editorReady = true;
                bootstrapEditor();
                return;
            }

            if (payload.type !== 'MC_ERROR') {
                return;
            }

            submitting = false;
            setStatus('Editor error', 'danger');
            showAlert(payload.message || 'Mailcast reported an unexpected editor error.');
        };

        const initEditor = () => {
            if (config.error) {
                showAlert(config.error);
                setStatus('Editor unavailable', 'warning');
            }

            if (!window.MCEditor) {
                setStatus('Editor unavailable', 'danger');
                showAlert(config.error || 'The Mailcast editor SDK did not load. Refresh the page and try again.');

                return;
            }

            if (!config.access_token) {
                setStatus('Editor unavailable', 'danger');
                showAlert(config.error || 'Mailcast did not return an editor token for this gym.');

                return;
            }

            setStatus('Loading editor...');

            editor = window.MCEditor.init({
                container,
                token: config.access_token,
                baseUrl: config.base_url,
                height: '100%',
                onReady: () => {
                    editorReady = true;
                    bootstrapEditor();
                },
                onChange: () => {
                    if (!submitting) {
                        setStatus('Unsaved changes');
                    }
                },
                onSave: (...args) => {
                    handleSaveResult(activeSaveToken, ...args);
                },
            });

            if (editorReady) {
                bootstrapEditor();
            }
        };

        form.addEventListener('submit', (event) => {
            if (!editor) {
                if (!editorRequired) {
                    return;
                }

                event.preventDefault();
                setStatus('Editor unavailable', 'danger');
                showAlert(config.error || 'Mailcast is required for this gym, but the editor is not ready yet.');

                return;
            }

            if (submitting) {
                return;
            }

            event.preventDefault();
            hideAlert();
            submitting = true;
            activeSaveToken += 1;
            const saveToken = activeSaveToken;
            clearSaveFallback();
            setStatus('Preparing save...');

            try {
                if (typeof editor.save === 'function') {
                    const saveResult = editor.save();

                    if (isPromiseLike(saveResult)) {
                        saveResult
                            .then((result) => {
                                if (result !== undefined) {
                                    handleSaveResult(saveToken, result);
                                }
                            })
                            .catch(() => {
                                failSave('Mailcast could not export the template. Please refresh the page and try again.');
                            });
                    } else if (saveResult !== undefined) {
                        handleSaveResult(saveToken, saveResult);
                    } else {
                        handleSaveResult(saveToken);
                    }
                } else {
                    handleSaveResult(saveToken);
                }
            } catch (error) {
                failSave('Mailcast could not export the template. Please refresh the page and try again.');
            }
        });

        window.addEventListener('message', handleMessage);

        initEditor();
    })();
</script>
