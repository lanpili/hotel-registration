"""Run direct lookups against a disposable app DB and a local Hostex stub."""
import json
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path


class Direct(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        for src in Path(__file__).resolve().parents[1].glob('*.php'):
            shutil.copy(src, self.root)
        (self.root / 'hostex.php').write_text("""<?php
        function hx_dir(bool $create): string {return PRIVATE_DIR;}
        function hx_config(): array {return $GLOBALS['config'];}
        function hx_api(string $method,string $path,array $params=[]): array {
            global $calls,$response;
            $calls[]=[$method,$path,$params];
            if (isset($GLOBALS['remap'])) $GLOBALS['config']['mapping'][42]=2;
            if (!$response) throw new RuntimeException('offline');
            return $response;
        }
        """)

    def php(self, body):
        script = """require 'app.php'; require 'hostex_direct.php';
        $db->exec("INSERT INTO hotels(name,slug,folder_key,created_at) VALUES('A','a','a',''),('B','b','b','')");
        $_SERVER['REMOTE_ADDR']='192.0.2.8';
        $config=['direct'=>true,'enabled'=>false,'mapping'=>[42=>1],'token'=>'stub'];
        $calls=[];
        $order=['reservation_code'=>'ABC','stay_code'=>'ABC_1','property_id'=>42,'status'=>'accepted',
            'number_of_guests'=>2,'check_in_date'=>'2099-01-01','check_out_date'=>'2099-01-02'];
        $response=['reservations'=>[$order]];
        """ + body
        proc = subprocess.run(['php', '-d', 'session.save_path='+str(self.root), '-r', script],
                              cwd=self.root, capture_output=True, text=True, timeout=8)
        self.assertEqual(proc.returncode, 0, proc.stderr)
        self.assertFalse(proc.stderr, proc.stderr)
        return json.loads(proc.stdout)

    def test_reuses_stay(self):
        first, second, calls = self.php("""
            $a=hx_direct_resolve('ABC');
            $response['reservations'][0]['number_of_guests']=3;
            echo json_encode([$a,hx_direct_resolve('ABC'),$calls]);
        """)
        self.assertEqual(first['order_id'], 'ABC_1')
        self.assertEqual(first['token'], second['token'])
        self.assertEqual(second['guest_count'], 3)
        self.assertEqual(len(calls), 2)
        for method, path, params in calls:
            self.assertEqual((method, path, params['reservation_code']), ('GET', 'reservations', 'ABC'))

    def test_reject_ambiguous_or_invalid(self):
        self.assertEqual(self.php("""
            $out=[];
            foreach ([['total'=>2],['has_more'=>true],['pagination'=>['total_pages'=>2]],
                      ['reservations'=>[$order,$order]]] as $extra) {
                $response=$extra+['reservations'=>[$order]];
                $out[]=hx_direct_resolve('ABC');
            }
            foreach ([['status'=>'cancelled'],['reservation_code'=>'abc'],['property_id'=>88],
                      ['check_in_date'=>'2001-01-01','check_out_date'=>'2001-01-02']] as $change) {
                $response=['reservations'=>[$change+$order]];
                $out[]=hx_direct_resolve('ABC');
            }
            echo json_encode([$out,rows('SELECT id FROM invitations')]);
        """), [[None]*8, []])

    def test_no_remap_or_revive(self):
        self.assertEqual(self.php("""
            hx_direct_resolve('ABC');
            $config['mapping'][42]=2;
            $other=hx_direct_resolve('ABC');
            $config['mapping'][42]=1;
            $db->exec("UPDATE invitations SET status='cancelled'");
            echo json_encode([$other,hx_direct_resolve('ABC'),count(rows('SELECT id FROM invitations'))]);
        """), [None, None, 1])

    def test_limits_include_malformed_input(self):
        self.assertEqual(self.php("""
            for ($i=0;$i<10;$i++) hx_direct_resolve(['ABC']);
            $blocked=hx_direct_resolve('ABC');
            $_SERVER['REMOTE_ADDR']='192.0.2.9';
            $allowed=hx_direct_resolve('ABC');
            for ($i=10;$i<70;$i++) {
                $_SERVER['REMOTE_ADDR']='192.0.2.'.$i;
                hx_direct_resolve('bad/code');
            }
            $_SERVER['REMOTE_ADDR']='192.0.2.99';
            echo json_encode([$blocked,isset($allowed['token']),hx_direct_resolve('ABC'),count($calls)]);
        """), [None,True,None,1])

    def test_configuration_and_failure(self):
        self.assertEqual(self.php("""
            foreach ([[1,false],[true,true],[false,false],[true,0]] as [$direct,$enabled]) {
                $config['direct']=$direct;
                $config['enabled']=$enabled;
                hx_direct_resolve('ABC');
            }
            $config['enabled']=false;
            $response=[];
            try {hx_direct_resolve('ABC');} catch (Throwable $e) {echo json_encode(count($calls));}
        """), 1)

    def test_collision_does_not_fetch(self):
        self.assertEqual(self.php("""
            foreach (['admin.lock','hostex.lock'] as $name) {
                $lock=fopen(PRIVATE_DIR.'/'.$name,'c');
                flock($lock,LOCK_EX);
                try {hx_direct_resolve('ABC');} catch (RuntimeException $e) {}
                fclose($lock);
            }
            echo json_encode($calls);
        """), [])

    def test_config_changed_during_lookup(self):
        self.assertEqual(self.php("""
            $remap=true;
            echo json_encode([hx_direct_resolve('ABC'),rows('SELECT id FROM invitations')]);
        """), [None, []])
