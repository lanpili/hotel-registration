import unittest
import test_desk


class RetiredKeys(unittest.TestCase):
    setUp = test_desk.Desk.setUp
    php = test_desk.Desk.php
    get = test_desk.Desk.get
    allow_rejection = True

    def test_invitation_revoke_only(self):
        action = 'revoke_invitation_credential'
        post = dict(action=action, csrf='demo', credential_id='1', confirm='1')
        self.db.executescript("""
            INSERT INTO integration_tokens(token_hash,hotel_ids,created_at,revoked_at)
            VALUES('hidden-hash','[1]','first-date',NULL),('old','[2]','old-date','revoked');
        """)
        self.assertNotIn(action, self.get('view=integration'))
        self.get('view=integration', post)
        self.db.executescript("INSERT OR REPLACE INTO settings VALUES('integration_api','1')")
        for change in ({'confirm':''}, {'csrf':'bad'}, {'credential_id':'1x'}, {'credential_id':'01'}, {'credential_id':['1']}):
            self.get('view=integration', {**post, **change})
        page = self.get('view=integration')
        self.assertIn(action, page)
        self.assertIn('first-date', page)
        self.assertNotIn('old-date', page)
        self.assertNotIn('hidden-hash', page)
        self.get('view=integration', post)
        self.assertNotIn(action, self.get('view=integration'))
        self.assertEqual(self.db.execute('SELECT count(*) FROM integration_tokens WHERE revoked_at IS NOT NULL').fetchone(), (2,))

    def test_retired_actions_have_no_handlers(self):
        admin = (self.site/'admin.php').read_text()
        for action in ('integration_token', 'integration_revoke', 'integration_delete_token', 'bot_admin'):
            self.assertNotRegex(admin, rf'\b{action}\b')
        for action in ('bot_issue', 'bot_revoke', 'bot_save', 'integration_token',
                       'integration_revoke', 'integration_delete_token', 'relay_revoke'):
            page = self.get('view=integration', dict(action=action, csrf='demo', token_id=1,
                                                    read_names=1, hotel_ids=[1], scopes=['read']))
            self.assertNotIn('API Token:', page)
            self.assertNotIn('id="module-bot"', page)
            self.assertNotIn('id="legacy-read-keys"', page)
