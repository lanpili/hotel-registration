import hashlib
import hmac
import subprocess

import test_guest
import test_guest_links


class DirectBoundary(test_guest.Site):
    def test_former_signature_is_not_a_valid_scope(self):
        test_guest_links.GuestLinks.link(self)
        hotel, revision = self.db.execute('SELECT hotel_id,revision FROM invitations WHERE id=42').fetchone()
        secret = (self.root/'private/registration-form.key').read_bytes().strip()
        payload = '\n'.join(['hotel-registration-v3', 'registration', self.token['reference'], str(hotel),
                             self.token['form_issued_at'], 'invitation', '42', str(revision), 'direct', 'ABC123'])
        signature = hmac.new(secret, payload.encode(), hashlib.sha256).hexdigest()
        data = dict(self.data, form_signature=signature, arrival='2027-01-08T16:00', departure='2027-01-11T11:00')
        for extra in [{'o':'ABC123'}, {}, {'r':self.r}]:
            self.assertFalse(self.post(dict(data, **extra), test_guest.PDF)[1]['ok'])
        self.assertEqual(self.db.execute('SELECT count(*) FROM bookings').fetchone()[0], 0)
        accepted = subprocess.check_output(['php', '-r', """
            require 'app.php';
            echo (int)valid_registration_form_token($argv[1], (int)$argv[2], (int)$argv[3], $argv[4],
                null, invitation_resolve($argv[5]), 'ABC123');
        """, self.token['reference'], str(hotel), self.token['form_issued_at'], signature, self.r], cwd=self.root)
        self.assertEqual(accepted, b'0')
