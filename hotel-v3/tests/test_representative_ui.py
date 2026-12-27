"""Representative registration through the real form, using disposable stays only."""
import os
import unittest

import test_guest
import test_guest_links


@unittest.skipUnless(test_guest.sync_playwright, 'Install Playwright and Chromium')
class RepresentativeUI(test_guest.Site):
    def setUp(self):
        super().setUp()
        test_guest_links.GuestLinks.link(self)
        self.db.executescript("""
            UPDATE invitations SET party_mode=1, arrival='2037-01-08', departure='2037-01-11'
            WHERE id=42;
        """)
        pw = test_guest.sync_playwright().start()
        self.addCleanup(pw.stop)
        self.browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM'))
        self.addCleanup(self.browser.close)
        self.errors = []
        self.dialogs = []
        self.confirm = True
        self.addCleanup(self.assertEqual, self.errors, [])

    def open_form(self, width=390, lang='en', context=None):
        context = context or self.browser.new_context(viewport={'width': width, 'height': 844})
        p = context.new_page()
        p.set_default_timeout(3500)
        p.on('pageerror', lambda error: self.errors.append(str(error)))

        def answer(dialog):
            self.dialogs.append(dialog.message)
            dialog.accept() if self.confirm else dialog.dismiss()
        p.on('dialog', answer)
        response = p.goto(self.link_url.replace('lang=en', 'lang='+lang))
        self.assertEqual(response.status, 200)
        self.assertIn('no-store', response.headers['cache-control'])
        self.assertNotIn('DO-NOT-SHOW', response.text())
        return p

    def test_mobile_advance_after_edit_not_mid_typing(self):
        for code in ('en', 'zh', 'zh-TW', 'ko', 'ja'):
            p = self.open_form(width=320, lang=code)
            self.fill_guest(p, 0, next_place='')
            last = p.locator('[name="guests[0][next_place]"]')
            last.press_sequentially('Next town')
            self.assertEqual(last.input_value(), 'Next town')
            self.assertTrue(last.is_visible())
            last.blur()
            p.wait_for_selector('.guest-card:nth-child(2)[open]', timeout=1200)
            self.assertFalse(last.is_visible())
            p.click('.guest-card:first-child summary')
            last.fill('Correction')
            p.click('[name="guests[0][contact]"]')
            self.assertTrue(last.is_visible())
            p.click('#submitButton')
            self.assertEqual(p.evaluate('document.activeElement.name'), 'guests[1][passport_mode]')
            p.context.close()

    def test_mobile_leave_guard(self):
        p = self.open_form()
        guard = "!window.dispatchEvent(new Event('beforeunload',{cancelable:true}))"
        self.assertFalse(p.evaluate(guard))
        p.fill('[name=remarks]', 'Synthetic edit')
        self.assertTrue(p.evaluate(guard))
        self.save(p)
        self.assertFalse(self.dialogs)
        self.assertFalse(p.evaluate(guard))
        p.select_option('[name="guests[0][passport_mode]"]', 'copy')
        self.attach(p, 0)
        self.assertTrue(p.evaluate(guard))
        p.fill('[name="guests[0][name]"]', 'Synthetic')
        self.save(p)
        self.assertFalse(self.dialogs)
        self.assertFalse(p.evaluate(guard))

    def test_mobile_photo_transfer(self):
        p = self.open_form(width=320)
        p.fill('[name="guests[0][name]"]', 'Synthetic')
        p.select_option('[name="guests[0][passport_mode]"]', 'copy')
        p.evaluate("""async()=>{
            const canvas=document.createElement('canvas');
            canvas.width=canvas.height=1100;
            const ctx=canvas.getContext('2d'), pixels=ctx.createImageData(1100,1100);
            for(let i=0;i<pixels.data.length;i++)pixels.data[i]=Math.random()*256;
            ctx.putImageData(pixels,0,0);
            const blob=await new Promise(resolve=>canvas.toBlob(resolve));
            if(blob.size<=uploadLimits.image)throw Error('test image too small');
            const dt=new DataTransfer();
            dt.items.add(new File([blob],'synthetic.png',{type:'image/png'}));
            const input=document.querySelector('input[type=file]');
            input.files=dt.files;
            input.dispatchEvent(new Event('change',{bubbles:true}));
        }""")
        p.wait_for_selector('.file-preview img')
        self.assertTrue(p.evaluate('cards[0].uploads.files()[0].size<=uploadLimits.image'))
        events = []
        p.on('console', lambda msg: events.append(msg.text) if msg.text=='measured' else None)
        p.evaluate("""()=>{
            const send=XMLHttpRequest.prototype.send;
            XMLHttpRequest.prototype.send=function(data){
                this.upload.addEventListener('progress',e=>{
                    const meter=document.querySelector('.submit-bar progress');
                    if(e.loaded && meter?.offsetHeight && meter.value===e.loaded && meter.max===e.total)
                        console.log('measured');
                });
                return send.call(this,data);
            };
        }""")
        self.save(p)
        self.assertIn('measured', events)
        self.assertTrue(p.is_visible('.saved-files'))

    def test_mobile_next_summary_tap_and_resume(self):
        p = self.open_form(width=320)
        self.fill_guest(p, 0, next_place='')
        p.fill('[name="guests[0][next_place]"]', 'Town')
        p.click('.guest-card:last-child summary')
        self.assertTrue(p.is_visible('[name="guests[1][name]"]'))
        self.assertFalse(p.is_visible('[name="guests[0][name]"]'))
        self.save(p)
        self.assertTrue(p.is_visible('[name="guests[1][name]"]'))
        self.assertFalse(p.is_visible('[name="guests[0][name]"]'))

    def test_mobile_optional_correction_and_cancelled_reload(self):
        context = self.browser.new_context(viewport={'width': 360, 'height': 740},
                                           is_mobile=True, has_touch=True)
        p = self.open_form(context=context)
        data = dict(self.data, action='party_save', remarks='', arrival='2037-01-09T13:17',
                    departure='2037-01-11T11:00')
        for key in (*self.token, 'r', 'party_version'):
            data[key] = p.input_value(f'[name="{key}"]')
        data['guests[0][passport]'] = 'SYNTHETIC999'
        self.assertEqual(self.post(data, test_guest.PDF)[0], 200)
        p.reload()
        p.select_option('[name=guest_count]', '2')
        last = p.locator('[name="guests[0][next_place]"]')
        last.fill('')
        last.press_sequentially('New place')
        optional = p.locator('[name="guests[0][passport]"]')
        optional.tap()
        optional.press_sequentially('TEST888')
        self.assertEqual(optional.input_value(), 'TEST888')
        self.confirm = False
        with p.expect_event('dialog') as dialog:
            p.evaluate('setTimeout(() => location.reload(), 0)')
        self.assertEqual(dialog.value.type, 'beforeunload')
        self.assertEqual(optional.input_value(), 'TEST888')
        optional.blur()
        p.wait_for_selector('.guest-card:nth-child(2)[open]')
        self.assertFalse(optional.is_visible())

    def test_party_prefill_private_notice_and_adjustable_total(self):
        for code, children, anyone in [('en', 'children', 'Anyone'), ('zh', '儿童', '任何人'),
                                      ('zh-TW', '兒童', '任何人'), ('ja', 'お子様', '誰でも'),
                                      ('ko', '어린이', '누구나')]:
            with self.subTest(lang=code):
                p = self.open_form(lang=code)
                self.assertEqual(p.locator('[name=party_version]').count(), 1)
                self.assertIn(children, p.inner_text('.hero'))
                self.assertIn(anyone, p.inner_text('#draftBox'))
                self.assertEqual(p.locator('#clearDraft, #saveFiles, [name$="[passport]"]').count(), 0)
                self.assertEqual(p.input_value('[name=arrival]'), '2037-01-08T16:00')
                self.assertEqual(p.input_value('[name=departure]'), '2037-01-11T11:00')
                self.assertEqual(p.input_value('[name=guest_count]'), '2')
                self.assertEqual(p.locator('[name=guest_count] option').count(), 10)
                self.assertEqual(p.locator('.guest-card').count(), 2)
                p.select_option('[name=guest_count]', '10')
                self.assertEqual(p.locator('.guest-card:visible').count(), 10)
                p.select_option('[name=guest_count]', '1')
                self.assertEqual(p.locator('.guest-card:visible').count(), 1)
                p.context.close()

    def save(self, p):
        self.assertTrue(p.is_visible('#saveParty'))
        version = int(p.input_value('[name=party_version]'))
        with p.expect_navigation(), p.expect_response('**/submit.php') as response:
            p.click('#saveParty')
        self.assertEqual(response.value.status, 200)
        self.assertGreater(int(p.input_value('[name=party_version]')), version)
        self.assertTrue(p.is_enabled('#saveParty'))

    def test_save_partial_and_resume_without_browser_storage(self):
        p = self.open_form()
        marker = 'Synthetic </script><script>window.untrusted=1</script>'
        p.fill('[name=remarks]', 'Draft only')
        p.fill('[name=arrival]', '2037-01-09T13:17')
        p.select_option('[name=guest_count]', '3')
        p.fill('[name="guests[0][name]"]', marker)
        p.fill('[name="guests[0][age]"]', '0')
        self.save(p)
        self.assertIn('saved', p.inner_text('#draftStatus').lower())
        self.assertFalse(p.is_visible('#success'))
        self.assertEqual(p.evaluate('[localStorage.length,sessionStorage.length]'), [0, 0])
        self.assertEqual(p.evaluate('indexedDB.databases()'), [])
        other = self.open_form(width=1280)
        self.assertIsNone(other.evaluate('window.untrusted'))
        self.assertEqual(other.input_value('[name=remarks]'), 'Draft only')
        self.assertEqual(other.input_value('[name=arrival]'), '2037-01-09T13:17')
        self.assertEqual(other.input_value('[name=guest_count]'), '3')
        self.assertEqual(other.input_value('[name="guests[0][name]"]'), marker)
        self.assertEqual(other.input_value('[name="guests[0][age]"]'), '0')
        self.assertEqual(other.input_value('[name="guests[1][age]"]'), '')
        other.fill('[name="guests[1][name]"]', 'Second synthetic guest')
        self.save(other)
        p.reload()
        self.assertEqual(p.input_value('[name="guests[1][name]"]'), 'Second synthetic guest')
        p.goto(self.page_url)
        self.assertEqual(p.input_value('[name=remarks]'), '')
        self.assertEqual(p.locator('#saveParty, [name=party_version]').count(), 0)
        self.assertNotIn('Second synthetic guest', p.content())

    def fill_guest(self, p, index, **values):
        card = p.locator('.guest-card').nth(index)
        if not card.evaluate('el => el.open'):
            card.locator('summary').click()
        person = dict(test_guest.PERSON, passport_mode='domestic')
        for key, value in {**person, **values}.items():
            field = p.locator(f'[name="guests[{index}][{key}]"]')
            if key in ('passport_mode', 'sex'):
                field.select_option(value)
            else:
                field.fill(value)

    def test_final_requires_confirmation_clears_details_and_locks(self):
        p = self.open_form()
        p.select_option('[name=guest_count]', '1')
        self.fill_guest(p, 0)
        p.fill('[name=remarks]', 'Synthetic stay note')
        self.save(p)
        other = self.open_form(width=1280)
        self.confirm = False
        other.click('#submitButton')
        self.assertIn('1', self.dialogs[-1])
        self.assertIn('cannot edit', self.dialogs[-1])
        self.assertTrue(other.is_visible('#registration'))
        self.confirm = True
        with other.expect_response('**/submit.php') as request:
            other.click('#submitButton')
        self.assertEqual(request.value.status, 200)
        other.wait_for_selector('#successReference')
        self.assertTrue(other.inner_text('#successReference'))
        self.assertEqual(other.locator('#success a, #registration, input, textarea, #guestTemplate').count(), 0)
        self.assertEqual(other.evaluate('[cards.length, form.elements.length, guestList.childElementCount]'), [0, 0, 0])
        for marker in ('Demo One', 'Synthetic stay note', 'Demo Phone'):
            self.assertNotIn(marker, other.content())
        for page in (p, other, self.open_form()):
            result = page.reload()
            self.assertEqual(page.locator('form, input, #saveParty, #success a').count(), 0)
            self.assertIn('1', page.inner_text('#partyProgress'))
            self.assertIn('registered', page.inner_text('#partyProgress'))
            for marker in ('Demo One', 'Synthetic stay note', 'Demo Phone', 'form_signature', 'guest.js?'):
                self.assertNotIn(marker, result.text())

    def attach(self, p, index, name='sample-A.pdf'):
        card = p.locator('.guest-card').nth(index)
        if not card.evaluate('el => el.open'):
            card.locator('summary').click()
        card.locator('input[type=file]').set_input_files(dict(
            name=name, mimeType='application/pdf', buffer=test_guest.PDF + name.encode()))
        card.locator('.file-preview').last.wait_for()

    def test_saved_evidence_is_position_locked_append_only_and_counts_for_final(self):
        p = self.open_form(width=1280)
        self.fill_guest(p, 0)
        self.fill_guest(p, 1, name='Synthetic child', age='7', passport_mode='copy')
        self.attach(p, 1)
        self.save(p)
        p = self.open_form(width=1280)
        self.assertTrue(p.is_disabled('[name=guest_count] option[value="1"]'))
        self.assertTrue(p.is_disabled('[name="guests[1][passport_mode]"]'))
        self.assertEqual(p.input_value('[name="guests[1][passport_mode]"]'), 'copy')
        self.assertIn('1', p.inner_text('.saved-files:visible'))
        self.assertIn('2/2', p.inner_text('#guestProgress'))
        self.assertNotIn('sample-A.pdf', p.content())
        self.assertEqual(p.locator('.file-preview, .guest-documents a, .guest-documents img').count(), 0)
        p.select_option('[name=guest_count]', '4')
        p.select_option('[name=guest_count]', '2')
        self.assertTrue(p.is_disabled('[name="guests[1][passport_mode]"]'))
        self.attach(p, 1, 'sample-B.pdf')
        p.click('.file-preview button')
        self.assertIn('1', p.inner_text('.saved-files:visible'))
        self.assertEqual(p.locator('.file-preview').count(), 0)
        self.attach(p, 1, 'sample-B.pdf')
        self.save(p)
        self.assertIn('2', p.inner_text('.saved-files:visible'))
        self.assertNotIn('sample-B.pdf', p.content())
        self.assertEqual(p.locator('.file-preview').count(), 0)
        p.click('#submitButton')
        p.wait_for_selector('#successReference')

    def test_duplicate_warning_and_confirm_before_dropping_people(self):
        p = self.open_form(width=1280)
        self.fill_guest(p, 0)
        self.fill_guest(p, 1, name='DEMO   one')
        self.assertTrue(p.is_visible('#duplicateWarning'))
        self.confirm = False
        p.click('#submitButton')
        self.assertIn('same name', self.dialogs[-1])
        p.select_option('[name=guest_count]', '1')
        self.assertIn('remove', self.dialogs[-1].lower())
        self.assertEqual(p.input_value('[name=guest_count]'), '2')
        self.assertEqual(p.input_value('[name="guests[1][name]"]'), 'DEMO   one')
        p.fill('[name="guests[1][name]"]', 'Different Name')
        self.assertTrue(p.is_hidden('#duplicateWarning'))
        self.confirm = True
        p.select_option('[name=guest_count]', '1')
        self.assertEqual(p.locator('.guest-card').count(), 1)
        p.select_option('[name=guest_count]', '2')
        self.assertEqual(p.input_value('[name="guests[1][name]"]'), '')

    def test_switch_language_saves_only_with_consent_including_local_documents(self):
        p = self.open_form()
        p.fill('[name="guests[0][name]"]', 'Synthetic saved name')
        p.select_option('[name="guests[0][passport_mode]"]', 'copy')
        self.attach(p, 0)
        target = p.locator('.languages a', has_text='日本語')
        self.confirm = False
        target.click()
        self.assertTrue(self.dialogs)
        self.assertIn('save', self.dialogs[-1].lower())
        self.assertIn('documents', self.dialogs[-1].lower())
        self.assertEqual(p.input_value('[name=lang]'), 'en')
        self.assertEqual(p.locator('.file-preview').count(), 1)
        self.assertEqual(self.open_form().input_value('[name="guests[0][name]"]'), '')
        self.confirm = True
        with p.expect_navigation():
            target.click()
        self.assertEqual(p.input_value('[name=lang]'), 'ja')
        self.assertIn('保存済み', p.inner_text('#draftStatus'))
        self.assertEqual(p.input_value('[name="guests[0][name]"]'), 'Synthetic saved name')
        self.assertIn('1', p.inner_text('.saved-files:visible'))
        version = p.input_value('[name=party_version]')
        with p.expect_navigation():
            p.locator('.languages a', has_text='한국어').click()
        self.assertEqual(p.input_value('[name=lang]'), 'ko')
        self.assertEqual(p.input_value('[name=party_version]'), version)
        self.assertIn('저장', p.inner_text('#saveParty'))
        self.assertEqual(len(self.dialogs), 2)

    def test_draft_does_not_skip_failed_upload_or_silently_drop_selection(self):
        p = self.open_form()
        mode = p.locator('[name="guests[0][passport_mode]"]')
        mode.select_option('copy')
        p.locator('input[type=file]').first.set_input_files(dict(name='bad.txt', mimeType='text/plain', buffer=b'test'))
        p.wait_for_selector('.failed-file')
        version = p.input_value('[name=party_version]')
        p.click('#saveParty')
        self.assertTrue(p.is_visible('[aria-invalid]'))
        self.assertEqual(p.input_value('[name=party_version]'), version)
        p.click('.file-preview button')
        self.attach(p, 0)
        self.confirm = False
        mode.select_option('domestic')
        self.assertEqual(mode.input_value(), 'copy')
        self.assertTrue(p.is_visible('.file-preview'))
        self.confirm = True
        mode.select_option('domestic')
        mode.select_option('copy')
        self.assertEqual(p.locator('.file-preview').count(), 0)
        self.attach(p, 0)
        p.evaluate('uploadLimits.total = 1')
        p.click('#saveParty')
        self.assertTrue(p.is_visible('[aria-invalid]'))
        self.assertEqual(p.input_value('[name=party_version]'), version)

    def test_only_existing_passport_offers_a_blank_correction_with_masked_hint(self):
        p = self.open_form()
        self.assertEqual(p.locator('[name$="[passport]"]').count(), 0)
        # Simulate a previously supplied number via a signed synthetic draft.
        data = dict(self.data, action='party_save', remarks='', arrival='2037-01-09T13:17', departure='2037-01-11T11:00')
        for key in (*self.token, 'r', 'party_version'):
            data[key] = p.input_value(f'[name="{key}"]')
        data['guests[0][passport]'] = 'SYNTHETIC999'
        status, result = self.post(data, test_guest.PDF)
        self.assertEqual(status, 200)
        self.assertNotIn('SYNTHETIC999', str(result))
        result = p.reload()
        self.assertNotIn('SYNTHETIC999', result.text())
        field = p.locator('[name="guests[0][passport]"]')
        self.assertTrue(field.is_visible())
        self.assertEqual(field.input_value(), '')
        self.assertIn('999', p.inner_text('.guest-card'))
        self.save(p)
        self.assertIn('999', p.inner_text('.guest-card'))
        field.fill('UPDATED888')
        with p.expect_navigation() as response:
            p.locator('.languages a', has_text='繁中').click()
        self.assertTrue(field.is_visible())
        self.assertEqual(field.input_value(), '')
        self.assertIn('888', p.inner_text('.guest-card'))
        self.assertNotIn('UPDATED888', response.value.text())
        self.assertEqual(p.evaluate('[localStorage.length,sessionStorage.length]'), [0, 0])
        p.click('#submitButton')
        p.wait_for_selector('#successReference')
        self.assertNotIn('888', p.inner_text('body').split('登記編號')[0])

    def test_mobile_collapse_and_errors_use_the_form_language(self):
        for code, required, age, save in [('en', 'required', '120', 'Save draft'),
                                          ('zh', '必填', '年龄', '保存草稿'),
                                          ('zh-TW', '必填', '年齡', '儲存草稿'),
                                          ('ja', '必須', '年齢', '下書きを保存'),
                                          ('ko', '필수', '나이', '임시 저장')]:
            with self.subTest(lang=code):
                p = self.open_form(width=320, lang=code)
                self.assertEqual(p.locator('.guest-card[open]').count(), 1)
                self.assertEqual(p.inner_text('#saveParty'), save)
                for width in (320, 390, 700, 701, 1280):
                    p.set_viewport_size({'width':width, 'height':844})
                    self.assertTrue(p.evaluate('document.documentElement.scrollWidth <= innerWidth'))
                    for button in ('#saveParty', '#submitButton'):
                        self.assertTrue(p.locator(button).evaluate("""el=>{
                            const r=el.getBoundingClientRect();
                            return r.height>=44 && el.contains(document.elementFromPoint(r.x+r.width/2,r.y+r.height/2));
                        }"""))
                p.set_viewport_size({'width':320, 'height':844})
                self.fill_guest(p, 0, age='121')
                p.click('#submitButton')
                self.assertIn(age, p.inner_text('#feedback'))
                self.assertEqual(p.evaluate('document.activeElement.name'), 'guests[0][age]')
                p.fill('[name="guests[0][age]"]', '34')
                p.click('#submitButton')
                self.assertIn(required, p.inner_text('#feedback'))
                self.assertEqual(p.evaluate('document.activeElement.name'), 'guests[1][passport_mode]')
                self.assertTrue(p.locator('.guest-card').last.evaluate('e => e.open'))
                self.assertFalse(self.dialogs)
                p.context.close()
        p = self.open_form(width=1280)
        self.assertEqual(p.locator('.guest-card[open]').count(), 2)

    def test_stale_tab_and_other_device_cannot_overwrite_a_newer_draft(self):
        a = self.open_form()
        tab = self.open_form(context=a.context)
        other = self.open_form()
        a.fill('[name=remarks]', 'Newest version')
        tab.fill('[name=remarks]', 'Outdated tab')
        other.fill('[name=remarks]', 'Outdated device')
        self.save(a)
        self.assertTrue(tab.is_visible('#feedback'))
        self.assertIn('changed', tab.inner_text('#feedback'))
        self.assertTrue(tab.is_disabled('#saveParty'))
        self.assertTrue(tab.is_disabled('#submitButton'))
        with other.expect_response('**/submit.php') as stale:
            other.click('#saveParty')
        self.assertEqual(stale.value.status, 409)
        other.wait_for_selector('#feedback')
        self.assertIn('changed', other.inner_text('#feedback'))
        self.assertFalse(other.is_visible('#success'))
        with other.expect_navigation():
            other.click('#reloadParty')
        self.assertEqual(other.input_value('[name=remarks]'), 'Newest version')
        a.select_option('[name=guest_count]', '1')
        self.fill_guest(a, 0)
        a.click('#submitButton')
        a.wait_for_selector('#successReference')
        tab.wait_for_selector('#partyProgress:visible')
        self.assertEqual(tab.locator('form').count(), 0)
        self.assertNotIn('Outdated tab', tab.content())

    def test_double_tap_and_parallel_tabs_send_only_one_save(self):
        a = self.open_form()
        b = self.open_form(context=a.context)
        a.fill('[name=remarks]', 'First writer')
        b.fill('[name=remarks]', 'Second writer')
        held = []
        requests = []
        a.context.on('request', lambda r: requests.append(r.method) if r.url.endswith('/submit.php') else None)
        a.route('**/submit.php', lambda route: held.append(route))
        b.route('**/submit.php', lambda route: route.abort())
        with a.expect_request('**/submit.php'):
            a.evaluate("""() => { const save=document.getElementById('saveParty'); save.click(); save.click(); }""")
        self.assertTrue(a.is_disabled('#saveParty'))
        self.assertTrue(a.is_disabled('#submitButton'))
        try:
            b.click('#saveParty')
            b.wait_for_selector('#feedback')
            self.assertEqual(requests, ['POST'])
            self.assertIn('saving', b.inner_text('#feedback'))
        finally:
            with a.expect_navigation():
                held[0].continue_()
        self.assertEqual(self.open_form().input_value('[name=remarks]'), 'First writer')

    def test_history_restore_clears_old_fields_before_revalidating_locked_stay(self):
        p = self.open_form()
        p.select_option('[name=guest_count]', '1')
        self.fill_guest(p, 0)
        self.save(p)
        other = self.open_form()
        other.click('#submitButton')
        other.wait_for_selector('#successReference')
        p.evaluate("window.dispatchEvent(new PageTransitionEvent('pagehide',{persisted:true}))")
        self.assertEqual(p.evaluate('[cards.length, form.elements.length]'), [0, 0])
        self.assertEqual(p.locator('input, textarea, #registration').count(), 0)
        with p.expect_navigation():
            p.evaluate("window.dispatchEvent(new PageTransitionEvent('pageshow',{persisted:true}))")
        self.assertIn('registered', p.inner_text('#partyProgress'))
        self.assertNotIn('Demo One', p.content())

    def test_stale_device_loses_access_after_another_device_has_submitted(self):
        first = self.open_form()
        first.select_option('[name=guest_count]', '1')
        self.fill_guest(first, 0)
        self.save(first)
        other = self.open_form()
        other.click('#submitButton')
        other.wait_for_selector('#successReference')
        with first.expect_response('**/submit.php') as response:
            first.click('#saveParty')
        self.assertEqual(response.value.status, 409)
        first.wait_for_selector('#feedback')
        self.assertEqual(first.locator('form, input, textarea').count(), 0)
        self.assertEqual(first.evaluate('cards.length'), 0)
        with first.expect_navigation():
            first.click('#reloadParty')
        self.assertIn('registered', first.inner_text('#partyProgress'))
        self.assertNotIn('Demo One', first.content())

    def test_localized_mobile_upload_is_reachable_without_horizontal_scrolling(self):
        p = self.open_form(width=320, lang='ja')
        p.select_option('[name="guests[0][passport_mode]"]', 'copy')
        picker = p.locator('.guest-card').first.locator('.party-picker')
        self.assertTrue(picker.is_visible())
        self.assertIn('ファイルを選択', picker.inner_text())
        self.assertGreaterEqual(picker.bounding_box()['height'], 44)
        with p.expect_file_chooser() as event:
            picker.click()
        event.value.set_files(dict(name='synthetic-long-file-name-for-width-check.pdf',
                                   mimeType='application/pdf', buffer=test_guest.PDF))
        p.wait_for_selector('.file-preview')
        self.assertTrue(p.evaluate('document.documentElement.scrollWidth <= innerWidth'))
        p.click('.file-preview button')
        self.assertEqual(p.locator('.file-preview').count(), 0)
