import React from 'react';
import { KeyRound, Radio, Wifi } from 'lucide-react';
import { fieldErrors, SectionCard } from '../../admin-server-node-edit/components/fields';

const hostOf = (url) => {
    try {
        return new URL(String(url).trim()).host;
    } catch {
        return null;
    }
};

export default function SetupNotesCard({ form, errors, limits, onChange }) {
    const notesLength = (form.notes || '').length;
    const notesErrors = fieldErrors(errors, 'notes');
    const host = hostOf(form.url);

    const steps = [
        {
            icon: KeyRound,
            title: 'An API token is generated',
            body: 'It is shown on the node page after saving. Put it in the node\'s .env with the NODE_ID above.',
        },
        {
            icon: Wifi,
            title: 'Connectivity is checked',
            body: host
                ? `The admin server calls ${host}/api/internal/ping. A failed check still saves the node.`
                : 'The admin server pings the URL above. A failed check still saves the node.',
        },
        {
            icon: Radio,
            title: 'The node starts reporting',
            body: 'Once its heartbeat is running, status, load and hosted gyms appear on the node page.',
        },
    ];

    return (
        <SectionCard step="3" title="Notes & Next Steps" subtitle="Optional notes and what happens after you save">
            <div className={`sne-field ${notesErrors.length ? 'has-error' : ''}`}>
                <label className="sne-label" htmlFor="notes">Notes</label>
                <div className="sne-control sne-textarea-wrap">
                    <textarea
                        id="notes"
                        name="notes"
                        rows={5}
                        value={form.notes}
                        maxLength={limits.notesMax}
                        onChange={(event) => onChange('notes', event.target.value)}
                        placeholder="Anything the team should know about this node."
                        aria-describedby="notes-count"
                    />
                    <span className="sne-textarea-count" id="notes-count">{notesLength} / {limits.notesMax}</span>
                </div>
                {notesErrors.length ? <p className="sne-error" role="alert">{notesErrors[0]}</p> : null}
            </div>

            <ol className="sne-steps">
                {steps.map((step, index) => {
                    const Icon = step.icon;
                    return (
                        <li key={step.title}>
                            <span className="sne-steps-icon" aria-hidden="true"><Icon size={15} /></span>
                            <div>
                                <p className="sne-steps-title">
                                    <span className="sne-steps-num" aria-hidden="true">{index + 1}</span>
                                    {step.title}
                                </p>
                                <p className="sne-steps-body">{step.body}</p>
                            </div>
                        </li>
                    );
                })}
            </ol>
        </SectionCard>
    );
}
