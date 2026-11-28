"""Read-only public favicon, touch icon and manifest verification."""
import hashlib
import json
import struct
import urllib.parse
import urllib.request
from concurrent.futures import ThreadPoolExecutor
from html.parser import HTMLParser
from pathlib import Path

BASE = Path(__file__).resolve().parent
USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/130.0 Safari/537.36'


class Links(HTMLParser):
    def __init__(self):
        super().__init__()
        self.icons = []

    def handle_starttag(self, tag, attrs):
        attr = dict(attrs)
        if tag == 'link' and attr.get('rel') in ['icon', 'shortcut icon', 'apple-touch-icon', 'manifest']:
            self.icons.append(attr)


def fetch(url):
    with urllib.request.urlopen(urllib.request.Request(url, headers={'User-Agent': USER_AGENT}), timeout=30) as response:
        assert response.status == 200, (url, response.status)
        return response.read(), response.geturl(), response.headers.get_content_type()


def verify(name, domain, gym_id, brand):
    origin = 'https://'+domain
    directory = f'/storage/website/{gym_id}/branding/20260925/'
    pages, assets = [], {}
    for path in ['/', '/en', '/en/facilities', '/en/memberships', '/en/contact']:
        body, final_url, content_type = fetch(origin+path)
        assert content_type == 'text/html', content_type
        parser = Links()
        parser.feed(body.decode())
        assert len(parser.icons) == 8, (final_url, parser.icons)
        for link in parser.icons:
            parts = urllib.parse.urlsplit(link['href'])
            assert parts.scheme == 'https' and parts.netloc == domain, link
            assert parts.path.startswith(directory), link
            assert parts.query.startswith('v='), ('No cache-busting version', link)
            assets[link['href']] = link
        pages.append({'requested': origin+path, 'url': final_url, 'icon_links': len(parser.icons), 'status': 200})

    verified_assets = []
    for url, link in assets.items():
        body, _, content_type = fetch(url)
        filename = Path(urllib.parse.urlsplit(url).path).name
        expected = (BASE/name/filename).read_bytes()
        assert hashlib.sha256(body).digest() == hashlib.sha256(expected).digest(), url
        record = {'url': url, 'status': 200, 'content_type': content_type, 'sha256': hashlib.sha256(body).hexdigest()}
        if filename.endswith('.png'):
            assert content_type == 'image/png', record
            assert body[:8] == b'\x89PNG\r\n\x1a\n', filename
            size = int(filename.split('-')[1].split('x')[0])
            dimensions = struct.unpack('>II', body[16:24])
            assert dimensions == (size, size), (filename, dimensions)
            record['dimensions'] = list(dimensions)
        else:
            assert content_type in ['application/manifest+json', 'application/json', 'application/octet-stream'], record
            manifest = json.loads(body)
            assert manifest['name'] == brand and manifest['start_url'] == '/' and manifest['scope'] == '/', manifest
            assert len(manifest['icons']) == 2, manifest
            for icon in manifest['icons']:
                assert icon['src'].startswith(directory), icon
                icon_body, _, icon_type = fetch(origin+icon['src'])
                assert icon_type == 'image/png' and icon_body == (BASE/name/Path(icon['src']).name).read_bytes(), icon
            record['name'] = manifest['name']
        verified_assets.append(record)

    platform, _, _ = fetch(origin+'/favicon-32x32.png')
    assert platform == (BASE.parent.parent/'public/favicon-32x32.png').read_bytes(), 'Shared platform favicon was modified'
    return {'domain': domain, 'pages': pages, 'assets': verified_assets, 'platform_favicon_unchanged': True}


if __name__ == '__main__':
    targets = [('flex', 'flexfitnessgym.uk', 1, 'Flex Fitness Gym'), ('premium', 'premiumfitness.one', 2, 'Premium Fitness')]
    with ThreadPoolExecutor(max_workers=2) as executor:
        results = list(executor.map(lambda target: verify(*target), targets))
    (BASE/'live-verification.json').write_text(json.dumps(results, indent=2)+'\n')
    for result in results:
        print(f"{result['domain']}: {len(result['pages'])} pages and {len(result['assets'])} assets verified; platform icon unchanged")
