"""Retired order links must never reach a resolver or a fallback form."""
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import urlopen

import test_guest
import test_guest_links


class DirectGuest(test_guest.Site):
    def setUp(self):
        super().setUp()
        test_guest_links.GuestLinks.link(self)
        (self.root/'hostex_direct.php').write_text("<?php file_put_contents(__DIR__.'/calls', 'loaded');")

    def tearDown(self):
        self.assertFalse((self.root/'calls').exists())
        self.assertEqual(self.db.execute('SELECT count(*) FROM bookings').fetchone()[0], 0)

    def test_retired_query(self):
        for param in ['o', 'o=', 'o=ABC123', 'o[]=ABC123', 'o=bad&o=ABC123',
                      'o=&r='+self.r, 'o=&demo=x', 'o=&hotel=one']:
            with self.subTest(param=param), self.assertRaises(HTTPError) as error:
                urlopen(self.url+'?'+param)
            with error.exception as response:
                self.assertEqual(response.code, 410)
                self.assertEqual(response.headers['Referrer-Policy'], 'no-referrer')
                self.assertIn('no-store', response.headers['Cache-Control'])
                self.assertNotIn(b'<form', response.read())

    def test_retired_post(self):
        for extra in [{'o':''}, {'o[]':'ABC'}, {'o':'ABC123'}, {'o':'','r':self.r}, {'o':'','demo':'x'}]:
            with self.subTest(extra=extra):
                code, body = self.post(dict(self.data, **extra), test_guest.PDF)
                self.assertEqual(code, 410)
                self.assertFalse(body['ok'])
        with self.assertRaises(HTTPError) as error:
            urlopen(self.url+'submit.php?o=', urlencode(dict(self.token, action='status')).encode())
        self.assertEqual(error.exception.code, 410)
        error.exception.close()
