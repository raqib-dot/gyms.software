import React from 'react';
import { Card, Toggle } from './ui.jsx';

export default function OperatingHoursCard({
    hours = {},
    days = [],
    times = [],
    open24Hours,
    disabled,
    onChangeDay,
    onChangeOpen24Hours,
}) {
    const timeOptions = times.map((time) => (
        <option key={time} value={time}>{time}</option>
    ));

    return (
        <Card
            id="gs-hours"
            title="Operating hours"
            description="When your gym is open to members."
        >
            <div className="gs-hours">
                {days.map((day) => {
                    const entry = hours[day.value] ?? { open: '06:00', close: '22:00', closed: false };
                    const isOpen = !entry.closed;
                    const rowDisabled = disabled || open24Hours || entry.closed;

                    return (
                        <div className="gs-hour-row" key={day.value} data-closed={entry.closed ? 'true' : 'false'}>
                            <span className="gs-hour-day">{day.label}</span>

                            <select
                                className="gs-select"
                                aria-label={`${day.label} opening time`}
                                value={entry.open}
                                disabled={rowDisabled}
                                onChange={(event) => onChangeDay(day.value, 'open', event.target.value)}
                            >
                                {timeOptions}
                            </select>

                            <span className="gs-hour-dash" aria-hidden="true">–</span>

                            <select
                                className="gs-select"
                                aria-label={`${day.label} closing time`}
                                value={entry.close}
                                disabled={rowDisabled}
                                onChange={(event) => onChangeDay(day.value, 'close', event.target.value)}
                            >
                                {timeOptions}
                            </select>

                            <Toggle
                                checked={isOpen}
                                disabled={disabled || open24Hours}
                                label={`${day.label} — open`}
                                onChange={(next) => onChangeDay(day.value, 'closed', !next)}
                            />
                        </div>
                    );
                })}
            </div>

            <label className="gs-24h">
                <input
                    type="checkbox"
                    checked={open24Hours}
                    disabled={disabled}
                    onChange={(event) => onChangeOpen24Hours(event.target.checked)}
                />
                <span className="gs-24h-copy">
                    <strong>The gym is open 24 hours</strong>
                    <span>Tick this and the hours above are ignored.</span>
                </span>
            </label>
        </Card>
    );
}
