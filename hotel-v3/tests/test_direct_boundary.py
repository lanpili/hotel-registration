import json, re
from urllib.request import urlopen
import test_guest

class DirectBoundary(test_guest.Site):
    def test_actual_resolver_form_and_post(self):
        # Replace only remote transport and config in the disposable site.
        (self.root/'hostex.php').write_text('''<?php
function hx_dir(bool $create){return PRIVATE_DIR;}
function hx_config():array{return ['direct'=>true,'enabled'=>false,'mapping'=>[45=>1],'base_url'=>'https://site.invalid/','token'=>'fixture'];}
function hx_api(string $method,string $path,array $params=[]):array{
 file_put_contents(__DIR__.'/calls.log',$method.' '.$path."\\n",FILE_APPEND);
 if($method!=='GET'||$path!=='reservations'||($params['reservation_code']??'')!=='9-1234567890-abcdefghij')throw new RuntimeException();
 return ['total'=>1,'reservations'=>[json_decode(file_get_contents(__DIR__.'/order.json'),true)]];
}''')
        order=dict(status='accepted',reservation_code='9-1234567890-abcdefghij',stay_code='9-1234567890_1-abcdefghij',property_id=45,number_of_guests=2,check_in_date='2099-01-02',check_out_date='2099-01-04')
        remote=self.root/'order.json'
        remote.write_text(json.dumps(order))
        with urlopen(self.url+'index.php?lang=en&o='+order['reservation_code']) as page:
            doc=page.read().decode()
            self.assertIn('2099-01-02T16:00',doc)
            self.assertEqual(page.headers.get('Referrer-Policy'),'no-referrer')
        fields=dict(re.findall(r'name="(reference|form_issued_at|form_signature|o)" value="([a-zA-Z0-9_-]+)"',doc))
        data=dict(self.data,**fields)
        data.update(arrival='2099-01-02T16:00',departure='2099-01-04T11:00')
        self.assertEqual(data['o'],order['reservation_code'])
        remote.write_text(json.dumps(dict(order,status='cancelled')))
        self.assertFalse(self.post(data,test_guest.PDF)[1]['ok'])
        self.assertEqual(self.db.execute('SELECT count(*) FROM bookings').fetchone()[0],0)
        calls=(self.root/'calls.log').read_text().splitlines()
        self.assertGreaterEqual(len(calls),2)
        self.assertEqual(set(calls),{'GET reservations'})
