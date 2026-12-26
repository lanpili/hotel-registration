import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


class RetiredBotStorage(unittest.TestCase):
    def test_inert_include(self):
        code = "require 'bot_key.php';echo (int)(function_exists('bot_rotate') || function_exists('bot_hash') || function_exists('bot_issue_locked'));"
        self.assertEqual(subprocess.check_output(['php','-r',code], cwd=ROOT), b'0')
