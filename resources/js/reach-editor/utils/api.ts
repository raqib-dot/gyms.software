import axios from 'axios';

export interface ReachEditorBootProps {
  apiBase: string;
  /**
   * 'standalone' (default): the editor owns the document — name/subject
   * inputs and the Save button live in the top bar and persist through the
   * template endpoints.
   * 'embedded': the editor is one field of a larger form (campaigns). The
   * host page reads the design via window.reachEditorBridge on submit and
   * the top bar hides name/subject/save.
   */
  mode: 'standalone' | 'embedded';
  template: {
    uuid: string;
    name: string;
    subject: string;
  };
  backUrl?: string;
  logoUrl?: string;
  initialDesign?: Record<string, any> | null;
}

let cachedProps: ReachEditorBootProps | null = null;

export function readBootProps(): ReachEditorBootProps {
  if (cachedProps) return cachedProps;

  const el = document.getElementById('reach-editor-props');
  const parsed = el?.textContent ? JSON.parse(el.textContent) : {};

  cachedProps = {
    apiBase: String(parsed.apiBase ?? '/admin/reach/editor').replace(/\/$/, ''),
    mode: parsed.mode === 'embedded' ? 'embedded' : 'standalone',
    template: {
      uuid: String(parsed.template?.uuid ?? ''),
      name: String(parsed.template?.name ?? ''),
      subject: String(parsed.template?.subject ?? ''),
    },
    backUrl: typeof parsed.backUrl === 'string' ? parsed.backUrl : undefined,
    logoUrl: typeof parsed.logoUrl === 'string' ? parsed.logoUrl : undefined,
    initialDesign: parsed.initialDesign && typeof parsed.initialDesign === 'object'
      ? parsed.initialDesign
      : null,
  };

  return cachedProps;
}

const api = axios.create({
  baseURL: window.location.origin,
  headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
});

const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content;
if (csrf) {
  api.defaults.headers.common['X-CSRF-TOKEN'] = csrf;
}

// The editor components were written against MailCast's /api/editor/* routes.
// Rewrite those paths onto this app's session-authenticated editor endpoints.
api.interceptors.request.use((config) => {
  if (config.url?.startsWith('/api/editor')) {
    config.url = readBootProps().apiBase + config.url.slice('/api/editor'.length);
  }
  return config;
});

export default api;
