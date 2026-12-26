import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


class RetiredKeyControls(unittest.TestCase):
    def test_inert_include(self):
        code = "require 'key_controls.php';echo (int)function_exists('key_controls');"
        self.assertEqual(subprocess.check_output(['php','-r',code], cwd=ROOT), b'0')
