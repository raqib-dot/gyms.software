import React, { useCallback, useEffect, useRef, useState } from 'react';
import { BookOpen, ChevronDown, Download, FileText, Printer, Settings, TriangleAlert } from 'lucide-react';
import NodesColumn from './components/NodesColumn';
import FilesColumn from './components/FilesColumn';
import LogViewer from './components/LogViewer';

const buildQuery = (params) => {
    const query = new URLSearchParams();
    Object.entries(params).forEach(([key, value]) => {
        if (value != null && value !== '') {
            query.set(key, String(value));
        }
    });
    return query.toString();
};

function ExportMenu({ exportHref, disabled }) {
    const [open, setOpen] = useState(false);
    const containerRef = useRef(null);

    const onBlur = (event) => {
        if (!containerRef.current?.contains(event.relatedTarget)) {
            setOpen(false);
        }
    };

    return (
        <div className="aer-download" ref={containerRef} onBlur={onBlur}>
            <button type="button" className="aer-ghost-btn" onClick={() => setOpen((value) => !value)} aria-expanded={open}>
                <Download size={14} aria-hidden="true" />
                Export
                <ChevronDown size={13} aria-hidden="true" />
            </button>
            {open && (
                <div className="aer-menu">
                    {disabled ? (
                        <p className="aer-menu-note">Select a log file first.</p>
                    ) : (
                        <>
                            <a href={exportHref} onClick={() => setOpen(false)}>
                                <FileText size={13} aria-hidden="true" />
                                Download this log file
                            </a>
                            <button
                                type="button"
                                onClick={() => {
                                    setOpen(false);
                                    window.print();
                                }}
                            >
                                <Printer size={13} aria-hidden="true" />
                                Print
                            </button>
                        </>
                    )}
                </div>
            )}
        </div>
    );
}

function SettingsMenu({ linesPerPage, onLinesPerPage }) {
    const [open, setOpen] = useState(false);
    const containerRef = useRef(null);

    const onBlur = (event) => {
        if (!containerRef.current?.contains(event.relatedTarget)) {
            setOpen(false);
        }
    };

    return (
        <div className="aer-download" ref={containerRef} onBlur={onBlur}>
            <button type="button" className="aer-ghost-btn" onClick={() => setOpen((value) => !value)} aria-expanded={open}>
                <Settings size={14} aria-hidden="true" />
                Settings
            </button>
            {open && (
                <div className="aer-menu aer-settings-menu">
                    <label>
                        Lines per page
                        <select value={linesPerPage} onChange={(event) => onLinesPerPage(Number(event.target.value))}>
                            <option value={25}>25</option>
                            <option value={50}>50</option>
                            <option value={100}>100</option>
                            <option value={200}>200</option>
                        </select>
                    </label>
                </div>
            )}
        </div>
    );
}

export default function ErrorReportsApp({ initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [nodesLoading, setNodesLoading] = useState(false);
    const [error, setError] = useState(null);
    const [linesPerPage, setLinesPerPage] = useState(50);

    // Selected file + its raw content.
    const [selectedFile, setSelectedFile] = useState(null);
    const [fileState, setFileState] = useState({ loading: false, content: null, truncated: false, error: null });
    const fileAbortRef = useRef(null);
    const dataAbortRef = useRef(null);

    const urls = payload?.urls;

    const loadFile = useCallback(async (nodeUuid, fileName) => {
        if (!urls?.file || !nodeUuid || !fileName) {
            return;
        }
        fileAbortRef.current?.abort();
        const controller = new AbortController();
        fileAbortRef.current = controller;
        setSelectedFile(fileName);
        setFileState({ loading: true, content: null, truncated: false, error: null });

        try {
            const response = await fetch(`${urls.file}?${buildQuery({ node: nodeUuid, file: fileName })}`, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            const body = await response.json();
            if (!response.ok || !body.success) {
                throw new Error(body.message || `HTTP ${response.status}`);
            }
            setFileState({ loading: false, content: body.content ?? '', truncated: Boolean(body.truncated), error: null });
        } catch (fetchError) {
            if (fetchError.name !== 'AbortError') {
                setFileState({ loading: false, content: null, truncated: false, error: fetchError.message });
            }
        }
    }, [urls?.file]);

    const loadNode = useCallback(async (nodeUuid) => {
        if (!urls?.data) {
            return;
        }
        dataAbortRef.current?.abort();
        const controller = new AbortController();
        dataAbortRef.current = controller;
        setNodesLoading(true);
        setError(null);

        try {
            const response = await fetch(`${urls.data}?${buildQuery({ node: nodeUuid })}`, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            const fresh = await response.json();
            setPayload(fresh);
            setSelectedFile(null);
            setFileState({ loading: false, content: null, truncated: false, error: null });
        } catch (fetchError) {
            if (fetchError.name !== 'AbortError') {
                console.error('Error reports refresh failed.', fetchError);
                setError('Could not load the node data. Showing the last loaded state.');
            }
        } finally {
            if (dataAbortRef.current === controller) {
                setNodesLoading(false);
            }
        }
    }, [urls?.data]);

    // Auto-open the newest log file of the selected node.
    useEffect(() => {
        if (!selectedFile && payload?.files?.length > 0 && payload.selectedNode) {
            loadFile(payload.selectedNode, payload.files[0].name);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [payload]);

    if (!payload) {
        return (
            <div className="admin-error-reports">
                <div className="aer-card aer-fallback">
                    <h2>Error Reports</h2>
                    <p>The page data could not be loaded. Refresh the page to try again.</p>
                </div>
            </div>
        );
    }

    const exportHref = selectedFile
        ? `${urls.export}?${buildQuery({ node: payload.selectedNode, file: selectedFile })}`
        : '#';

    return (
        <div className="admin-error-reports">
            <header className="aer-header">
                <div className="aer-header-titles">
                    <span className="aer-header-icon" aria-hidden="true">
                        <TriangleAlert size={22} />
                    </span>
                    <div>
                        <h1>Error Reports</h1>
                        <p>Browse log files across all cluster nodes.</p>
                    </div>
                </div>
                <div className="aer-header-actions">
                    <a
                        className="aer-ghost-btn"
                        href="https://laravel.com/docs/11.x/logging"
                        target="_blank"
                        rel="noreferrer"
                    >
                        <BookOpen size={14} aria-hidden="true" />
                        Documentation
                    </a>
                    <ExportMenu exportHref={exportHref} disabled={!selectedFile} />
                    <SettingsMenu linesPerPage={linesPerPage} onLinesPerPage={setLinesPerPage} />
                </div>
            </header>

            {error && <div className="aer-card aer-error" role="alert">{error}</div>}

            <div className={`aer-card aer-browser${nodesLoading ? ' is-loading' : ''}`}>
                <NodesColumn
                    nodes={payload.nodes}
                    selectedUuid={payload.selectedNode}
                    onSelect={(uuid) => loadNode(uuid)}
                />
                <FilesColumn
                    files={payload.files}
                    filesError={payload.filesError}
                    nodeName={payload.nodes.find((node) => node.uuid === payload.selectedNode)?.name ?? ''}
                    selectedFile={selectedFile}
                    onSelect={(name) => loadFile(payload.selectedNode, name)}
                />
                <LogViewer
                    file={selectedFile}
                    state={fileState}
                    linesPerPage={linesPerPage}
                    onLinesPerPage={setLinesPerPage}
                    onRefresh={() => selectedFile && loadFile(payload.selectedNode, selectedFile)}
                />
            </div>
        </div>
    );
}
