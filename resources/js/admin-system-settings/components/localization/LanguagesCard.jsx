import React from 'react';
import { Info, Pencil, Plus, Trash2 } from 'lucide-react';
import { Badge } from '../ui.jsx';

export default function LanguagesCard({ languages, onAdd, onEdit, onDelete }) {
    return (
        <section className="sys-panel" aria-labelledby="sys-loc-languages-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-loc-languages-title">Supported Languages</h2>
                    <p>Manage languages available in your platform.</p>
                </div>
                <button type="button" className="sys-button sys-button-primary" onClick={onAdd}>
                    <Plus size={14} aria-hidden="true" />
                    Add Language
                </button>
            </header>

            <div className="sys-loc-table-wrap">
                <table className="sys-loc-table">
                    <thead>
                        <tr>
                            <th scope="col">Language</th>
                            <th scope="col">Locale Code</th>
                            <th scope="col">Direction</th>
                            <th scope="col">Default</th>
                            <th scope="col">Status</th>
                            <th scope="col">Completion</th>
                            <th scope="col">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        {languages.map((language) => (
                            <tr key={language.code} className={language.active ? '' : 'is-inactive'}>
                                <td>
                                    <span className="sys-loc-lang">
                                        <span className="sys-loc-flag" aria-hidden="true">{language.flag}</span>
                                        {language.label}
                                    </span>
                                </td>
                                <td><code>{language.code}</code></td>
                                <td>{language.direction}</td>
                                <td>
                                    {language.default ? <Badge tone="blue">Default</Badge> : <span className="sys-loc-dash">–</span>}
                                </td>
                                <td>
                                    <Badge tone={language.active ? 'green' : 'neutral'}>
                                        {language.active ? 'Active' : 'Inactive'}
                                    </Badge>
                                </td>
                                <td>
                                    <span className="sys-loc-completion">
                                        <span
                                            className={`sys-loc-bar ${language.completion >= 90 ? 'is-green' : (language.completion >= 50 ? 'is-blue' : 'is-amber')}`}
                                            role="progressbar"
                                            aria-valuenow={language.completion}
                                            aria-valuemin={0}
                                            aria-valuemax={100}
                                            aria-label={`${language.label} translation completion`}
                                        >
                                            <span style={{ width: `${language.completion}%` }} />
                                        </span>
                                        {language.completion}%
                                    </span>
                                </td>
                                <td>
                                    <span className="sys-loc-actions">
                                        <button
                                            type="button"
                                            className="sys-loc-icon-button"
                                            aria-label={`Edit ${language.label}`}
                                            onClick={() => onEdit(language)}
                                        >
                                            <Pencil size={13} aria-hidden="true" />
                                        </button>
                                        <button
                                            type="button"
                                            className="sys-loc-icon-button is-danger"
                                            aria-label={`Delete ${language.label}`}
                                            onClick={() => onDelete(language)}
                                        >
                                            <Trash2 size={13} aria-hidden="true" />
                                        </button>
                                    </span>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            <p className="sys-loc-note">
                <Info size={13} aria-hidden="true" />
                Completion is measured against the English key set. 100% means every translation key exists in that language.
            </p>
        </section>
    );
}
