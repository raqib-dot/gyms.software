import React, { useEffect, useRef, useState } from 'react';
import { Search, X } from 'lucide-react';

import { fetchJson } from '../services/paymentsApi';

/**
 * Records money handed over at the desk. Nothing is charged from here — the
 * cash is already in the till, this writes down whose it was.
 */
export default function CollectDialog({ routes, currencySymbol, busy, onClose, onSubmit }) {
    const [term, setTerm] = useState('');
    const [members, setMembers] = useState([]);
    const [member, setMember] = useState(null);
    const [amount, setAmount] = useState('');
    const [note, setNote] = useState('');
    const [searching, setSearching] = useState(false);

    const timerRef = useRef(null);
    const abortRef = useRef(null);

    useEffect(() => {
        if (!routes.collectable_members) {
            return undefined;
        }

        window.clearTimeout(timerRef.current);
        timerRef.current = window.setTimeout(async () => {
            abortRef.current?.abort();
            const controller = new AbortController();
            abortRef.current = controller;
            setSearching(true);

            try {
                const result = await fetchJson(routes.collectable_members, { search: term }, controller.signal);
                setMembers(result.members ?? []);
            } catch (error) {
                if (error?.name !== 'AbortError') {
                    setMembers([]);
                }
            } finally {
                setSearching(false);
            }
        }, 250);

        return () => window.clearTimeout(timerRef.current);
    }, [term, routes.collectable_members]);

    useEffect(() => () => abortRef.current?.abort(), []);

    const submit = (event) => {
        event.preventDefault();

        if (!member || amount === '') {
            return;
        }

        onSubmit({ member_id: member.id, amount, note });
    };

    return (
        <div className="pay-dialog-backdrop" role="presentation" onMouseDown={(event) => {
            if (event.target === event.currentTarget) {
                onClose();
            }
        }}>
            <div className="pay-dialog" role="dialog" aria-modal="true" aria-labelledby="pay-collect-title">
                <header className="pay-dialog-head">
                    <div>
                        <h2 id="pay-collect-title">Take a payment at the till</h2>
                        <p>This records cash handed over at reception. No card is charged.</p>
                    </div>
                    <button type="button" className="pay-icon-button" aria-label="Close" onClick={onClose}>
                        <X size={16} aria-hidden="true" />
                    </button>
                </header>

                <form className="pay-dialog-body" onSubmit={submit}>
                    <div className="pay-field">
                        <label htmlFor="pay-collect-member">Member</label>
                        {member ? (
                            <div className="pay-chosen-member">
                                <span>
                                    <strong>{member.name}</strong>
                                    {member.member_number && <span className="pay-subtle">#{member.member_number}</span>}
                                </span>
                                <button type="button" className="pay-link-button" onClick={() => setMember(null)}>
                                    Change
                                </button>
                            </div>
                        ) : (
                            <>
                                <div className="pay-search pay-search-block">
                                    <Search size={15} aria-hidden="true" />
                                    <input
                                        id="pay-collect-member"
                                        type="search"
                                        value={term}
                                        placeholder="Search by name, email or member number"
                                        onChange={(event) => setTerm(event.target.value)}
                                    />
                                </div>
                                <ul className="pay-member-results">
                                    {searching && <li className="pay-member-note">Looking…</li>}
                                    {!searching && members.length === 0 && (
                                        <li className="pay-member-note">No member matches that.</li>
                                    )}
                                    {!searching && members.map((candidate) => (
                                        <li key={candidate.id}>
                                            <button type="button" onClick={() => setMember(candidate)}>
                                                <strong>{candidate.name}</strong>
                                                <span className="pay-subtle">
                                                    {candidate.member_number ? `#${candidate.member_number}` : candidate.email}
                                                </span>
                                            </button>
                                        </li>
                                    ))}
                                </ul>
                            </>
                        )}
                    </div>

                    <div className="pay-field">
                        <label htmlFor="pay-collect-amount">Amount</label>
                        <div className="pay-amount-input">
                            <span aria-hidden="true">{currencySymbol}</span>
                            <input
                                id="pay-collect-amount"
                                type="number"
                                min="0.01"
                                step="0.01"
                                value={amount}
                                required
                                onChange={(event) => setAmount(event.target.value)}
                            />
                        </div>
                    </div>

                    <div className="pay-field">
                        <label htmlFor="pay-collect-note">Note <span className="pay-subtle">optional</span></label>
                        <input
                            id="pay-collect-note"
                            type="text"
                            maxLength={255}
                            value={note}
                            placeholder="What the payment was for"
                            onChange={(event) => setNote(event.target.value)}
                        />
                    </div>

                    <footer className="pay-dialog-foot">
                        <button type="button" className="pay-button" onClick={onClose}>Cancel</button>
                        <button
                            type="submit"
                            className="pay-button pay-button-primary"
                            disabled={busy || !member || amount === ''}
                        >
                            {busy ? 'Recording…' : 'Record payment'}
                        </button>
                    </footer>
                </form>
            </div>
        </div>
    );
}
