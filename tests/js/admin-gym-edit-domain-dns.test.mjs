import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const page = readFileSync('resources/js/admin-gym-edit/index.jsx', 'utf8');
const css = readFileSync('resources/css/admin-gym-edit.css', 'utf8');

assert.match(page, /<DomainDnsRecords[\s\S]*setup=\{setup\}/s, 'The domain panel should render the DNS records section');
assert.match(page, /className="age-dns-block" id="domain-dns"/, 'The DNS section needs the domain-dns anchor the gym view page links to');
assert.match(
    page,
    /\[apexDomain, `www\.\$\{apexDomain\}`\]\.map\(\(name\) => \(\{ type: 'CNAME', name, value: cnameTarget \}\)\)/,
    'Both the plain domain and its www host need a CNAME row, whichever one was typed',
);
assert.match(page, /const apexDomain = customDomain\.replace\(\/\^www\\\.\/, ''\)/, 'A domain entered as www.x should still list the plain x row');
assert.match(
    page,
    /const ownershipRecords = isSaved[\s\S]*asString\(record\.type\)\.toUpperCase\(\) !== 'CNAME'/s,
    'Cloudflare ownership records should come from the saved hostname, without duplicating its CNAME',
);

assert.match(page, /response\?\.customDomainSetup/, 'Saving the gym should refresh the DNS records from the update response');

assert.match(
    page,
    /<input\s+name="mailcow_reply_address"\s+form="admin-gym-mailcow-form"/s,
    'The reply address field must post with the hidden Mailcow form',
);
assert.match(
    page,
    /<button type="submit" form="admin-gym-mailcow-form"/,
    'The provision button must submit the hidden Mailcow form',
);
assert.match(
    page,
    /<form id="admin-gym-mailcow-form" action=\{routes\?\.provisionMailcowReply \|\| '#'\} method="POST" hidden>/,
    'The hidden Mailcow form should still target the provisioning route',
);

assert.match(css, /\.age-dns-record\s*{[^}]*display:\s*grid/s, 'DNS records should stack inside the narrow domain panel');
assert.match(css, /\.age-dns-value\s*{[^}]*grid-template-columns:\s*54px minmax\(0, 1fr\) auto/s, 'Record rows should keep the copy button beside a shrinkable value');
assert.match(css, /\.age-dns-value code\s*{[^}]*overflow-wrap:\s*anywhere/s, 'Long TXT values should wrap instead of overflowing the panel');
assert.match(css, /\.age-badge\.is-red\s*{/, 'A failed provisioning run needs a red status pill');
assert.match(css, /\.age-dns-provision\s*{/, 'The provisioning controls need their own block');
