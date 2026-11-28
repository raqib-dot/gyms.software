import React from 'react';

import { Avatar, Rating, Specialties, StatusPill } from './TrainerBits';

export default function TrainerTable({ trainers = [], onOpen }) {
    return (
        <div className="trn-table-scroll">
            <table className="trn-table">
                <thead>
                    <tr>
                        <th scope="col">Trainer</th>
                        <th scope="col">Specialties</th>
                        <th scope="col" className="trn-num">Upcoming</th>
                        <th scope="col" className="trn-num">This week</th>
                        <th scope="col" className="trn-num">Members</th>
                        <th scope="col" className="trn-num">Occupancy</th>
                        <th scope="col" className="trn-num">Rating</th>
                        <th scope="col">Next session</th>
                        <th scope="col">Status</th>
                    </tr>
                </thead>
                <tbody>
                    {trainers.map((trainer) => (
                        <tr key={trainer.id}>
                            <th scope="row">
                                <span className="trn-cell-who">
                                    <Avatar trainer={trainer} size={32} />
                                    <span>
                                        <button type="button" className="trn-cell-name" onClick={() => onOpen(trainer)}>
                                            {trainer.name}
                                        </button>
                                        <span className="trn-cell-sub">{trainer.email ?? 'No email address'}</span>
                                    </span>
                                </span>
                            </th>
                            <td><Specialties items={trainer.specialties} limit={2} /></td>
                            <td className="trn-num">{trainer.stats.upcoming}</td>
                            <td className="trn-num">{trainer.stats.this_week}</td>
                            <td className="trn-num">{trainer.stats.members}</td>
                            <td className="trn-num">
                                {trainer.stats.occupancy === null ? '—' : `${trainer.stats.occupancy}%`}
                            </td>
                            <td className="trn-num"><Rating rating={trainer.rating} showCount /></td>
                            <td>
                                {trainer.next
                                    ? <span>{trainer.next.name} · {trainer.next.when}</span>
                                    : <span className="trn-faint">Nothing booked in</span>}
                            </td>
                            <td><StatusPill status={trainer.status} /></td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
