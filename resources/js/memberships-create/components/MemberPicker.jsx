import React, { useEffect, useMemo, useRef, useState } from 'react';
import { ChevronDown, X } from 'lucide-react';

const initialsOf = (name) => name
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((part) => part[0].toUpperCase())
    .join('');

/**
 * Searchable member dropdown. The eligible members (no active membership)
 * arrive in the page payload, so filtering happens client-side.
 */
export default function MemberPicker({ members, selectedId, onSelect, error }) {
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const wrapRef = useRef(null);
    const inputRef = useRef(null);

    const selected = useMemo(
        () => members.find((member) => String(member.id) === String(selectedId)) ?? null,
        [members, selectedId],
    );

    const matches = useMemo(() => {
        const needle = query.trim().toLowerCase();
        if (needle === '') {
            return members;
        }

        return members.filter((member) => (
            member.name.toLowerCase().includes(needle)
            || member.email.toLowerCase().includes(needle)
            || member.phone.toLowerCase().includes(needle)
        ));
    }, [members, query]);

    useEffect(() => {
        const onClickAway = (event) => {
            if (wrapRef.current && !wrapRef.current.contains(event.target)) {
                setOpen(false);
            }
        };
        document.addEventListener('mousedown', onClickAway);

        return () => document.removeEventListener('mousedown', onClickAway);
    }, []);

    const pick = (member) => {
        onSelect(String(member.id));
        setQuery('');
        setOpen(false);
    };

    return (
        <div className="msc-member-picker" ref={wrapRef}>
            <div className={`msc-combo${error ? ' has-error' : ''}`}>
                <input
                    ref={inputRef}
                    type="text"
                    className="msc-combo-input"
                    role="combobox"
                    aria-expanded={open}
                    aria-label="Search and select a member"
                    placeholder={selected ? selected.name : 'Search and select a member...'}
                    value={query}
                    onFocus={() => setOpen(true)}
                    onChange={(event) => {
                        setQuery(event.target.value);
                        setOpen(true);
                    }}
                    onKeyDown={(event) => {
                        if (event.key === 'Enter') {
                            event.preventDefault();
                            if (matches.length > 0) {
                                pick(matches[0]);
                            }
                        }
                        if (event.key === 'Escape') {
                            setOpen(false);
                        }
                    }}
                />
                {selected ? (
                    <button
                        type="button"
                        className="msc-combo-clear"
                        aria-label="Clear selected member"
                        onClick={() => {
                            onSelect('');
                            setQuery('');
                            inputRef.current?.focus();
                        }}
                    >
                        <X size={14} />
                    </button>
                ) : (
                    <ChevronDown size={15} className="msc-combo-caret" aria-hidden="true" />
                )}
            </div>

            {open && (
                <ul className="msc-combo-list" role="listbox">
                    {matches.length === 0 && (
                        <li className="msc-combo-empty">
                            {members.length === 0
                                ? 'No members without an active membership.'
                                : 'No members match that search.'}
                        </li>
                    )}
                    {matches.map((member) => (
                        <li key={member.id}>
                            <button
                                type="button"
                                role="option"
                                aria-selected={String(member.id) === String(selectedId)}
                                className={`msc-combo-option${String(member.id) === String(selectedId) ? ' is-selected' : ''}`}
                                onClick={() => pick(member)}
                            >
                                <span className="msc-avatar msc-avatar-sm" aria-hidden="true">
                                    {member.photoUrl
                                        ? <img src={member.photoUrl} alt="" />
                                        : initialsOf(member.name)}
                                </span>
                                <span className="msc-combo-option-text">
                                    <span className="msc-combo-option-name">{member.name}</span>
                                    <span className="msc-combo-option-email">{member.email}</span>
                                </span>
                            </button>
                        </li>
                    ))}
                </ul>
            )}

            {selected && (
                <div className="msc-member-card">
                    <span className="msc-avatar" aria-hidden="true">
                        {selected.photoUrl
                            ? <img src={selected.photoUrl} alt="" />
                            : initialsOf(selected.name)}
                    </span>
                    <div className="msc-member-card-text">
                        <p className="msc-member-card-name">{selected.name}</p>
                        <p className="msc-member-card-line">{selected.email}</p>
                        {selected.phone !== '' && <p className="msc-member-card-line">{selected.phone}</p>}
                    </div>
                </div>
            )}
        </div>
    );
}
