import React from 'react';
import { Check, Minus } from 'lucide-react';

/**
 * The grid is read straight from the role capabilities the app gates pages
 * with, so a tick here means that role can open that section today.
 */
export default function RolesTab({ matrix }) {
    return (
        <section className="stf-panel">
            <header className="stf-panel-head">
                <div>
                    <h2>What each role can open</h2>
                    <p>Roles are fixed. Change what someone can reach by moving them to a different role.</p>
                </div>
            </header>

            <div className="stf-table-scroll">
                <table className="stf-table stf-matrix">
                    <thead>
                        <tr>
                            <th scope="col">Role</th>
                            {matrix.areas.map((area) => (
                                <th key={area.key} scope="col">{area.label}</th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {matrix.roles.map((role) => (
                            <tr key={role.key}>
                                <th scope="row">
                                    <div className="stf-stack">
                                        <span className="stf-strong">{role.label}</span>
                                        <span className="stf-quiet">
                                            {role.headcount === 1 ? '1 person' : `${role.headcount} people`}
                                            {role.assignable ? '' : ' · cannot be assigned'}
                                        </span>
                                    </div>
                                </th>
                                {role.areas.map((area) => (
                                    <td key={area.key} data-granted={area.granted ? 'true' : 'false'}>
                                        {area.granted
                                            ? <Check size={16} aria-label="Yes" />
                                            : <Minus size={16} aria-label="No" />}
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </section>
    );
}
