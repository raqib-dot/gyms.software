import React from 'react';
import { Boxes, ChevronDown, GitBranch, UserSquare2 } from 'lucide-react';
import { Field, fieldErrors, SectionCard, TextInput } from '../../admin-server-node-edit/components/fields';
import { HARDWARE_MAX } from '../form';

const FIELDS = ['repo_owner', 'repo_name', 'repo_branch', 'hardware_requirements'];

export default function OptionsCard({ form, errors, repoDefaults, onChange, open, onToggle }) {
    const hasValues = Boolean(form.repo_owner || form.repo_name || form.repo_branch || form.hardware_required || form.hardware_requirements);
    const hasErrors = FIELDS.some((name) => fieldErrors(errors, name).length > 0);
    const hardwareErrors = fieldErrors(errors, 'hardware_requirements');
    const defaultsLabel = `${repoDefaults.owner || 'owner'}/${repoDefaults.name || 'repo'}@${repoDefaults.branch || 'main'}`;

    return (
        <SectionCard
            step="4"
            title="Repository & Hardware (Optional)"
            subtitle={`Override the deploy source (defaults to ${defaultsLabel}) and flag hardware to set up after launch`}
            className={`sne-advanced ${open ? 'is-open' : ''}`}
            action={(
                <button
                    type="button"
                    className={`sne-icon-btn sne-collapse ${open ? 'is-open' : ''}`}
                    onClick={onToggle}
                    aria-expanded={open}
                    aria-controls="sne-launch-options-body"
                    aria-label={open ? 'Collapse options' : 'Expand options'}
                >
                    {!open && (hasValues || hasErrors) ? <span className={`sne-collapse-dot ${hasErrors ? 'is-rose' : ''}`} aria-hidden="true" /> : null}
                    <ChevronDown size={16} aria-hidden="true" />
                </button>
            )}
        >
            <div id="sne-launch-options-body" className="sne-launch-options" hidden={!open}>
                <div className="sne-launch-repo">
                    <Field label="Repo Owner" name="repo_owner" errors={errors} icon={UserSquare2} hint="GitHub user or organisation.">
                        {({ hintId, errorId }) => (
                            <TextInput name="repo_owner" value={form.repo_owner} onChange={onChange} maxLength={255} placeholder={repoDefaults.owner || 'your-org'} autoComplete="off" spellCheck={false} aria-describedby={errorId || hintId} />
                        )}
                    </Field>
                    <Field label="Repo Name" name="repo_name" errors={errors} icon={Boxes} hint="Repository to deploy.">
                        {({ hintId, errorId }) => (
                            <TextInput name="repo_name" value={form.repo_name} onChange={onChange} maxLength={255} placeholder={repoDefaults.name || 'gym-software'} autoComplete="off" spellCheck={false} aria-describedby={errorId || hintId} />
                        )}
                    </Field>
                    <Field label="Branch" name="repo_branch" errors={errors} icon={GitBranch} hint="Branch checked out on the node.">
                        {({ hintId, errorId }) => (
                            <TextInput name="repo_branch" value={form.repo_branch} onChange={onChange} maxLength={255} placeholder={repoDefaults.branch || 'main'} autoComplete="off" spellCheck={false} aria-describedby={errorId || hintId} />
                        )}
                    </Field>
                </div>

                <div className="sne-launch-hardware">
                    <label className="sne-check">
                        <input
                            type="checkbox"
                            name="hardware_required"
                            checked={Boolean(form.hardware_required)}
                            onChange={(event) => onChange('hardware_required', event.target.checked)}
                        />
                        <span className="sne-check-copy">
                            <span className="sne-check-title">Hardware follow-up required</span>
                            <span className="sne-check-hint">Creates a follow-up task when the launch finishes, e.g. for readers or door relays.</span>
                        </span>
                    </label>

                    <div className={`sne-field ${hardwareErrors.length ? 'has-error' : ''}`}>
                        <label className="sne-label" htmlFor="hardware_requirements">Hardware details</label>
                        <div className="sne-control sne-textarea-wrap">
                            <textarea
                                id="hardware_requirements"
                                name="hardware_requirements"
                                rows={3}
                                maxLength={HARDWARE_MAX}
                                value={form.hardware_requirements}
                                onChange={(event) => onChange('hardware_requirements', event.target.value)}
                                placeholder="e.g. Fingerprint reader, door relay, RFID terminal"
                                aria-describedby="hardware-count"
                            />
                            <span className="sne-textarea-count" id="hardware-count">{form.hardware_requirements.length} / {HARDWARE_MAX}</span>
                        </div>
                        {hardwareErrors.length ? <p className="sne-error" role="alert">{hardwareErrors[0]}</p> : null}
                    </div>
                </div>
            </div>
        </SectionCard>
    );
}
