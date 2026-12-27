"""Old test links must not fall through to a real guest entry after an update."""
from urllib.error import HTTPError
from urllib.request import urlopen
from test_guest import Site


class RetiredSandbox(Site):
    def test_old_entry_points_are_inert(self):
        before=list(self.db.iterdump())
        for path in ('sandbox.php','sandbox_panel.php','index.php?hotel=one&demo=',
                     'index.php?demo=1234567890123456&r=other','submit.php?demo=old'):
            with self.assertRaises(HTTPError) as error:
                urlopen(self.url+path)
            with error.exception as response:
                self.assertEqual(response.code,410,path)
        status,result=self.post(dict(self.data,demo='obsolete'))
        self.assertEqual(status,410)
        self.assertFalse(result['ok'])
        self.assertEqual(list(self.db.iterdump()),before)
