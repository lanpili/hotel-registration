import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


class RetiredKeyDisplay(unittest.TestCase):
    def test_inert_include(self):
        code = "require 'key_display.php';echo (int)(function_exists('key_save') || function_exists('key_verified'));"
        self.assertEqual(subprocess.check_output(['php','-r',code], cwd=ROOT), b'0')

    def test_reveal_gone(self):
        code = "register_shutdown_function(function(){echo http_response_code();});require 'key_reveal.php';"
        self.assertEqual(subprocess.check_output(['php','-r',code], cwd=ROOT), b'410')
