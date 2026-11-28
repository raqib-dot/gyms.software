import React, { useState } from 'react';

export default function Avatar({ photoUrl, initials, size = 32, alt = '' }) {
    const [failed, setFailed] = useState(false);
    const style = { width: `${size}px`, height: `${size}px` };

    if (photoUrl && !failed) {
        return (
            <img
                className="act-avatar"
                style={style}
                src={photoUrl}
                alt={alt}
                loading="lazy"
                onError={() => setFailed(true)}
            />
        );
    }

    return (
        <span className="act-avatar act-avatar-initials" style={style} aria-hidden="true">
            {initials || '?'}
        </span>
    );
}
