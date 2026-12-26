"""Restore exercises use only the disposable PHP installation in test_backup."""
import json
import sqlite3
import unittest
import zipfile

if __package__:
    from . import test_backup
else:
    import test_backup


class InviteBackup(unittest.TestCase):
    setUp = test_backup.Backup.setUp
    php = test_backup.Backup.php
    make = test_backup.Backup.make
    restore = test_backup.Backup.restore

    def link(self):
        self.db.executescript("""
            INSERT INTO invitations(id,hotel_id,source,order_id,token,arrival,departure,guest_count,expires_at)
                VALUES(42,1,'demo','original','secretABCdef1234','2027-03-03','2027-03-05',2,1900000000);
            UPDATE bookings SET invitation_id=42,arrival='2027-03-03',departure='2027-03-05';
        """)

    def test_backup_does_not_export_guest_capabilities(self):
        self.link()
        with zipfile.ZipFile(self.make()) as z:
            for name in z.namelist():
                self.assertFalse(b'secretABCdef1234' in z.read(name), name)
        self.assertEqual(self.db.execute('SELECT token FROM invitations').fetchone(), ('secretABCdef1234',))

    def test_restore_reissues_links_even_for_reused_ids_and_repeat_restore(self):
        self.link()
        archive = self.make()
        # Even a supplied snapshot containing valid-looking tokens is untrusted.
        with zipfile.ZipFile(archive) as z:
            manifest = z.read('manifest.json')
        self.db.executescript("""
            INSERT INTO invitations(id,hotel_id,source,order_id,token,arrival,departure,guest_count,status,expires_at)
                VALUES(43,1,'demo','cancelled','cancelledABC1234','2027-03-03','2027-03-05',2,'cancelled',1900000000);
        """)
        with zipfile.ZipFile(archive, 'w') as z:
            z.writestr('manifest.json', manifest)
            # Simulate a valid backup schema with adversarial token values;
            # the local-only sync queue is never part of that schema.
            snapshot=self.private/'untrusted.sqlite'
            out=sqlite3.connect(snapshot)
            try:
                self.db.backup(out)
                out.execute('DROP TABLE IF EXISTS hostex_dirty')
            finally:
                out.close()
            z.write(snapshot, 'hotel.sqlite')
        self.db.executescript("""
            UPDATE invitations SET order_id='other', token='differentABC1234' WHERE id=42;
        """)
        seen = {'secretABCdef1234', 'differentABC1234'}
        for _ in range(2):
            self.assertEqual(self.restore(archive), 'ok')
            token, order, status = self.db.execute("""
                SELECT i.token,i.order_id,i.status FROM invitations i
                JOIN bookings b ON b.invitation_id=i.id WHERE b.id=1
            """).fetchone()
            self.assertEqual((order, status), ('original', 'active'))
            self.assertRegex(token, r'^[A-Za-z0-9_-]{16}$')
            self.assertNotIn(token, seen)
            cancelled, = self.db.execute("SELECT token FROM invitations WHERE status='cancelled'").fetchone()
            self.assertNotEqual(cancelled, 'cancelledABC1234')
            candidates = json.dumps([token, cancelled, *sorted(seen)])
            resolved = self.php(f'foreach({candidates} as $t) echo (int)(invitation_resolve($t)!==null);')
            self.assertEqual(resolved, '1' + '0' * (len(seen) + 1))
            seen.add(token)
        for safety in (self.private/'backups').glob('before-restore-*.zip'):
            with zipfile.ZipFile(safety) as z:
                snapshot = z.read('hotel.sqlite')
                self.assertFalse(any(token.encode() in snapshot for token in seen))

    def test_pre_invitation_backup_does_not_adopt_live_links(self):
        archive = self.make()
        old = self.root/'legacy.sqlite'
        with zipfile.ZipFile(archive) as z:
            manifest = json.loads(z.read('manifest.json'))
            old.write_bytes(z.read('hotel.sqlite'))
        db = sqlite3.connect(old)
        try:
            test_backup.downgrade_to_schema_three(db)
        finally:
            db.close()
        manifest['schema_version'] = 3
        with zipfile.ZipFile(archive, 'w') as z:
            z.writestr('manifest.json', json.dumps(manifest))
            z.write(old, 'hotel.sqlite')
        self.link()
        self.assertEqual(self.restore(archive), 'ok')
        self.assertEqual(self.db.execute('SELECT * FROM invitations').fetchall(), [])
        self.assertEqual(self.db.execute('SELECT invitation_id FROM bookings').fetchall(), [(None,)])

    def test_restore_warning(self):
        for lang, text in [('en', 'invitation links'), ('ja', '招待リンク'), ('zh', '邀请链接')]:
            self.assertIn(text, self.php(f'$lang="{lang}";backup_panel();'))

    def test_schema_four_round_trip(self):
        archive = self.make()
        self.assertNotEqual(archive, 'blocked')
        with zipfile.ZipFile(archive) as z:
            self.assertEqual(json.loads(z.read('manifest.json'))['schema_version'], 5)
        self.db.executescript("UPDATE settings SET value='Changed';")
        self.assertEqual(self.restore(archive), 'ok')
        self.assertEqual(self.db.execute('SELECT value FROM settings').fetchone(), ('Original',))
        self.assertEqual(self.db.execute('PRAGMA foreign_key_check').fetchall(), [])


if __name__ == '__main__':
    unittest.main()
