import subprocess,unittest
from pathlib import Path

class Retired(unittest.TestCase):
    def test_closed(self):
        for file in ('attendance.php','attendance_api.php'):
            result=subprocess.check_output(['php','-r',"require '"+file+"';echo http_response_code();"],cwd=Path(__file__).resolve().parents[1],text=True)
            self.assertEqual(result,'410')
