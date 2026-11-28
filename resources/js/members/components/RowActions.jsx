import React, { useRef, useState } from 'react';
import { CreditCard, MoreHorizontal, Pencil, Trash2, UserCheck, UserRound } from 'lucide-react';
import Popover from './Popover';

export default function RowActions({ member, onCheckIn, onDelete }) {
    const triggerRef = useRef(null);
    const [open, setOpen] = useState(false);

    const close = () => setOpen(false);
    const run = (handler) => () => {
        close();
        handler(member);
    };

    return (
        <>
            <button
                ref={triggerRef}
                type="button"
                className="mbr-row-trigger"
                aria-haspopup="menu"
                aria-expanded={open}
                aria-label={`Actions for ${member.name}`}
                onClick={() => setOpen((current) => !current)}
            >
                <MoreHorizontal size={16} aria-hidden="true" />
            </button>

            <Popover open={open} anchorRef={triggerRef} onClose={close} align="end" label={`${member.name} actions`}>
                <a role="menuitem" href={member.urls.show} onClick={close}>
                    <UserRound size={14} aria-hidden="true" />
                    View profile
                </a>
                {member.can.edit && (
                    <a role="menuitem" href={member.urls.edit} onClick={close}>
                        <Pencil size={14} aria-hidden="true" />
                        Edit member
                    </a>
                )}
                {member.urls.membership && (
                    <a role="menuitem" href={member.urls.membership} onClick={close}>
                        <CreditCard size={14} aria-hidden="true" />
                        View membership
                    </a>
                )}
                {member.can.check_in && (
                    <button type="button" role="menuitem" onClick={run(onCheckIn)}>
                        <UserCheck size={14} aria-hidden="true" />
                        Check in
                    </button>
                )}
                {member.can.delete && (
                    <button type="button" role="menuitem" className="is-danger" onClick={run(onDelete)}>
                        <Trash2 size={14} aria-hidden="true" />
                        Delete member
                    </button>
                )}
            </Popover>
        </>
    );
}
