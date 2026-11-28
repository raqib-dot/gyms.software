import React from 'react';
import { SectionCard } from './bits';

export default function RefundEntriesCard({ entries }) {
    return (
        <SectionCard number={8} title="Refund Ledger Entries">
            <div className="ps-entries">
                {entries.map((entry) => (
                    <div className="ps-entry" key={entry.id}>
                        <a className="ps-inline-link" href={entry.url}>{entry.reference}</a>
                        <span className="ps-entry-amount">{entry.amount}</span>
                        <span className="ps-entry-reason">{entry.reason ?? '—'}</span>
                        <span className="ps-entry-when">{entry.processed ?? '—'}</span>
                    </div>
                ))}
            </div>
        </SectionCard>
    );
}
