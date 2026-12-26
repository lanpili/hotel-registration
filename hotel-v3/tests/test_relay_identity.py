import unittest,tempfile,subprocess,json
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
class Identity(unittest.TestCase):
    def test_exact_stay(self):
        with tempfile.TemporaryDirectory() as d:
            out=subprocess.check_output(['php','-r',"""
            define('PRIVATE_DIR',$argv[1]);require 'hostex_sync.php';require 'relay_identity.php';
            function hx_config(){return ['enabled'=>true,'mapping'=>[51=>2,52=>2,53=>3]];}
            hx_exec("INSERT INTO managed VALUES('stay','booking',2,2100000000)");
            $out=[relay_stay_identity('stay')];
            hx_exec("INSERT INTO relay_properties VALUES('stay','booking',52)");
            $out[]=relay_stay_identity('stay');
            hx_exec("UPDATE relay_properties SET property=53");$out[]=relay_stay_identity('stay');
            hx_exec("DELETE FROM managed");$out[]=relay_stay_identity('stay');
            echo json_encode($out);""",d],cwd=ROOT)
            self.assertEqual(json.loads(out),[None,dict(reservation_code='booking',property_id=52),None,None])
