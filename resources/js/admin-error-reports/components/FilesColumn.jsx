import React, { useState } from 'react';
import { FileText } from 'lucide-react';
import { formatBytes, formatFileTime } from '../formatters';

const VISIBLE_FILES = 10;

export default function FilesColumn({ files, filesError, nodeName, selectedFile, onSelect }) {
    const [expanded, setExpanded] = useState(false);

    const shown = expanded ? files : files.slice(0, VISIBLE_FILES);
    const hiddenCount = files.length - shown.length;

    return (
        <aside className="aer-col aer-col-files">
            <div className="aer-col-head">Log Files{nodeName ? ` — ${nodeName}` : ''}</div>
            <div className="aer-col-body">
                {filesError && <p className="aer-col-error">{filesError}</p>}
                {!filesError && files.length === 0 && <p className="aer-col-empty">No log files found.</p>}

                {shown.map((file) => {
                    const meta = [formatFileTime(file.mtime), file.size != null ? formatBytes(file.size) : '']
                        .filter(Boolean)
                        .join(' • ');

                    return (
                        <button
                            key={file.name}
                            type="button"
                            className={`aer-file-row${file.name === selectedFile ? ' is-selected' : ''}`}
                            onClick={() => onSelect(file.name)}
                        >
                            <FileText size={14} aria-hidden="true" />
                            <span className="aer-file-info">
                                <span className="aer-file-name">{file.name}</span>
                                {meta && <span className="aer-file-meta">{meta}</span>}
                            </span>
                        </button>
                    );
                })}

                {hiddenCount > 0 && (
                    <button type="button" className="aer-col-more" onClick={() => setExpanded(true)}>
                        + {hiddenCount} more log file{hiddenCount === 1 ? '' : 's'}
                    </button>
                )}
                {expanded && files.length > VISIBLE_FILES && (
                    <button type="button" className="aer-col-more" onClick={() => setExpanded(false)}>
                        Show fewer files
                    </button>
                )}
            </div>
        </aside>
    );
}
