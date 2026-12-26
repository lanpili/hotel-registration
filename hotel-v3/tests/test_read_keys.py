import concurrent.futures
import unittest
import os
import tempfile
from unittest.mock import patch
import test_desk


class ReadKeys(unittest.TestCase):
    def setUp(self):
        env = patch.dict(os.environ, ARASHI_SECRET_DIR='')
        env.start()
        self.addCleanup(env.stop)
        test_desk.Desk.setUp(self)

    php = test_desk.Desk.php
    get = test_desk.Desk.get
    allow_rejection = True

    def issue(self, ids, session='desk'):
        return self.php("session_id('%s');$_SERVER['HTTPS']='on';$_SERVER['REQUEST_METHOD']='POST';"
                        "$_GET=['view'=>'integration'];$_POST=['csrf'=>'demo','read_names'=>1,"
                        "'hotel_ids'=>%s,'action'=>'integration_token'];require 'admin.php';" % (session, ids))

    def active(self):
        return self.db.execute('select hotel_ids from integration_tokens where revoked_at is null order by id').fetchall()

    def test_global_key_blocks_legacy_route(self):
        with tempfile.TemporaryDirectory() as path, patch.dict(os.environ, ARASHI_SECRET_DIR=path):
            view = 'view=integration'
            post = dict(action='bot_issue', csrf='demo', scopes=['read'])
            self.get(view, dict(post, csrf='wrong'))
            self.php("$_SERVER['REQUEST_METHOD']='POST';$_POST=['action'=>'bot_issue','csrf'=>'demo'];require 'admin.php';")
            page = self.get(view)
            self.assertEqual(page.count('id="module-bot"'), 1)
            self.assertLess(page.index('id="module-bot"'), page.index('id="module-relay"'))
            self.assertIn('value="bot_issue"',page)
            self.get(view, post)
            page = self.issue([1])
            self.assertIn('value="bot_revoke"',page)
            self.assertEqual(self.active(), [])

    def test_legacy_overlap(self):
        self.db.executescript("""insert into integration_tokens(token_hash,hotel_ids,created_at,read_names)
            values ('a','[1,2]','',1),('b','[1]','',1);""")
        for lang in ('en','ja','zh'):
            page = self.get('view=integration&lang='+lang)
            self.assertFalse('value="integration_token"' in page)
            self.assertEqual(page.count('value="integration_revoke"'), 2)
            for term in ('guest_names','declared_guest_count','check_in','</code></pre>'):
                self.assertIn(term,page)
        self.issue([1])
        self.assertEqual(len(self.active()), 2)
        for i in (1,2):
            self.get('view=integration',dict(action='integration_revoke',token_id=i,csrf='demo'))
            self.issue([1])
            self.assertEqual(self.active(), [('[1]',)])
        self.assertEqual(self.db.execute('select count(*) from integration_tokens').fetchone(), (3,))

    def test_concurrent(self):
        self.php("session_id('other');require 'app.php';$_SESSION=['admin_id'=>1,'auth_stamp'=>'example','csrf'=>'demo'];")
        with concurrent.futures.ThreadPoolExecutor(2) as pool:
            list(pool.map(self.issue, [[1],[1]], ['desk','other']))
        self.assertEqual(self.active(), [('[1]',)])
        self.issue([1,2])
        self.assertEqual(self.active(), [('[1]',)])
        self.issue([2])
        self.assertEqual(len(self.active()), 2)


if __name__ == '__main__':
    unittest.main()
