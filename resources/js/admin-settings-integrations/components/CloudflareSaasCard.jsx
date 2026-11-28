import React from 'react';
import { Globe } from 'lucide-react';
import { Pill, SectionCard, Switch, TextField } from './ui';

const API_TOKENS_URL = 'https://dash.cloudflare.com/profile/api-tokens';

function TokenLink() {
    return (
        <a href={API_TOKENS_URL} target="_blank" rel="noreferrer">dash.cloudflare.com/profile/api-tokens</a>
    );
}

const ZONE_ID_INFO = (
    <>
        <p>In Cloudflare, open the domain, then look at the right-hand sidebar of its Overview page. Zone ID is the 32-character value under <strong>API</strong>, with a copy button next to it.</p>
        <p>It has to be the zone for the base domain below. <strong>Test Cloudflare SaaS</strong> reads the custom hostnames on this zone, so a Zone ID from another domain fails that test.</p>
    </>
);

const BASE_DOMAIN_INFO = (
    <>
        <p>The domain gym subdomains sit under. Enter it without a protocol or trailing slash, for example <code>gyms.software</code>.</p>
        <p>This must be the same domain as the Zone ID above, added to Cloudflare and using Cloudflare's nameservers.</p>
    </>
);

const FALLBACK_ORIGIN_INFO = (
    <>
        <p>The server tenant traffic is sent to when a gym has no server of its own.</p>
        <p><strong>Set this in Cloudflare first.</strong> Open the domain, go to <strong>SSL/TLS → Custom Hostnames</strong> and set the Fallback Origin there. Cloudflare rejects custom hostnames until that fallback origin shows <strong>Active</strong>, which can take a few minutes after you add it.</p>
        <p>Then put the same value here — a hostname such as <code>origin.gyms.software</code>, or the admin node's public IPv4. A port is allowed: <code>origin.gyms.software:8443</code>.</p>
        <p>If you enter an IP address, a proxied <code>origin-&lt;gym&gt;.&lt;base domain&gt;</code> A record is created in Cloudflare for you and used as the origin instead.</p>
    </>
);

const ACCOUNT_ID_INFO = (
    <>
        <p>Same place as the Zone ID: the right-hand sidebar of a domain's Overview page, under <strong>API</strong>. It is also the long value in the dashboard URL straight after <code>dash.cloudflare.com/</code>.</p>
        <p>Leave it blank and it is read from the zone whenever a tunnel is provisioned. Fill it in to skip that lookup.</p>
    </>
);

const SAAS_TOKEN_INFO = (
    <>
        <p>Go to <TokenLink /> (profile menu, top right → My Profile → API Tokens), then <strong>Create Token → Create Custom Token</strong>.</p>
        <p>Add both permissions:</p>
        <ul>
            <li><code>Zone → DNS → Edit</code></li>
            <li><code>Zone → SSL and Certificates → Edit</code></li>
        </ul>
        <p>Under Zone Resources choose <strong>Include → Specific zone →</strong> your base domain.</p>
        <p>Cloudflare shows the token once. Copy it, paste it here and save — the field then shows a masked value. Tick <strong>Clear stored API token</strong> to remove it.</p>
    </>
);

const TUNNEL_TOKEN_INFO = (
    <>
        <p>Only used when provisioning a Cloudflared tunnel for a gym's biometric device.</p>
        <p>Leave it blank and the SaaS API token above is used instead — which works only if that token also carries the tunnel permission.</p>
        <p>To create a separate one, go to <TokenLink /> → <strong>Create Custom Token</strong> and add:</p>
        <ul>
            <li><code>Account → Cloudflare Tunnel → Edit</code></li>
        </ul>
        <p>Under Account Resources choose <strong>Include →</strong> the account that holds your base domain.</p>
    </>
);

export default function CloudflareSaasCard({ section, errors, csrf }) {
    return (
        <SectionCard
            section={section}
            icon={<Globe size={22} aria-hidden="true" />}
            csrf={csrf}
            headerRight={(
                <>
                    <Pill tone={section.enabled ? 'green' : 'neutral'} dot>
                        {section.enabled ? 'Enabled' : 'Disabled'}
                    </Pill>
                    <Switch name="cloudflare_saas_enabled" defaultChecked={section.enabled} label="Enable Cloudflare SaaS" />
                </>
            )}
            footer={(
                <>
                    <span className="pi-foot-note">
                        Gym subdomains become <span className="pi-mono">tenant.{section.baseDomainSample}</span>.
                    </span>
                    <div className="pi-card-foot-links">
                        <button type="submit" formAction={section.testAction} formNoValidate className="btn-secondary">
                            Test Cloudflare SaaS
                        </button>
                        <button type="submit" className="btn btn-primary">Save Cloudflare Settings</button>
                    </div>
                </>
            )}
        >
            <div className="pi-panel pi-steps">
                <p className="pi-panel-title">Set this up in Cloudflare first</p>
                <ol>
                    <li>Add your base domain to Cloudflare and point its nameservers at Cloudflare.</li>
                    <li>Open that domain, go to <strong>SSL/TLS → Custom Hostnames</strong> and set a Fallback Origin. Wait for it to show Active.</li>
                    <li>Create an API token at <TokenLink /> with the permissions listed on the token fields below.</li>
                    <li>Fill in the fields here, turn on the toggle at the top of this card and save. Then press <strong>Test Cloudflare SaaS</strong> to check the token reaches the zone.</li>
                </ol>
                <p className="pi-panel-sub">The info icon beside each field says where that value lives in the Cloudflare dashboard.</p>
            </div>

            <div className="pi-grid2">
                <TextField
                    name="cloudflare_saas_zone_id"
                    label="Cloudflare Zone ID"
                    value={section.values.cloudflare_saas_zone_id}
                    error={errors.cloudflare_saas_zone_id}
                    info={ZONE_ID_INFO}
                />
                <TextField
                    name="cloudflare_saas_base_domain"
                    label="Base Domain"
                    value={section.values.cloudflare_saas_base_domain}
                    error={errors.cloudflare_saas_base_domain}
                    info={BASE_DOMAIN_INFO}
                />
                <TextField
                    name="cloudflare_saas_fallback_origin"
                    label="Fallback Origin"
                    value={section.values.cloudflare_saas_fallback_origin}
                    error={errors.cloudflare_saas_fallback_origin}
                    info={FALLBACK_ORIGIN_INFO}
                />
                <TextField
                    name="cloudflare_account_id"
                    label="Cloudflare Account ID (optional)"
                    value={section.values.cloudflare_account_id}
                    error={errors.cloudflare_account_id}
                    info={ACCOUNT_ID_INFO}
                />
                <TextField
                    name="cloudflare_saas_api_token"
                    label="SaaS API Token"
                    type="password"
                    value={section.values.cloudflare_saas_api_token}
                    error={errors.cloudflare_saas_api_token}
                    clearName="cloudflare_saas_api_token_clear"
                    clearLabel="Clear stored API token"
                    info={SAAS_TOKEN_INFO}
                />
                <TextField
                    name="cloudflare_tunnel_api_token"
                    label="Tunnel API Token (optional)"
                    type="password"
                    value={section.values.cloudflare_tunnel_api_token}
                    error={errors.cloudflare_tunnel_api_token}
                    clearName="cloudflare_tunnel_api_token_clear"
                    clearLabel="Clear stored tunnel token"
                    info={TUNNEL_TOKEN_INFO}
                />
            </div>
        </SectionCard>
    );
}
