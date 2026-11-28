import React, { useEffect, useRef, useState } from 'react';
import { ArrowLeftRight, ChevronDown, Download, Mail, MessageSquare, Trash2 } from 'lucide-react';
import Popover from './Popover';

function SelectAllBox({ pageCount, selectedCount, onToggleAll }) {
    const ref = useRef(null);
    const allSelected = pageCount > 0 && selectedCount >= pageCount;

    useEffect(() => {
        if (ref.current) {
            ref.current.indeterminate = selectedCount > 0 && !allSelected;
        }
    }, [selectedCount, allSelected]);

    return (
        <input
            ref={ref}
            type="checkbox"
            className="mbr-checkbox"
            checked={allSelected}
            disabled={pageCount === 0}
            aria-label="Select all members on this page"
            onChange={(event) => onToggleAll(event.target.checked)}
        />
    );
}

export default function TableToolbar({
    pageCount,
    selectedCount,
    permissions,
    busyAction,
    sort,
    sortOptions,
    onToggleAll,
    onSort,
    onEmail,
    onMessage,
    onChangePlan,
    onExportSelected,
    onDelete,
}) {
    const moreRef = useRef(null);
    const sortRef = useRef(null);
    const [moreOpen, setMoreOpen] = useState(false);
    const [sortOpen, setSortOpen] = useState(false);
    const none = selectedCount === 0;
    const sortLabel = sortOptions.find((option) => option.value === sort)?.label ?? 'Recently active';

    const run = (handler) => () => {
        setMoreOpen(false);
        handler();
    };

    return (
        <div className="mbr-toolbar">
            <div className="mbr-toolbar-select">
                <SelectAllBox pageCount={pageCount} selectedCount={selectedCount} onToggleAll={onToggleAll} />
                <span className="mbr-toolbar-count">
                    {none ? 'Select members' : `${selectedCount.toLocaleString()} selected`}
                </span>
            </div>

            <div className="mbr-toolbar-actions">
                <button
                    type="button"
                    className="mbr-button mbr-button-quiet"
                    disabled={none || !permissions.bulk_email || busyAction === 'email'}
                    onClick={onEmail}
                >
                    <Mail size={15} aria-hidden="true" />
                    Email
                </button>
                <button
                    type="button"
                    className="mbr-button mbr-button-quiet"
                    disabled={none || !permissions.bulk_sms || busyAction === 'sms'}
                    title={permissions.bulk_sms ? undefined : 'This gym has no SMS number set up'}
                    onClick={onMessage}
                >
                    <MessageSquare size={15} aria-hidden="true" />
                    Message
                </button>
                <button
                    type="button"
                    className="mbr-button mbr-button-quiet"
                    disabled={none || !permissions.bulk_change_plan || busyAction === 'change_plan'}
                    onClick={onChangePlan}
                >
                    <ArrowLeftRight size={15} aria-hidden="true" />
                    Change plan
                </button>
                <button
                    ref={moreRef}
                    type="button"
                    className="mbr-button mbr-button-quiet"
                    aria-haspopup="menu"
                    aria-expanded={moreOpen}
                    disabled={none}
                    onClick={() => setMoreOpen((current) => !current)}
                >
                    More
                    <ChevronDown size={14} aria-hidden="true" />
                </button>

                <Popover open={moreOpen} anchorRef={moreRef} onClose={() => setMoreOpen(false)} label="More actions">
                    {permissions.export && (
                        <button type="button" role="menuitem" onClick={run(onExportSelected)}>
                            <Download size={14} aria-hidden="true" />
                            Export selected
                        </button>
                    )}
                    <button
                        type="button"
                        role="menuitem"
                        className="is-danger"
                        disabled={!permissions.bulk_delete}
                        onClick={run(onDelete)}
                    >
                        <Trash2 size={14} aria-hidden="true" />
                        Delete selected
                    </button>
                </Popover>
            </div>

            <div className="mbr-toolbar-sort">
                <span>Sort by</span>
                <button
                    ref={sortRef}
                    type="button"
                    className="mbr-sort-control"
                    aria-haspopup="menu"
                    aria-expanded={sortOpen}
                    onClick={() => setSortOpen((current) => !current)}
                >
                    {sortLabel}
                    <ChevronDown size={15} aria-hidden="true" />
                </button>

                <Popover
                    open={sortOpen}
                    anchorRef={sortRef}
                    onClose={() => setSortOpen(false)}
                    align="end"
                    label="Sort members"
                    className="mbr-popover-list"
                >
                    {sortOptions.map((option) => (
                        <button
                            key={option.value}
                            type="button"
                            role="menuitemradio"
                            aria-checked={option.value === sort}
                            className={option.value === sort ? 'is-selected' : ''}
                            onClick={() => {
                                setSortOpen(false);
                                onSort(option.value);
                            }}
                        >
                            {option.label}
                        </button>
                    ))}
                </Popover>
            </div>
        </div>
    );
}
