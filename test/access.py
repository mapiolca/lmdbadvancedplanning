"""CLI regression tests against copies of the real entry points and a fake bootstrap.
The fixture has no database, network, existing session or installed ERP dependency.
"""
import json
from pathlib import Path
import shutil
import subprocess
import tempfile

root = Path(__file__).resolve().parents[1]
bootstrap = r"""<?php
if (PHP_SAPI !== 'cli') exit;
$test = $argv[1];
$_SERVER['REQUEST_METHOD'] = in_array($test,['denied-get','external','inactive','local-only']) ? 'GET' : 'POST';
$conf = (object)['entity'=>2,'currency'=>'EUR'];
$user = new class {
    public $id=8, $admin=true, $socid=0;
    public function hasRight(...$keys) {
        global $test;
        return !in_array($test,['denied-get','denied-post']) && $keys===['projet','lire'];
    }
};
if ($test==='anonymous') $user->id=0;
if ($test==='external') $user->socid=4;
$db = new class { public function close() {} };
$langs = new class { public function load($key) {} };
function accessforbidden() { exit('refused'); }
function isModEnabled($name) {
    global $test;
    return $test!=='inactive' && in_array($name,['projet','lmdbadvancedplanning']);
}
function dol_syslog(...$args) {}
function currentToken() { return 'fixture'; }
function newToken() { return 'next'; }
function price2num($x,$mode) { return $x; }
function price($x,...$args) { return (string)$x; }
function GETPOST($key,$filter,$method) {
    global $test;
    if ($method!==2) throw new Exception('Expected POST only');
    if ($key==='token') return ['missing'=>'','invalid'=>'expired','array'=>[]][$test] ?? 'fixture';
    if ($test==='oversize') return str_repeat(' ',131073);
    if ($test==='array-input') return [];
    $d=(new LmdbRouteDemoV1(2,'2026-12-28','Europe/Paris'))->day();
    if ($test==='bad-order') $d['order']=['key'=>'C'];
    if ($test==='other') $d['entity']=1;
    if ($test==='job') $d['jobs'][0]['entity']=1;
    if ($test==='staff') $d['staff'][0]['user']=13;
    if ($test==='future') $d['future']['2026-12-29']=['staff'=>[['user'=>13]]];
    if ($test==='bad-date') $d['future']['2026-12-32']=['staff'=>[]];
    return json_encode($d);
}
return 1;
"""
tests = {
    'anonymous':'refused','oversize':'size','array-input':'size','bad-order':'order',
    'denied-get':'refused','denied-post':'refused','external':'refused','inactive':'refused',
    'missing':'refused','invalid':'refused','array':'refused','other':'entity','job':'identity',
    'staff':'staff','future':'staff','bad-date':'date','ok':'ok'
}
with tempfile.TemporaryDirectory(dir=root / 'test') as work:
    htdocs = Path(work)
    (htdocs/'main.inc.php').write_text(bootstrap)
    for folder in ('module','custom/module'):
        dest=htdocs/folder
        dest.mkdir(parents=True)
        for file in ('routes.php','compare.php'):
            shutil.copyfile(root/file,dest/file)
        shutil.copytree(root/'class',dest/'class')
        for page, cases in [('routes.php',tests),('compare.php',{'local-only':'refused','external':'refused','inactive':'refused'})]:
            for case, expected in cases.items():
                output = subprocess.check_output(['php',str(dest/page),case],text=True)
                if expected=='refused':
                    assert output=='refused',case
                else:
                    response=json.loads(output)
                    if expected=='ok':
                        assert len(response['result']['routes'])==3,case
                    else:
                        assert response.get('error')==expected and 'result' not in response,case
        print(folder,len(tests)+3,'checks OK')
