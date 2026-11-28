import React from 'react';

export default function AddonCategoryBadge({ addon }) {
    return (
        <span className={`adm-addons-badge tone-${addon.tone || 'blue'}`}>
            {addon.category}
        </span>
    );
}
