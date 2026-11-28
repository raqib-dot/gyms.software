import React from 'react';
import { ArrowRight, Bell, Building2, CreditCard, Globe, Lock, Plug, Users } from 'lucide-react';

const ICONS = {
    building: Building2,
    card: CreditCard,
    bell: Bell,
    plug: Plug,
    users: Users,
    globe: Globe,
};

export default function ShortcutCards({ shortcuts = [] }) {
    return (
        <div className="sov-shortcuts">
            {shortcuts.map((card) => {
                const Icon = ICONS[card.icon] ?? Building2;
                const body = (
                    <>
                        <span className={`sov-shortcut-icon is-${card.key}`}>
                            <Icon size={20} aria-hidden="true" />
                        </span>
                        <h3>{card.title}</h3>
                        <p>{card.text}</p>
                        <span className="sov-shortcut-link">
                            {card.locked ? (
                                <>
                                    <Lock size={13} aria-hidden="true" /> Needs a plan
                                </>
                            ) : (
                                <>
                                    Open <ArrowRight size={14} aria-hidden="true" />
                                </>
                            )}
                        </span>
                    </>
                );

                if (card.locked) {
                    return (
                        <div key={card.key} className="sov-shortcut is-locked" title="Pick a plan in billing to open this.">
                            {body}
                        </div>
                    );
                }

                return (
                    <a key={card.key} className="sov-shortcut" href={card.href}>
                        {body}
                    </a>
                );
            })}
        </div>
    );
}
