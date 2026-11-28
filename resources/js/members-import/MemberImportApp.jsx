import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
    AlertTriangle,
    ArrowLeft,
    CheckCircle2,
    Download,
    Eye,
    FileText,
    ListChecks,
    Loader2,
    Lock,
    Upload,
    UploadCloud,
    X,
    Zap,
} from 'lucide-react';

import { runImportTurns, summaryMessage } from './importTurns.js';

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

/**
 * Mirrors MemberCsvService: first_name + surname are required, plus email or
 * member_number as the identifier. Everything else is optional.
 */
const REQUIRED_FIELDS = [
    { name: 'first_name', hint: 'Required' },
    { name: 'surname', hint: 'Required' },
    { name: 'email', hint: 'Required or member_number' },
    { name: 'member_number', hint: 'Required or email' },
];

const OPTIONAL_FIELDS = [
    { name: 'date_of_birth', hint: 'DD-MM-YYYY' },
    { name: 'registration_date', hint: 'DD-MM-YYYY' },
    { name: 'membership_plan_id', hint: 'or membership_plan_name' },
    { name: 'membership_start_date', hint: 'DD-MM-YYYY' },
    { name: 'membership_end_date', hint: 'DD-MM-YYYY' },
    { name: 'phone_number', hint: '' },
    { name: 'photo_path', hint: '' },
    { name: 'house_number', hint: '' },
    { name: 'address', hint: '' },
    { name: 'city', hint: '' },
    { name: 'postcode', hint: '' },
    { name: 'is_active', hint: '1 or 0' },
    { name: 'pin_code', hint: '5 digits, generated if blank' },
    { name: 'fingerprint_data', hint: '' },
];

/**
 * One turn of the import: the whole file, and the row to start from. The
 * server answers with that turn's results and where the next turn starts.
 */
const sendImportTurn = async (url, file, start) => {
    const data = new FormData();
    data.append('csv_file', file);
    data.append('start', String(start));

    const response = await fetch(url, {
        method: 'POST',
        headers: {
            Accept: 'application/json',
            'X-CSRF-TOKEN': csrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        body: data,
    });

    return { status: response.status, body: await response.json().catch(() => null) };
};

const formatBytes = (bytes) => {
    if (bytes >= 1024 * 1024) {
        return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
    }
    if (bytes >= 1024) {
        return `${Math.round(bytes / 1024)} KB`;
    }
    return `${bytes} B`;
};

function ExampleCsvModal({ headers, exampleRow, onClose }) {
    return (
        <div className="mi-modal-overlay" role="dialog" aria-modal="true" aria-label="Example CSV" onClick={onClose}>
            <div className="mi-modal" onClick={(event) => event.stopPropagation()}>
                <div className="mi-modal-head">
                    <h2 className="mi-modal-title">Example CSV</h2>
                    <button type="button" className="mi-icon-btn" onClick={onClose} aria-label="Close">
                        <X size={16} />
                    </button>
                </div>
                <p className="mi-modal-sub">
                    One row per member. The template you can download has these columns and this example row.
                </p>
                <div className="mi-modal-table-wrap">
                    <table className="mi-modal-table">
                        <thead>
                            <tr>
                                <th>Column</th>
                                <th>Example</th>
                            </tr>
                        </thead>
                        <tbody>
                            {headers.map((header, index) => (
                                <tr key={header}>
                                    <td><code>{header}</code></td>
                                    <td>{exampleRow[index] ?? ''}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    );
}

export default function MemberImportApp({ payload }) {
    const urls = payload?.urls ?? {};
    const headers = payload?.csvHeaders ?? [];
    const exampleRow = payload?.exampleRow ?? [];
    const maxFileSizeMb = payload?.maxFileSizeMb ?? 10;

    const [file, setFile] = useState(null);
    const [fileError, setFileError] = useState(null);
    const [dragging, setDragging] = useState(false);
    const [showExample, setShowExample] = useState(false);
    const [importing, setImporting] = useState(false);
    const [submitError, setSubmitError] = useState(null);
    const [outcome, setOutcome] = useState(null);
    const [progress, setProgress] = useState(null);

    const fileInputRef = useRef(null);
    const resultsRef = useRef(null);
    // Where the file on screen stopped when a turn failed, and the counts so
    // far. Import Members then carries on from that row instead of starting
    // the file again.
    const resumeRef = useRef(null);

    // The page sends the rest of the file itself, so leaving it part way
    // leaves the file part imported. The browser asks before the tab closes.
    useEffect(() => {
        if (!importing) {
            return undefined;
        }

        const warn = (event) => {
            event.preventDefault();
            event.returnValue = '';
        };
        window.addEventListener('beforeunload', warn);

        return () => window.removeEventListener('beforeunload', warn);
    }, [importing]);

    const maxBytes = maxFileSizeMb * 1024 * 1024;

    const acceptFile = useCallback((candidate) => {
        if (!candidate) {
            return;
        }

        setSubmitError(null);
        setOutcome(null);
        resumeRef.current = null;

        const name = candidate.name.toLowerCase();
        if (!name.endsWith('.csv') && !name.endsWith('.txt')) {
            setFile(null);
            setFileError('That file is not a CSV. Choose a .csv file.');
            return;
        }

        if (candidate.size > maxBytes) {
            setFile(null);
            setFileError(`That file is ${formatBytes(candidate.size)}. The limit is ${maxFileSizeMb} MB.`);
            return;
        }

        setFileError(null);
        setFile(candidate);
    }, [maxBytes, maxFileSizeMb]);

    const onDrop = useCallback((event) => {
        event.preventDefault();
        setDragging(false);
        acceptFile(event.dataTransfer?.files?.[0] ?? null);
    }, [acceptFile]);

    const onBrowse = useCallback((event) => {
        acceptFile(event.target.files?.[0] ?? null);
        event.target.value = '';
    }, [acceptFile]);

    const clearFile = useCallback(() => {
        setFile(null);
        setFileError(null);
        resumeRef.current = null;
    }, []);

    const submit = useCallback(async () => {
        if (!file || importing) {
            return;
        }

        setImporting(true);
        setSubmitError(null);
        setOutcome(null);

        const showResults = () => {
            window.requestAnimationFrame(() => {
                resultsRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' });
            });
        };

        const resume = resumeRef.current;

        try {
            const run = await runImportTurns({
                sendTurn: (start) => sendImportTurn(urls.import, file, start),
                start: resume?.start ?? 0,
                results: resume?.results ?? null,
                onProgress: setProgress,
            });

            if (run.finished) {
                resumeRef.current = null;
                setOutcome({ message: run.message, results: run.results, finished: true });
                setFile(null);
                showResults();
                return;
            }

            // Keeps the file and what is done so far, so the next press of
            // Import Members carries on from the row that stopped. Not after
            // a session expiry or a problem with the file: trying again
            // fails the same way.
            resumeRef.current = run.resumable ? { start: run.start, results: run.results } : null;
            if (run.results) {
                setOutcome({ message: summaryMessage(run.results, false), results: run.results, finished: false });
                showResults();
            }
            setSubmitError(run.message);
        } finally {
            setImporting(false);
            setProgress(null);
        }
    }, [file, importing, urls.import]);

    const results = outcome?.results ?? null;
    const summaryCards = useMemo(() => (results ? [
        { label: 'Created', value: results.created, tone: 'green' },
        { label: 'Updated', value: results.updated, tone: 'blue' },
        { label: 'Restored', value: results.restored, tone: 'blue' },
        { label: 'Failed', value: results.failed, tone: results.failed > 0 ? 'red' : 'muted' },
    ] : []), [results]);

    return (
        <div className="members-import">
            <div className="mi-head">
                <div>
                    <h1 className="mi-title">Import Members</h1>
                    <p className="mi-sub">Quickly import members using a CSV file.</p>
                </div>
                <div className="mi-head-actions">
                    <a href={urls.membersIndex} className="mi-btn mi-btn-secondary">
                        <ArrowLeft size={15} />
                        Back to Members
                    </a>
                    <a href={urls.template} className="mi-btn mi-btn-secondary">
                        <Download size={15} />
                        Download Template
                    </a>
                </div>
            </div>

            {results && (
                <div className="mi-card mi-results" ref={resultsRef}>
                    <div className={`mi-banner ${results.failed > 0 || outcome.finished === false ? 'mi-banner-warn' : 'mi-banner-ok'}`}>
                        {results.failed > 0 || outcome.finished === false ? <AlertTriangle size={16} /> : <CheckCircle2 size={16} />}
                        <span>{outcome.message}</span>
                    </div>
                    <div className="mi-results-grid">
                        {summaryCards.map((card) => (
                            <div key={card.label} className={`mi-metric mi-metric-${card.tone}`}>
                                <span className="mi-metric-value">{card.value}</span>
                                <span className="mi-metric-label">{card.label}</span>
                            </div>
                        ))}
                    </div>
                    {(results.errors ?? []).length > 0 && (
                        <div className="mi-errors">
                            <h3 className="mi-errors-title">Rows that failed</h3>
                            <div className="mi-errors-table-wrap">
                                <table className="mi-errors-table">
                                    <thead>
                                        <tr>
                                            <th>Row</th>
                                            <th>Problem</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {results.errors.map((error) => (
                                            <tr key={`${error.row}-${error.error}`}>
                                                <td>{error.row}</td>
                                                <td>{error.error}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                            <p className="mi-errors-hint">
                                Fix these rows in your file and import it again. Members already imported are updated, not added twice.
                            </p>
                        </div>
                    )}
                </div>
            )}

            <div className="mi-layout">
                <div className="mi-card mi-upload-card">
                    <div
                        className={`mi-dropzone${dragging ? ' mi-dropzone-active' : ''}${file ? ' mi-dropzone-filled' : ''}`}
                        onDragOver={(event) => { event.preventDefault(); setDragging(true); }}
                        onDragLeave={() => setDragging(false)}
                        onDrop={onDrop}
                    >
                        <input
                            ref={fileInputRef}
                            type="file"
                            accept=".csv,text/csv"
                            className="mi-file-input"
                            onChange={onBrowse}
                            aria-label="CSV file"
                        />

                        {file ? (
                            <>
                                <span className="mi-drop-icon">
                                    <FileText size={26} strokeWidth={1.75} />
                                </span>
                                <h2 className="mi-drop-title">{file.name}</h2>
                                <p className="mi-drop-sub">{formatBytes(file.size)} · ready to import</p>
                                <div className="mi-drop-actions">
                                    <button type="button" className="mi-btn mi-btn-secondary" onClick={clearFile}>
                                        <X size={15} />
                                        Remove
                                    </button>
                                    <button
                                        type="button"
                                        className="mi-btn mi-btn-secondary"
                                        onClick={() => fileInputRef.current?.click()}
                                    >
                                        Choose a different file
                                    </button>
                                </div>
                            </>
                        ) : (
                            <>
                                <span className="mi-drop-icon">
                                    <UploadCloud size={26} strokeWidth={1.75} />
                                </span>
                                <h2 className="mi-drop-title">Upload your CSV file</h2>
                                <p className="mi-drop-sub">Drag and drop your file here, or browse to select</p>
                                <button
                                    type="button"
                                    className="mi-btn mi-btn-primary"
                                    onClick={() => fileInputRef.current?.click()}
                                >
                                    <FileText size={15} />
                                    Browse Files
                                </button>
                                <p className="mi-drop-note">CSV only · Max file size {maxFileSizeMb}MB</p>
                            </>
                        )}
                    </div>

                    {fileError && (
                        <div className="mi-banner mi-banner-warn mi-banner-inline">
                            <AlertTriangle size={16} />
                            <span>{fileError}</span>
                        </div>
                    )}
                    {submitError && (
                        <div className="mi-banner mi-banner-warn mi-banner-inline">
                            <AlertTriangle size={16} />
                            <span>{submitError}</span>
                        </div>
                    )}

                    <div className="mi-features">
                        <div className="mi-feature">
                            <span className="mi-feature-icon"><Zap size={16} /></span>
                            <div>
                                <p className="mi-feature-title">Fast & Easy</p>
                                <p className="mi-feature-sub">Import in seconds</p>
                            </div>
                        </div>
                        <div className="mi-feature">
                            <span className="mi-feature-icon"><Lock size={16} /></span>
                            <div>
                                <p className="mi-feature-title">Secure</p>
                                <p className="mi-feature-sub">Your data is safe</p>
                            </div>
                        </div>
                        <div className="mi-feature">
                            <span className="mi-feature-icon"><CheckCircle2 size={16} /></span>
                            <div>
                                <p className="mi-feature-title">Accurate</p>
                                <p className="mi-feature-sub">Duplicates handled</p>
                            </div>
                        </div>
                    </div>
                </div>

                <div className="mi-card mi-requirements">
                    <h2 className="mi-req-title">CSV Requirements</h2>
                    <ul className="mi-req-list">
                        {REQUIRED_FIELDS.map((field) => (
                            <li key={field.name} className="mi-req-row">
                                <span className="mi-req-check"><CheckCircle2 size={15} /></span>
                                <code className="mi-req-name">{field.name}</code>
                                <span className="mi-req-hint">{field.hint}</span>
                            </li>
                        ))}
                    </ul>

                    <h3 className="mi-req-subtitle">Optional Fields</h3>
                    <ul className="mi-req-list">
                        {OPTIONAL_FIELDS.map((field) => (
                            <li key={field.name} className="mi-req-row">
                                <span className="mi-req-dot" aria-hidden="true" />
                                <code className="mi-req-name">{field.name}</code>
                                {field.hint ? <span className="mi-req-hint">{field.hint}</span> : null}
                            </li>
                        ))}
                    </ul>

                    <div className="mi-req-divider" />
                    <button type="button" className="mi-btn mi-btn-ghost mi-btn-block" onClick={() => setShowExample(true)}>
                        <Eye size={15} />
                        View Example CSV
                    </button>
                </div>
            </div>

            <div className="mi-card mi-info">
                <span className="mi-info-icon"><ListChecks size={20} /></span>
                <div>
                    <h2 className="mi-info-title">We'll handle the rest</h2>
                    <p className="mi-info-sub">
                        We'll match members by email or member number, update existing members, skip duplicates, and report any issues.
                    </p>
                </div>
            </div>

            <div className="mi-footer">
                <a href={urls.membersIndex} className="mi-btn mi-btn-secondary">Cancel</a>
                <button
                    type="button"
                    className="mi-btn mi-btn-primary"
                    disabled={!file || importing}
                    onClick={submit}
                >
                    {importing ? <Loader2 size={15} className="mi-spin" /> : <Upload size={15} />}
                    {importing
                        ? (progress?.waiting
                            ? 'Waiting for another import to finish…'
                            : progress
                                ? `Importing… ${progress.done.toLocaleString()} of ${progress.total.toLocaleString()} rows`
                                : 'Importing…')
                        : 'Import Members'}
                </button>
            </div>

            {showExample && (
                <ExampleCsvModal headers={headers} exampleRow={exampleRow} onClose={() => setShowExample(false)} />
            )}
        </div>
    );
}
