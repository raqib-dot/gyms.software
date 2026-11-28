import React from 'react';
import { Check } from 'lucide-react';

/**
 * The five-step progress strip. Steps are anchors into the single-page form:
 * clicking one scrolls to its section, and the active step follows scrolling.
 */
export default function Stepper({ steps, activeKey, onSelect }) {
    return (
        <nav className="mc-stepper mc-card" aria-label="Form sections">
            {steps.map((step, index) => {
                const isActive = step.key === activeKey;
                const state = isActive ? 'active' : (step.done ? 'done' : 'idle');

                return (
                    <button
                        key={step.key}
                        type="button"
                        className={`mc-step is-${state}`}
                        aria-current={isActive ? 'step' : undefined}
                        onClick={() => onSelect(step.key)}
                    >
                        <span className="mc-step-badge" aria-hidden="true">
                            {step.done && !isActive ? <Check size={13} /> : index + 1}
                        </span>
                        <span className="mc-step-copy">
                            <span className="mc-step-title">{step.title}</span>
                            <span className="mc-step-sub">{step.sub}</span>
                        </span>
                    </button>
                );
            })}
        </nav>
    );
}
