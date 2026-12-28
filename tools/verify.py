"""Verify the manifest, release identity and paths. Optionally build the two ZIPs."""
import hashlib
import json
from pathlib import Path
import re
import subprocess
import sys
import zipfile

root = Path(__file__).resolve().parent.parent
manifest = json.loads((root / 'release-manifest.json').read_text())
if (manifest['module'], manifest['name'], manifest['version']) != ('server', 'kanglehost', '1.0.2'):
    raise ValueError('Unexpected module version or identity')
files = {}
for path in sorted((root / 'kanglehost').rglob('*')):
    if path.is_symlink():
        raise ValueError('Unexpected symbolic link')
    if path.is_file():
        files[path.relative_to(root).as_posix()] = path.read_bytes()
actual = [{'path': k, 'sha256': hashlib.sha256(v).hexdigest()} for k, v in files.items()]
if manifest['files'] != actual:
    raise ValueError('Release file set or content mismatch')
for path, data in files.items():
    if path.endswith('.php'):
        subprocess.run(['php', '-l'], input=data, stdout=subprocess.DEVNULL, check=True)
    if re.search(rb'[\w.+-]+@[\w.-]+\.[a-zA-Z]{2,}|/Users/|/private/tmp/|/dev/shm/', data):
        raise ValueError('Check personal data in '+path)
if files.get('kanglehost/LICENSE') != (root / 'LICENSE').read_bytes():
    raise ValueError('The installation package must carry the repository license')
template = files['kanglehost/template/clientarea/pc/default/product_list.html'].decode()
for asset in re.findall(r'/plugins/server/([^"?]+)', template):
    if asset not in files:
        raise ValueError('Missing asset '+asset)
tests = root / 'tests'
for script in sorted(tests.glob('*.php')):
    if script.name != 'host_memory.php':  # in-memory adapter used by the tests
        subprocess.run(['php', str(script)], cwd=root, check=True)
subprocess.run(['node', '--test', *sorted(tests.glob('*.test.cjs'))], cwd=root, check=True)
if len(sys.argv) == 2:
    output = Path(sys.argv[1])
    output.mkdir(parents=True, exist_ok=True)
    for name, prefix in [('kanglehost-1.0.2.zip', 'server/'), ('kanglehost.zip', '')]:
        with zipfile.ZipFile(output / name, 'x') as archive:
            for key, value in files.items():
                entry = zipfile.ZipInfo(prefix + key, (2026, 12, 19, 0, 0, 0))
                entry.external_attr = 0o100644 << 16
                archive.writestr(entry, value)
        print(hashlib.sha256((output / name).read_bytes()).hexdigest(), name)
