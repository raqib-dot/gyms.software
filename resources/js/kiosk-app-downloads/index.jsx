import React from 'react';
import { createRoot } from 'react-dom/client';
import { Download, Smartphone } from 'lucide-react';
import '../../css/kiosk-app-downloads.css';

const readPayload = () => {
    const node = document.getElementById('kiosk-app-downloads-props');
    if (!node?.textContent) {
        return {};
    }

    try {
        return JSON.parse(node.textContent);
    } catch (error) {
        console.error('Unable to parse the downloads payload.', error);
        return {};
    }
};

const formatDate = (value) => {
    if (!value) {
        return null;
    }

    const date = new Date(value);
    if (Number.isNaN(date.getTime())) {
        return null;
    }

    return date.toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' });
};

function ReleaseCard({ release }) {
    const published = formatDate(release.publishedAt);

    return (
        <article className="kd-card">
            <div className="kd-card-head">
                <span className="kd-card-icon" aria-hidden="true">
                    <Smartphone size={18} />
                </span>
                <div className="kd-card-title">
                    <h2>{release.appName}</h2>
                    {release.description ? <p>{release.description}</p> : null}
                </div>
            </div>

            <dl className="kd-facts">
                <div>
                    <dt>Version</dt>
                    <dd>{release.versionName}</dd>
                </div>
                <div>
                    <dt>Size</dt>
                    <dd>{release.size}</dd>
                </div>
                {release.minAndroidVersion ? (
                    <div>
                        <dt>Needs</dt>
                        <dd>{`Android ${release.minAndroidVersion} or newer`}</dd>
                    </div>
                ) : null}
                {published ? (
                    <div>
                        <dt>Published</dt>
                        <dd>{published}</dd>
                    </div>
                ) : null}
            </dl>

            {release.releaseNotes ? <p className="kd-notes">{release.releaseNotes}</p> : null}

            <a className="kd-download" href={release.downloadUrl}>
                <Download size={16} aria-hidden="true" />
                {`Download ${release.appName}`}
            </a>
        </article>
    );
}

function KioskAppDownloadsPage({ payload }) {
    const releases = Array.isArray(payload.releases) ? payload.releases : [];
    const terminalsUrl = payload.routes?.terminals;

    return (
        <div className="kiosk-app-downloads-react">
            <header className="kd-head">
                <h1>Downloads</h1>
                <p>The kiosk app for your Android tablets. Take the one that matches the terminal you are setting up.</p>
            </header>

            {releases.length === 0 ? (
                <div className="kd-empty">
                    <h2>Nothing to download yet</h2>
                    <p>No kiosk app has been published yet. Open a support ticket if you were expecting one.</p>
                </div>
            ) : (
                <div className="kd-grid">
                    {releases.map((release) => (
                        <ReleaseCard key={release.uuid} release={release} />
                    ))}
                </div>
            )}

            <section className="kd-steps">
                <h2>Installing it on a tablet</h2>
                <ol>
                    <li>Open this page on the tablet and download the file, or copy it across on a USB stick.</li>
                    <li>Open the downloaded file. Android asks whether to allow installs from your browser — say yes, then install.</li>
                    <li>Open the app. It shows three words on screen.</li>
                    <li>
                        Type those three words on your{' '}
                        {terminalsUrl ? <a href={terminalsUrl}>Terminals page</a> : 'Terminals page'} and the tablet
                        connects itself.
                    </li>
                </ol>
            </section>
        </div>
    );
}

export const mountKioskAppDownloads = (mountNode = document.getElementById('kiosk-app-downloads-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<KioskAppDownloadsPage payload={readPayload()} />);
};
