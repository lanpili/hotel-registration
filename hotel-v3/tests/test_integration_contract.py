import pathlib
import shutil
import subprocess
import tempfile
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]


class IntegrationContractTests(unittest.TestCase):
    def test_tombstone_needs_no_application_or_database(self):
        with tempfile.TemporaryDirectory() as tmp:
            site = pathlib.Path(tmp)
            endpoint = site / 'api/v1/registrations.php'
            endpoint.parent.mkdir(parents=True)
            shutil.copy(ROOT / 'api/v1/registrations.php', endpoint)
            for method, query in [('GET', 'registration_id=PRIVATE'), ('GET', 'route=relay'),
                                  ('POST', 'route=relay'), ('OPTIONS', ''), ('HEAD', '')]:
                with self.subTest(method=method, query=query):
                    script = """
                        $_SERVER['REQUEST_METHOD']=$argv[1];
                        $_SERVER['HTTPS']='on';
                        $_SERVER['HTTP_AUTHORIZATION']='Bearer '.str_repeat('x',42);
                        parse_str($argv[2], $_GET);
                        register_shutdown_function(function(){echo http_response_code();});
                        require 'api/v1/registrations.php';echo 'continued';
                    """
                    result = subprocess.run(['php','-r',script,method,query], cwd=site, capture_output=True)
                    self.assertEqual((result.returncode,result.stdout,result.stderr), (0,b'410',b''))
            self.assertFalse((site/'private').exists())

    def test_retired_worker(self):
        for name in ('integration_worker.php','delivery.php','webhook_guide.php'):
            path=ROOT/name
            if path.exists():
                self.assertNotRegex(path.read_text(),r'curl_exec|integration_queue|X-Arashi-Signature')