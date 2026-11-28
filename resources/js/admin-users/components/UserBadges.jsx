import React from 'react';

export function UserRoleBadge({ role, label }) {
    const tone = {
        software_admin: 'admin',
        gym_owner: 'owner',
        gym_admin: 'staff',
        gym_front_desk: 'staff',
        gym_trainer: 'staff',
        member: 'member',
    }[role] || 'member';

    return <span className={`aus-role is-${tone}`}>{label || 'Member'}</span>;
}

export function UserStatusBadge({ status, label }) {
    const tone = status === 'soft_deleted' ? 'deleted' : (status || 'inactive');

    return <span className={`aus-pill is-${tone}`}>{label || 'Inactive'}</span>;
}

export function UserAvatar({ user, small = false }) {
    if (user?.avatar_url) {
        return <img className={`aus-avatar ${small ? 'is-small' : ''}`.trim()} src={user.avatar_url} alt="" />;
    }

    return (
        <span className={`aus-avatar tone-${user?.role_tone || user?.role || 'blue'} ${small ? 'is-small' : ''}`.trim()}>
            {user?.initials || 'U'}
        </span>
    );
}
