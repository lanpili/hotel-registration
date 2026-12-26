"""Historical date filters must not resurrect the external registration API."""
import shutil
from urllib.error import HTTPError
from urllib.request import Request, urlopen
import test_guest


class RetiredTimeFilters(test_guest.Site):
    def test_no_date_query_returns_guest_data_or_starts_a_session(self):
        shutil.copytree(test_guest.ROOT/'api', self.root/'api')
        for query in ('updated_since=2027-01-01T00:00:00Z', 'check_in=2027-02-30',
                      'check_in=2027-01-01&check_out=2027-01-03'):
            with self.subTest(query=query):
                request = Request(self.url+'api/v1/registrations.php?hotel_id=1&'+query)
                with self.assertRaises(HTTPError) as gone:
                    urlopen(request, timeout=5)
                with gone.exception as response:
                    self.assertEqual(response.code, 410)
                    self.assertEqual(response.read(), b'')
                    self.assertEqual(response.headers.get('Cache-Control'), 'no-store')
                    self.assertNotIn('Set-Cookie', response.headers)
                    self.assertNotIn('WWW-Authenticate', response.headers)
