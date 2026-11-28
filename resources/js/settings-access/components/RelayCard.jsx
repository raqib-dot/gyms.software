import React from 'react';
import { DoorOpen } from 'lucide-react';
import { Badge, Card, Field, NumberInput, Select, Status, TextInput } from './ui.jsx';

/**
 * The Turnstile Relay Controller. What is saved here is what the unlock
 * command sends when a member is let through after a PIN or fingerprint
 * check-in.
 */
export default function RelayCard({ relay, form, errors, disabled, onChange }) {
    const gateway = relay.gateway;
    const usesGateway = form.relay_driver === 'mqtt_gateway';
    const error = (field) => errors[`relay.${field}`];

    return (
        <Card
            id="ga-relay"
            title={(
                <span className="ga-card-title">
                    <DoorOpen size={17} aria-hidden="true" />
                    Turnstile Relay Controller
                </span>
            )}
            description="The local relay that opens the turnstile after a PIN or fingerprint check-in."
            action={(
                <div className="ga-card-tools">
                    <Badge tone="blue">Dry-contact relay</Badge>
                    <Status tone={gateway.status.tone} label={`${gateway.driverLabel} · ${gateway.status.label}`} />
                </div>
            )}
        >
            <p className="ga-card-line">{gateway.message}</p>

            <div className="ga-grid">
                <Field label="Turnstile name" htmlFor="ga-relay-name" error={error('name')}>
                    <TextInput
                        id="ga-relay-name"
                        value={form.name}
                        onChange={(value) => onChange('name', value)}
                        disabled={disabled}
                        error={error('name')}
                        maxLength={120}
                    />
                </Field>

                <Field label="Where it is" htmlFor="ga-relay-location" error={error('location')}>
                    <TextInput
                        id="ga-relay-location"
                        value={form.location}
                        onChange={(value) => onChange('location', value)}
                        disabled={disabled}
                        error={error('location')}
                        maxLength={120}
                        placeholder="Reception"
                    />
                </Field>

                <Field
                    label="How the door is opened"
                    htmlFor="ga-relay-driver"
                    hint={usesGateway
                        ? 'A relay service on your network passes the command to the hardware.'
                        : 'The server talks to the controller over HTTP on your network.'}
                    error={error('relay_driver')}
                >
                    <Select
                        id="ga-relay-driver"
                        value={form.relay_driver}
                        onChange={(value) => onChange('relay_driver', value)}
                        options={relay.options.drivers}
                        disabled={disabled}
                        error={error('relay_driver')}
                    />
                </Field>

                <Field
                    label="Gateway address"
                    htmlFor="ga-relay-url"
                    hint="Only addresses this server is allowed to reach are accepted."
                    error={error('relay_gateway_url')}
                >
                    <TextInput
                        id="ga-relay-url"
                        value={form.relay_gateway_url}
                        onChange={(value) => onChange('relay_gateway_url', value)}
                        disabled={disabled || !usesGateway}
                        error={error('relay_gateway_url')}
                        inputMode="url"
                        maxLength={255}
                    />
                </Field>

                <Field label="Gateway token" htmlFor="ga-relay-token" error={error('relay_gateway_token')}>
                    <TextInput
                        id="ga-relay-token"
                        type="password"
                        autoComplete="off"
                        value={form.relay_gateway_token}
                        onChange={(value) => onChange('relay_gateway_token', value)}
                        disabled={disabled || !usesGateway}
                        error={error('relay_gateway_token')}
                        maxLength={500}
                    />
                </Field>

                <Field label="MQTT topic prefix" htmlFor="ga-relay-topic" error={error('mqtt_topic_prefix')}>
                    <TextInput
                        id="ga-relay-topic"
                        value={form.mqtt_topic_prefix}
                        onChange={(value) => onChange('mqtt_topic_prefix', value)}
                        disabled={disabled || !usesGateway}
                        error={error('mqtt_topic_prefix')}
                        maxLength={255}
                    />
                </Field>

                <Field label="Relay channel" htmlFor="ga-relay-channel" error={error('relay_channel')}>
                    <NumberInput
                        id="ga-relay-channel"
                        value={form.relay_channel}
                        onChange={(value) => onChange('relay_channel', value)}
                        disabled={disabled}
                        error={error('relay_channel')}
                        min={1}
                        max={32}
                    />
                </Field>

                <Field
                    label="Hold the door for"
                    htmlFor="ga-relay-pulse"
                    hint="In milliseconds, between 100 and 10,000."
                    error={error('relay_pulse_ms')}
                >
                    <NumberInput
                        id="ga-relay-pulse"
                        value={form.relay_pulse_ms}
                        onChange={(value) => onChange('relay_pulse_ms', value)}
                        disabled={disabled}
                        error={error('relay_pulse_ms')}
                        min={100}
                        max={10000}
                        step={100}
                    />
                </Field>

                <Field label="Contact mode" htmlFor="ga-relay-contact" error={error('relay_contact_mode')}>
                    <Select
                        id="ga-relay-contact"
                        value={form.relay_contact_mode}
                        onChange={(value) => onChange('relay_contact_mode', value)}
                        options={relay.options.contactModes}
                        disabled={disabled}
                        error={error('relay_contact_mode')}
                    />
                </Field>

                <Field
                    label="Kiosk terminal IDs"
                    htmlFor="ga-relay-terminals"
                    hint="One per line. Must match each kiosk device’s X-Terminal-Id — only the IDs listed here open this turnstile."
                    error={error('kiosk_terminal_ids')}
                    className="ga-field-wide"
                >
                    <textarea
                        id="ga-relay-terminals"
                        className="ga-input ga-textarea"
                        value={form.kiosk_terminal_ids}
                        onChange={(event) => onChange('kiosk_terminal_ids', event.target.value)}
                        disabled={disabled}
                        rows={3}
                        maxLength={2000}
                    />
                </Field>
            </div>

            <p className="ga-hint">
                Command topic: <code className="ga-mono">{`${form.mqtt_topic_prefix || '/dingtian/relay100'}/in/r${form.relay_channel || 1}`}</code>
            </p>
        </Card>
    );
}
