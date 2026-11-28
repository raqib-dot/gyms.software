import React, { useMemo, useRef, useState } from 'react';
import { Tag, X } from 'lucide-react';

const MAX_TAGS = 10;
const MAX_TAG_LENGTH = 30;

export default function TagsInput({ tags, suggestions, onChange }) {
    const [draft, setDraft] = useState('');
    const [focused, setFocused] = useState(false);
    const inputRef = useRef(null);

    const addTag = (raw) => {
        const tag = raw.trim().slice(0, MAX_TAG_LENGTH);
        if (tag === '' || tags.length >= MAX_TAGS) {
            return;
        }
        if (tags.some((existing) => existing.toLowerCase() === tag.toLowerCase())) {
            setDraft('');

            return;
        }
        onChange([...tags, tag]);
        setDraft('');
    };

    const removeTag = (tag) => {
        onChange(tags.filter((existing) => existing !== tag));
    };

    const onKeyDown = (event) => {
        if (event.key === 'Enter' || event.key === ',') {
            event.preventDefault();
            addTag(draft);
        } else if (event.key === 'Backspace' && draft === '' && tags.length > 0) {
            removeTag(tags[tags.length - 1]);
        }
    };

    const openSuggestions = useMemo(() => {
        if (!focused || tags.length >= MAX_TAGS) {
            return [];
        }
        const query = draft.trim().toLowerCase();

        return (suggestions ?? [])
            .filter((suggestion) => !tags.some((tag) => tag.toLowerCase() === suggestion.toLowerCase()))
            .filter((suggestion) => query === '' || suggestion.toLowerCase().includes(query))
            .slice(0, 6);
    }, [focused, draft, tags, suggestions]);

    return (
        <div
            className="cc-tags-control"
            onMouseDown={(event) => {
                if (event.target === event.currentTarget) {
                    event.preventDefault();
                    inputRef.current?.focus();
                }
            }}
        >
            <span className="cc-control-icon" aria-hidden="true">
                <Tag size={15} />
            </span>
            {tags.map((tag) => (
                <span key={tag} className="cc-tag-chip">
                    {tag}
                    <button
                        type="button"
                        className="cc-tag-remove"
                        aria-label={`Remove tag ${tag}`}
                        onClick={() => removeTag(tag)}
                    >
                        <X size={11} aria-hidden="true" />
                    </button>
                </span>
            ))}
            <input
                ref={inputRef}
                id="cc-tags"
                className="cc-tags-input"
                type="text"
                value={draft}
                placeholder={tags.length === 0 ? 'Add tags…' : ''}
                maxLength={MAX_TAG_LENGTH}
                onChange={(event) => setDraft(event.target.value)}
                onKeyDown={onKeyDown}
                onFocus={() => setFocused(true)}
                onBlur={() => {
                    // Delay so a click on a suggestion lands before the menu closes.
                    window.setTimeout(() => setFocused(false), 120);
                    addTag(draft);
                }}
            />
            {openSuggestions.length > 0 && (
                <div className="cc-tags-menu" role="listbox">
                    {openSuggestions.map((suggestion) => (
                        <button
                            key={suggestion}
                            type="button"
                            className="cc-tags-option"
                            onMouseDown={(event) => event.preventDefault()}
                            onClick={() => {
                                addTag(suggestion);
                                inputRef.current?.focus();
                            }}
                        >
                            {suggestion}
                        </button>
                    ))}
                </div>
            )}
        </div>
    );
}
