import pathlib, subprocess, tempfile, unittest
ROOT=pathlib.Path(__file__).resolve().parents[1]

class WorkerFeed(unittest.TestCase):
    def test_refresh_and_failure_isolation(self):
        with tempfile.TemporaryDirectory() as d:
            site=pathlib.Path(d)
            (site/'hostex_worker.php').write_bytes((ROOT/'hostex_worker.php').read_bytes())
            for f in ['app','integration','hostex','hostex_sync']:
                (site/(f+'.php')).touch()
            (site/'relay.php').write_text("""<?php
function relay_feed_refresh($migrate=false){if($migrate)touch('refresh');throw new Exception();}
function hx_config(){return ['enabled'=>true];}
function hx_exec(...$args){}
function hx_run(...$args){if(!file_exists('refresh'))touch('orders');}
function hx_health(){return ['failed'=>0,'scan_failures'=>0];}
""")
            subprocess.run(['php','hostex_worker.php'],cwd=d,check=True,capture_output=True)
            self.assertTrue((site/'refresh').exists())
            self.assertTrue((site/'orders').exists())