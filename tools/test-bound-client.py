"""Build all three assets, then prove a mismatched client stops packaging."""
import json
from pathlib import Path
import shutil
import subprocess
import tempfile
import zipfile

root = Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory() as tmp:
    work = Path(tmp)
    tools = work / 'tools'
    tools.mkdir()
    # No installation data: only the source tree, never a live private directory.
    shutil.copytree(root / 'hotel-v3', work / 'hotel-v3', ignore=shutil.ignore_patterns('private','tests','.git','__pycache__'))
    private = work / 'hotel-v3' / 'private'
    private.mkdir()
    for name in ('.htaccess','web.config'):
        shutil.copyfile(root / 'hotel-v3' / 'private' / name, private / name)
    shutil.copyfile(root / 'tools/build-release-v3.php', tools / 'build-release-v3.php')
    client = tools / 'relay-client'
    client.mkdir()
    files = ('README.md', 'relay_client.py', 'hostex_headcount.py')
    for name in files:
        shutil.copyfile(root / 'tools/relay-client' / name, client / name)
    (client / 'config.json').write_text('not for release')
    def build(target):
        return subprocess.run(['php',str(tools / 'build-release-v3.php'),str(work / target)], capture_output=True)
    result = build('good')
    assert result.returncode == 0, result.stderr
    version = json.loads(next((work/'good').glob('online-*/latest.json')).read_bytes())['version']
    bundle = work / 'good' / f'relay-client-{version}.zip'
    assert bundle.is_file(), 'Missing matching client ZIP'
    with zipfile.ZipFile(bundle) as z:
        assert sorted(z.namelist()) == sorted('relay-client/'+f for f in files)
        assert all(z.read('relay-client/'+f)==(client/f).read_bytes() for f in files)
    path = client / 'relay_client.py'
    path.write_text(path.read_text().replace(version,'0.0.0'))
    mismatch = build('bad')
    assert mismatch.returncode != 0 and b'client version mismatch' in mismatch.stderr
    assert not (work / 'bad').exists()
    print('Matched assets; mismatched client blocked before output:', version)
