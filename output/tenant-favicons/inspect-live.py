import json
import subprocess
from pathlib import Path

BASE = Path(__file__).resolve().parent
TARGETS = {
    'flex': {
        'ssh': ['ssh', '-o', 'BatchMode=yes', 'flexfitness'],
        'root': '/home/manflexfitness/webapps/gym-node-man-flexfitness',
        'owner': 'manflexfitness',
        'domain': 'flexfitnessgym.uk',
        'node': '12fa8375-7f3c-40d2-b86d-9ee55de6a131',
        'uuid': 'a000d27b-3613-4929-a59a-13ea14606aee',
        'gym_id': 1,
    },
    'premium': {
        'ssh': ['ssh', '-o', 'BatchMode=yes', '-o', 'IdentitiesOnly=yes', '-i',
                str(Path.home()/'.ssh/gym_launch_bootstrap'), 'root@uk-london-1.gym.software'],
        'root': '/home/uklondon1/webapps/gym-node-uk-london-1',
        'owner': 'uklondon1',
        'domain': 'premiumfitness.one',
        'node': '44a55648-036b-46ea-8236-baeb35311ded',
        'uuid': '784089a2-0018-463e-84ab-753226fae0b8',
        'gym_id': 2,
    },
}
VIEWS = ['resources/views/components/seo-meta.blade.php', 'resources/views/tenant/templates/layout.blade.php']

if __name__ == '__main__':
    for name, target in TARGETS.items():
        code = '''<?php
require 'ROOT/vendor/autoload.php';
$app = require 'ROOT/bootstrap/app.php';
$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
$gym = App\\Models\\Gym::where('custom_domain', 'DOMAIN')->sole();
echo json_encode(['node'=>config('cluster.node_id'), 'role'=>config('cluster.node_role'),
    'id'=>$gym->id, 'uuid'=>$gym->uuid, 'name'=>$gym->name, 'domain'=>$gym->custom_domain,
    'status'=>data_get($gym->settings,'website.status'),
    'favicon_path'=>data_get($gym->settings,'website.seo.favicon_path')], JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);
'''.replace('ROOT', target['root']).replace('DOMAIN', target['domain'])
        result = subprocess.run(target['ssh']+['php'], input=code, text=True, capture_output=True, check=True)
        data = json.loads(result.stdout)
        assert data['node'] == target['node'] and data['role'] == 'client', data
        assert data['uuid'] == target['uuid'] and data['id'] == target['gym_id'], data
        assert data['status'] == 'published', data
        (BASE/f'{name}-before.json').write_text(json.dumps(data, indent=2)+'\n')
        print(json.dumps(data))
        for view in VIEWS:
            result = subprocess.run(target['ssh']+['cat '+target['root']+'/'+view], capture_output=True, check=True)
            (BASE/f'{name}-{Path(view).name}.before').write_bytes(result.stdout)
