import React, { useRef, useState } from 'react';
import { Building2, ChevronDown, Cloud, Network, Tag, X } from 'lucide-react';
import { Field, fieldErrors, SectionCard, TextInput } from './fields';

const SEPARATORS = /[,\n]/;

function TagsInput({ tags, onChange, errors, limits }) {
    const [draft, setDraft] = useState('');
    const inputRef = useRef(null);
    const tagErrors = fieldErrors(errors, 'tags');
    const atLimit = tags.length >= limits.tagsMax;

    const commit = (raw) => {
        const pieces = String(raw).split(SEPARATORS).map((piece) => piece.trim()).filter(Boolean);
        if (pieces.length === 0) {
            return;
        }
        const next = [...tags];
        for (const piece of pieces) {
            const value = piece.slice(0, limits.tagLength);
            if (next.length >= limits.tagsMax) {
                break;
            }
            if (!next.some((existing) => existing.toLowerCase() === value.toLowerCase())) {
                next.push(value);
            }
        }
        onChange('tags', next);
        setDraft('');
    };

    const remove = (index) => {
        onChange('tags', tags.filter((_, i) => i !== index));
        inputRef.current?.focus();
    };

    const handleKeyDown = (event) => {
        if (event.key === 'Enter' || event.key === ',') {
            event.preventDefault();
            commit(draft);
            return;
        }
        if (event.key === 'Backspace' && draft === '' && tags.length > 0) {
            event.preventDefault();
            remove(tags.length - 1);
        }
    };

    return (
        <div className={`sne-field ${tagErrors.length ? 'has-error' : ''}`}>
            <label className="sne-label" htmlFor="tags-input">Tags</label>
            <div
                className="sne-control has-icon sne-tags"
                onClick={() => inputRef.current?.focus()}
                role="presentation"
            >
                <span className="sne-control-icon" aria-hidden="true"><Tag size={15} /></span>
                <div className="sne-tags-inner">
                    {tags.map((tag, index) => (
                        <span className="sne-chip" key={`${tag}-${index}`}>
                            {tag}
                            <button
                                type="button"
                                onClick={(event) => { event.stopPropagation(); remove(index); }}
                                aria-label={`Remove tag ${tag}`}
                            >
                                <X size={11} aria-hidden="true" />
                            </button>
                        </span>
                    ))}
                    <input
                        ref={inputRef}
                        id="tags-input"
                        type="text"
                        value={draft}
                        maxLength={limits.tagLength}
                        disabled={atLimit}
                        placeholder={tags.length === 0 ? 'primary, gpu, backup' : (atLimit ? '' : 'Add tag')}
                        onChange={(event) => {
                            const value = event.target.value;
                            if (SEPARATORS.test(value)) {
                                commit(value);
                            } else {
                                setDraft(value);
                            }
                        }}
                        onKeyDown={handleKeyDown}
                        onBlur={() => draft.trim() && commit(draft)}
                        onPaste={(event) => {
                            const text = event.clipboardData?.getData('text') ?? '';
                            if (SEPARATORS.test(text)) {
                                event.preventDefault();
                                commit(`${draft}${text}`);
                            }
                        }}
                        aria-describedby="tags-hint"
                        autoComplete="off"
                    />
                </div>
            </div>
            {tagErrors.length
                ? <p className="sne-error" role="alert">{tagErrors[0]}</p>
                : <p className="sne-hint" id="tags-hint">Comma separated tags for this node. Up to {limits.tagsMax}.</p>}
        </div>
    );
}

export default function AdvancedConfigCard({ form, errors, launch, limits, onChange, open, onToggle }) {
    const hasValues = Boolean(form.data_center || form.availability_zone || form.internal_ip || form.tags.length > 0);
    const hasErrors = ['data_center', 'availability_zone', 'internal_ip', 'tags'].some((name) => fieldErrors(errors, name).length > 0);
    const dataCenterHint = launch?.vultrRegion
        ? `Physical data center location. Launched in Vultr region "${launch.vultrRegion}".`
        : 'Physical data center location.';

    return (
        <SectionCard
            step="4"
            title="Advanced Configuration (Optional)"
            subtitle="Additional configuration options for this server node"
            className={`sne-advanced ${open ? 'is-open' : ''}`}
            action={(
                <button
                    type="button"
                    className={`sne-icon-btn sne-collapse ${open ? 'is-open' : ''}`}
                    onClick={onToggle}
                    aria-expanded={open}
                    aria-controls="sne-advanced-body"
                    aria-label={open ? 'Collapse advanced configuration' : 'Expand advanced configuration'}
                >
                    {!open && (hasValues || hasErrors) ? <span className={`sne-collapse-dot ${hasErrors ? 'is-rose' : ''}`} aria-hidden="true" /> : null}
                    <ChevronDown size={16} aria-hidden="true" />
                </button>
            )}
        >
            <div id="sne-advanced-body" className="sne-advanced-grid" hidden={!open}>
                <Field label="Data Center" name="data_center" errors={errors} icon={Building2} hint={dataCenterHint}>
                    {({ hintId, errorId }) => (
                        <TextInput
                            name="data_center"
                            value={form.data_center}
                            onChange={onChange}
                            maxLength={100}
                            placeholder="DC-1"
                            autoComplete="off"
                            aria-describedby={errorId || hintId}
                        />
                    )}
                </Field>
                <Field label="Availability Zone" name="availability_zone" errors={errors} icon={Cloud} hint="Cloud availability zone.">
                    {({ hintId, errorId }) => (
                        <TextInput
                            name="availability_zone"
                            value={form.availability_zone}
                            onChange={onChange}
                            maxLength={100}
                            placeholder="eu-west-1a"
                            autoComplete="off"
                            aria-describedby={errorId || hintId}
                        />
                    )}
                </Field>
                <Field label="Internal IP Address" name="internal_ip" errors={errors} icon={Network} hint={launch?.publicIp ? `Internal/private IP address. Public IP is ${launch.publicIp}.` : 'Internal/private IP address.'}>
                    {({ hintId, errorId }) => (
                        <TextInput
                            name="internal_ip"
                            value={form.internal_ip}
                            onChange={onChange}
                            maxLength={45}
                            placeholder="10.0.1.25"
                            autoComplete="off"
                            spellCheck={false}
                            aria-describedby={errorId || hintId}
                        />
                    )}
                </Field>
                <TagsInput tags={form.tags} onChange={onChange} errors={errors} limits={limits} />
            </div>
        </SectionCard>
    );
}
