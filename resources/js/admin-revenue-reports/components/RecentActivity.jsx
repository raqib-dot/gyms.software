import React, { useState } from 'react';
import { CreditCard, ShoppingBag, Wallet } from 'lucide-react';
import Modal from './Modal';
import { formatActivityTime, formatMoney } from '../formatters';

const VISIBLE_COUNT = 4;

const typeIcons = {
    membership: { icon: CreditCard, tone: 'green' },
    shop: { icon: ShoppingBag, tone: 'blue' },
    other: { icon: Wallet, tone: 'violet' },
};

function ActivityRow({ item, currency }) {
    const { icon: Icon, tone } = typeIcons[item.type] ?? typeIcons.other;

    return (
        <li className="arr-activity-row">
            <span className={`arr-activity-icon tone-${tone}`}>
                <Icon size={15} aria-hidden="true" />
            </span>
            <div className="arr-activity-text">
                <p className="arr-activity-title">Payment received from {item.gym}</p>
                <p className="arr-activity-sub">{item.description}</p>
            </div>
            <div className="arr-activity-right">
                <p className="arr-activity-amount">{formatMoney(item.amount, currency)}</p>
                <p className="arr-activity-time">{formatActivityTime(item.time)}</p>
            </div>
        </li>
    );
}

export default function RecentActivity({ items, currency }) {
    const [expanded, setExpanded] = useState(false);

    return (
        <section className="arr-card arr-panel arr-activity-panel">
            <div className="arr-panel-head">
                <div>
                    <h2>Recent Revenue Activity</h2>
                    <p>Latest payments across all gyms</p>
                </div>
                <div className="arr-panel-actions">
                    {items.length > VISIBLE_COUNT && (
                        <button type="button" className="arr-ghost-btn" onClick={() => setExpanded(true)}>
                            View All Activity
                        </button>
                    )}
                </div>
            </div>
            {items.length === 0 ? (
                <p className="arr-empty">No payments recorded yet.</p>
            ) : (
                <ul className="arr-activity-list">
                    {items.slice(0, VISIBLE_COUNT).map((item) => (
                        <ActivityRow key={item.id} item={item} currency={currency} />
                    ))}
                </ul>
            )}
            {expanded && (
                <Modal title="Recent Revenue Activity" subtitle={`Latest ${items.length} payments across all gyms`} onClose={() => setExpanded(false)}>
                    <ul className="arr-activity-list arr-activity-list-modal">
                        {items.map((item) => (
                            <ActivityRow key={item.id} item={item} currency={currency} />
                        ))}
                    </ul>
                </Modal>
            )}
        </section>
    );
}
