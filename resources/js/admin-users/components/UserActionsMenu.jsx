import React, { useEffect, useRef, useState } from 'react';
import { Edit3, Eye, MoreHorizontal, RotateCcw, ShieldCheck, ShieldOff, Trash2 } from 'lucide-react';

function MenuButton({ icon: Icon, children, disabled = false, danger = false, onClick }) {
    return (
        <button type="button" className={danger ? 'is-danger' : ''} disabled={disabled} onClick={onClick}>
            <Icon size={14} aria-hidden="true" />
            <span>{children}</span>
        </button>
    );
}

export default function UserActionsMenu({ user, onEdit, onConfirm }) {
    const [open, setOpen] = useState(false);
    const menuRef = useRef(null);

    useEffect(() => {
        const close = (event) => {
            if (menuRef.current && !menuRef.current.contains(event.target)) {
                setOpen(false);
            }
        };

        document.addEventListener('mousedown', close);
        return () => document.removeEventListener('mousedown', close);
    }, []);

    const closeAnd = (task) => {
        setOpen(false);
        task?.();
    };

    return (
        <div className="aus-actions-menu" ref={menuRef}>
            {user.actions?.view ? (
                <a href={user.actions.view} className="aus-inline-action">
                    <Eye size={14} aria-hidden="true" />
                    <span>View</span>
                </a>
            ) : null}
            <button type="button" className="aus-inline-action" disabled={!user.can_edit} onClick={onEdit}>
                <Edit3 size={14} aria-hidden="true" />
                <span>Edit</span>
            </button>
            <button type="button" className="aus-more-button" aria-expanded={open} aria-label={`More actions for ${user.name}`} onClick={() => setOpen((current) => !current)}>
                <MoreHorizontal size={17} aria-hidden="true" />
            </button>

            {open ? (
                <div className="aus-menu" role="menu">
                    {user.actions?.view ? (
                        <a href={user.actions.view} role="menuitem">
                            <Eye size={14} aria-hidden="true" />
                            <span>View profile</span>
                        </a>
                    ) : null}
                    <MenuButton icon={Edit3} disabled={!user.can_edit} onClick={() => closeAnd(onEdit)}>Edit user</MenuButton>
                    {user.status === 'inactive' ? (
                        <MenuButton icon={ShieldCheck} disabled={!user.can_edit} onClick={() => closeAnd(() => onConfirm('activate', user))}>Activate</MenuButton>
                    ) : (
                        <MenuButton icon={ShieldOff} disabled={!user.can_edit || user.is_self || user.status === 'soft_deleted'} onClick={() => closeAnd(() => onConfirm('suspend', user))}>Suspend</MenuButton>
                    )}
                    <MenuButton icon={RotateCcw} disabled={!user.can_restore} onClick={() => closeAnd(() => onConfirm('restore', user))}>Restore</MenuButton>
                    <MenuButton icon={Trash2} danger disabled={!user.can_soft_delete} onClick={() => closeAnd(() => onConfirm('soft_delete', user))}>Soft delete</MenuButton>
                </div>
            ) : null}
        </div>
    );
}
