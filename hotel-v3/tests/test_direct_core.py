import subprocess
import unittest

import test_guest


class RetiredDirect(unittest.TestCase):
    def test_ota_placeholder_is_inert(self):
        result = subprocess.check_output(['php', '-r', """
            require 'hostex_direct.php';
            echo count(get_defined_functions()['user']);
        """], cwd=test_guest.ROOT)
        self.assertEqual(result, b'0')

    def test_receipts_do_not_forward_order_codes(self):
        self.assertNotIn('form.elements.o', (test_guest.ROOT/'assets/guest.js').read_text())
