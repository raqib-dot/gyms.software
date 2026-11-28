import React, { useRef, useState } from 'react';
import {
    Bell,
    Copy,
    Ellipsis,
    Eye,
    Gift,
    Mail,
    Megaphone,
    Pencil,
    Send,
    Trash2,
    Zap,
} from 'lucide-react';

import Popover from './Popover';

const CATEGORY_ICONS = {
    welcome: Mail,
    membership: Gift,
    announcement: Megaphone,
    automation: Zap,
    custom: Bell,
};

function RowActions({ template, canManage, busy, onDuplicate, onDelete }) {
    const anchorRef = useRef(null);
    const [open, setOpen] = useState(false);

    return (
        <div className="tpl-row-actions">
            <a
                className="tpl-icon-button"
                href={template.urls.preview}
                target="_blank"
                rel="noreferrer"
                aria-label={`Preview ${template.name}`}
                title="Preview"
            >
                <Eye size={16} aria-hidden="true" />
            </a>
            <a
                className="tpl-icon-button"
                href={template.urls.edit}
                aria-label={`Edit ${template.name}`}
                title="Edit"
            >
                <Pencil size={16} aria-hidden="true" />
            </a>

            <button
                ref={anchorRef}
                type="button"
                className="tpl-icon-button"
                disabled={busy}
                aria-haspopup="menu"
                aria-expanded={open}
                aria-label={`More for ${template.name}`}
                onClick={() => setOpen((current) => !current)}
            >
                <Ellipsis size={16} aria-hidden="true" />
            </button>

            <Popover
                open={open}
                anchorRef={anchorRef}
                align="end"
                label={`Actions for ${template.name}`}
                className="tpl-popover-list"
                onClose={() => setOpen(false)}
            >
                <a role="menuitem" href={template.urls.edit}>
                    <Pencil size={14} aria-hidden="true" />
                    Edit design
                </a>
                <a role="menuitem" href={template.urls.preview} target="_blank" rel="noreferrer">
                    <Eye size={14} aria-hidden="true" />
                    Preview in new tab
                </a>
                <a role="menuitem" href={template.urls.campaign}>
                    <Send size={14} aria-hidden="true" />
                    Start a campaign from this
                </a>
                {canManage && (
                    <button
                        type="button"
                        role="menuitem"
                        onClick={() => {
                            setOpen(false);
                            onDuplicate(template);
                        }}
                    >
                        <Copy size={14} aria-hidden="true" />
                        Duplicate
                    </button>
                )}
                {canManage && template.can_delete && (
                    <button
                        type="button"
                        role="menuitem"
                        className="is-danger"
                        onClick={() => {
                            setOpen(false);
                            onDelete(template);
                        }}
                    >
                        <Trash2 size={14} aria-hidden="true" />
                        Delete
                    </button>
                )}
            </Popover>
        </div>
    );
}

export default function TemplatesTable({ templates = [], canManage, busyId, onDuplicate, onDelete }) {
    return (
        <div className="tpl-table-wrap">
            <table className="tpl-table">
                <thead>
                    <tr>
                        <th scope="col">Template</th>
                        <th scope="col">Category</th>
                        <th scope="col">Type</th>
                        <th scope="col">Last updated</th>
                        <th scope="col">Usage</th>
                        <th scope="col">Status</th>
                        <th scope="col"><span className="tpl-sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    {templates.map((template) => {
                        const Icon = CATEGORY_ICONS[template.category.key] ?? Mail;

                        return (
                            <tr key={template.uuid}>
                                <td>
                                    <div className="tpl-name-cell">
                                        <span
                                            className="tpl-name-mark"
                                            data-category={template.category.key}
                                            aria-hidden="true"
                                        >
                                            <Icon size={16} />
                                        </span>
                                        <span className="tpl-name-text">
                                            <a className="tpl-name" href={template.urls.edit}>{template.name}</a>
                                            <span className="tpl-subtle">{template.subject}</span>
                                        </span>
                                    </div>
                                </td>
                                <td>
                                    <span className="tpl-tag" data-category={template.category.key}>
                                        {template.category.label}
                                    </span>
                                </td>
                                <td>
                                    <span className="tpl-tag" data-type={template.type.key}>
                                        {template.type.label}
                                    </span>
                                </td>
                                <td>
                                    <span className="tpl-date">{template.updated.date ?? '—'}</span>
                                    <span className="tpl-subtle">
                                        {template.updated.by
                                            ? `by ${template.updated.by}`
                                            : template.updated.relative}
                                    </span>
                                </td>
                                <td>
                                    <span className="tpl-usage-value">{template.usage.value}</span>
                                    <span className="tpl-subtle">
                                        {template.usage.note
                                            ? `${template.usage.unit} · ${template.usage.note}`
                                            : template.usage.unit}
                                    </span>
                                </td>
                                <td>
                                    <span className="tpl-status" data-tone={template.status.tone}>
                                        {template.status.label}
                                    </span>
                                </td>
                                <td className="tpl-actions-cell">
                                    <RowActions
                                        template={template}
                                        canManage={canManage}
                                        busy={busyId === template.uuid}
                                        onDuplicate={onDuplicate}
                                        onDelete={onDelete}
                                    />
                                </td>
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </div>
    );
}
