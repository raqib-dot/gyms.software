"""Publish only the reviewed favicon changes and the two tenant asset bundles."""
import hashlib
import json
import runpy
import shlex
import subprocess
from pathlib import Path

BASE = Path(__file__).resolve().parent
REPO = BASE.parent.parent
CONFIG = runpy.run_path(str(BASE/'inspect-live.py'))
TARGETS, VIEWS = CONFIG['TARGETS'], CONFIG['VIEWS']


def digest(data):
    return hashlib.sha256(data).hexdigest()


def run(target, command, data=None):
    result = subprocess.run(target['ssh']+[command], input=data, capture_output=True, check=True)
    if result.stderr:
        print(result.stderr.decode(), end='')
    return result.stdout


if __name__ == '__main__':
    for name, target in TARGETS.items():
        root, owner = target['root'], target['owner']
        stage = root+'/storage/app/private/favicons-20260925'
        destination = root+'/storage/app/public/website/'+str(target['gym_id'])+'/branding/20260925'
        files = {}
        expected_views = {}
        for view in VIEWS:
            before = (BASE/f'{name}-{Path(view).name}.before').read_bytes()
            head = subprocess.run(['git', 'show', 'HEAD:'+view], cwd=REPO, capture_output=True, check=True).stdout
            assert before.replace(b'\r\n', b'\n') == head.replace(b'\r\n', b'\n'), 'Unexpected live/source drift'
            actual = run(target, 'cat '+shlex.quote(root+'/'+view))
            assert digest(before) == digest(actual), 'Live view changed after inspection'
            expected_views[view] = digest(before)
            files[Path(view).name] = (REPO/view).read_bytes().replace(b'\r\n', b'\n')
        assets = {p.name: p.read_bytes() for p in (BASE/name).iterdir() if p.is_file()}
        assert set(assets) == {'site.webmanifest'} | {f'favicon-{s}x{s}.png' for s in [16, 32, 180, 192, 512]}
        config = {k: v for k, v in target.items() if k != 'ssh'}
        config['assets'] = {n: digest(data) for n, data in assets.items()}
        files.update(assets)
        files['target.json'] = json.dumps(config).encode()
        files['apply-tenant-favicons.php'] = (BASE/'apply-tenant-favicons.php').read_bytes()
        run(target, 'test ! -e '+shlex.quote(stage)+' && test ! -e '+shlex.quote(destination)+
            ' && install -d -m 700 -o '+owner+' -g '+owner+' '+shlex.quote(stage))
        for filename, data in files.items():
            run(target, 'cat > '+shlex.quote(stage+'/'+filename), data)
        commands = [
            'set -euo pipefail',
            'stage='+shlex.quote(stage),
            'chown -R '+owner+':'+owner+' "$stage"',
            'chmod 600 "$stage"/*',
            'php -l "$stage/apply-tenant-favicons.php"',
            'sudo -u '+owner+' php "$stage/apply-tenant-favicons.php" --check',
            'test -L '+shlex.quote(root+'/public/storage'),
        ]
        for view, expected in expected_views.items():
            commands += [
                'test "$(sha256sum '+shlex.quote(root+'/'+view)+' | cut -d " " -f 1)" = '+expected,
                'cp -p '+shlex.quote(root+'/'+view)+' '+shlex.quote(stage+'/'+Path(view).name+'.before'),
            ]
        commands.append('rollback_views() {')
        for view in VIEWS:
            commands.append('cp -p '+shlex.quote(stage+'/'+Path(view).name+'.before')+' '+shlex.quote(root+'/'+view))
        commands += [
            '(cd '+shlex.quote(root)+' && sudo -u '+owner+' php artisan view:clear)',
            '}',
            "trap 'rollback_views' ERR",
        ]
        commands.append('install -d -m 755 -o '+owner+' -g '+owner+' '+shlex.quote(destination))
        for filename in assets:
            commands.append('install -m 644 -o '+owner+' -g '+owner+' '+shlex.quote(stage+'/'+filename)+' '+shlex.quote(destination+'/'+filename))
        for view in VIEWS:
            commands += [
                'install -m 644 -o '+owner+' -g '+owner+' '+shlex.quote(stage+'/'+Path(view).name)+' '+shlex.quote(root+'/'+view+'.favicon-new'),
                'mv '+shlex.quote(root+'/'+view+'.favicon-new')+' '+shlex.quote(root+'/'+view),
            ]
        commands += [
            'sudo -u '+owner+' php "$stage/apply-tenant-favicons.php"',
            'trap - ERR',
            'cd '+shlex.quote(root),
            'sudo -u '+owner+' php artisan view:clear',
        ]
        result = run(target, 'bash -s', ('\n'.join(commands)+'\n').encode())
        (BASE/f'{name}-deployment.txt').write_bytes(result)
        print(name+': '+result.decode())
