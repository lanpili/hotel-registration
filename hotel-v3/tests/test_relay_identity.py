import unittest,tempfile,subprocess,json
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
class Identity(unittest.TestCase):
    def test_no_local_identity_cache(self):
        with tempfile.TemporaryDirectory() as d:
            out=subprocess.check_output(['php','-r',"""
            define('PRIVATE_DIR',$argv[1]);require 'hostex_sync.php';
            echo hx_queue()->querySingle("SELECT count(*) FROM sqlite_master WHERE name LIKE 'relay_%'");
            """,d],cwd=ROOT)
            self.assertEqual(out,b'0')
