import React from 'react';

export const fieldErrors = (errors, name) => {
    const value = errors?.[name];
    if (Array.isArray(value)) {
        return value;
    }
    return value ? [String(value)] : [];
};

export function SectionCard({ step, title, subtitle, action, children, className = '', bodyClassName = '' }) {
    return (
        <section className={`sne-card ${className}`}>
            <header className="sne-card-head">
                {step ? <span className="sne-step" aria-hidden="true">{step}</span> : null}
                <div className="sne-card-titles">
                    <h2>{title}</h2>
                    {subtitle ? <p>{subtitle}</p> : null}
                </div>
                {action ? <div className="sne-card-action">{action}</div> : null}
            </header>
            <div className={`sne-card-body ${bodyClassName}`}>{children}</div>
        </section>
    );
}

export function FieldError({ errors, name, id }) {
    const messages = fieldErrors(errors, name);
    if (messages.length === 0) {
        return null;
    }
    return <p className="sne-error" id={id} role="alert">{messages[0]}</p>;
}

/**
 * Label + control + hint/error wrapper. Pass `icon` to render a leading icon tile
 * inside the control frame (matches the mockup's icon-prefixed inputs).
 */
export function Field({ label, name, required = false, hint, errors, icon: Icon, children, className = '' }) {
    const hasError = fieldErrors(errors, name).length > 0;
    const hintId = hint ? `${name}-hint` : undefined;
    const errorId = hasError ? `${name}-error` : undefined;

    return (
        <div className={`sne-field ${hasError ? 'has-error' : ''} ${className}`}>
            <label className="sne-label" htmlFor={name}>
                {label}
                {required ? <b aria-hidden="true"> *</b> : null}
            </label>
            <div className={`sne-control ${Icon ? 'has-icon' : ''}`}>
                {Icon ? <span className="sne-control-icon" aria-hidden="true"><Icon size={15} /></span> : null}
                {typeof children === 'function' ? children({ hintId, errorId }) : children}
            </div>
            {hint && !hasError ? <p className="sne-hint" id={hintId}>{hint}</p> : null}
            <FieldError errors={errors} name={name} id={errorId} />
        </div>
    );
}

export function TextInput({ name, value, onChange, type = 'text', ...props }) {
    return (
        <input
            id={name}
            name={name}
            type={type}
            value={value ?? ''}
            onChange={(event) => onChange(name, event.target.value)}
            {...props}
        />
    );
}

export function NumberInput({ name, value, onChange, min, max, step = 1, ...props }) {
    return (
        <input
            id={name}
            name={name}
            type="number"
            inputMode="numeric"
            min={min}
            max={max}
            step={step}
            value={value ?? ''}
            onChange={(event) => onChange(name, event.target.value)}
            {...props}
        />
    );
}

export function SelectInput({ name, value, onChange, options, ...props }) {
    return (
        <select
            id={name}
            name={name}
            value={value ?? ''}
            onChange={(event) => onChange(name, event.target.value)}
            {...props}
        >
            {options.map((option) => (
                <option key={String(option.value)} value={option.value}>{option.label}</option>
            ))}
        </select>
    );
}
