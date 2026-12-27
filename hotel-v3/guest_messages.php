<?php
function guest_text(string $zh,string $ja,string $en): string {
    global $lang;
    if(in_array($lang,['zh-TW','ko'],true))return guest_locale($zh)??$en;
    return match($lang){'zh'=>$zh, 'ja'=>$ja, default=>$en};
}

function sandbox_warning(): string {
    global $lang;
    return match($lang){
        'zh'=>'测试登记 · 仅限虚拟资料，禁止填写真实个人信息或上传护照。',
        'zh-TW'=>'測試登記 · 僅限虛擬資料，禁止填寫真實個人資訊或上傳護照。',
        'ko'=>'테스트 등록 · 가상 정보만 사용하세요. 실제 개인정보 입력 및 여권 업로드 금지.',
        'ja'=>'テスト登録 · 架空の情報専用。個人情報の入力・旅券のアップロードは禁止です。',
        default=>'Test registration · Synthetic data only. No personal information or passport uploads.'};
}

function guest_messages(): array {
    $messages = [
        'party'=>["已登记 {done}/{total} 人，剩余 {left} 人。", "{total}名中{done}名登録済み、残り{left}名です。", "Registered: {done}/{total} · Remaining: {left}"],
        'split'=>["可分批登记。请选择本次登记人数。更改日期不会修改订单。", "分けて登録できます。今回登録する人数を選んでください。日付を変更しても予約は変更されません。", "You can register separately. Select how many people you’re registering now. Editing dates won’t change the reservation."],
        'full'=>["人数已满。如需更正，请联系酒店。", "全員の登録が完了しました。訂正は宿泊施設にご連絡ください。", "All guests are registered. Contact the hotel for corrections."],
        'privateLink'=>["本页不保存草稿或证件。提交后请勿关闭标签页，直到确认登记成功。", "下書きや書類は保存されません。送信後は受付確認までタブを閉じないでください。", "This page does not save drafts or documents on your device. Keep this tab open until submission is confirmed."],

        'switchWarning'=>['切换语言将重新载入页面，未暂存的资料或证件需要重新填写或选择。继续吗？','言語を変更するとページが再読み込みされます。未保存の情報や書類は再入力・再選択が必要です。続けますか？','Changing language reloads the page. Unsaved details and files will need to be entered or selected again. Continue?'],
        'receiptOnly'=>['无法暂存资料。本标签页仅保留回执查询凭据，请在确认登记前不要关闭。','入力内容は保存できません。このタブでは受付確認用の情報のみ保持します。受付確認まで閉じないでください。','Drafts unavailable. Only the receipt lookup is kept in this tab. Keep it open until registration is confirmed.'],
        'staleDraft' => ['此登记已在其他标签页更改，请刷新后核对。','別のタブで内容が変更されました。再読み込みして確認してください。','This draft changed in another tab. Reload to check the latest registration.'],
        'review' => ['请确认以下资料无误后提交。','次の内容を確認のうえ送信してください。','Please check the details below before submitting.'],
        'saveReceipt' => ['保存回执','受付票を保存','Save receipt'],
        'progress' => ['已填完 {done}/{count} 位住客','入力済みの宿泊者 {done}/{count} 名','Guests complete: {done}/{count}'],
        'total' => ['全部住客','全員分','All guests'],
        'complete' => ['已填完','入力済み','Complete'],
        'incomplete' => ['待补充','未入力あり','Incomplete'],
        'checkReceipt' => ['查询原登记回执','元の登録を確認','Check original receipt'],
        'unconfirmed' => ['尚未确认提交结果，请查询原登记回执。请勿另开登记。','登録結果を確認できません。新しく登録せず、元の登録を確認してください。','Submission not confirmed. Check the original receipt before starting another registration.'],
        'notReceived' => ['尚未查到登记，可在本页使用原请求重试。','まだ登録が見つかりません。このページで同じ受付情報を使って再送できます。','No registration found yet. Retry on this page with the same request ID.'],
        'pendingClear' => ['提交结果待确认。清除后将无法在本机查询原登记。确定清除吗？','登録結果は未確認です。削除するとこの端末で元の登録を確認できません。削除しますか？','The result is still unconfirmed. Clearing will remove your ability to check the original receipt here. Clear anyway?'],
        'privacy' => ['草稿仅在当前浏览器中暂存文字，24 小时后再打开时清除。请勿使用共享设备，离开前请清除暂存。','このブラウザに入力内容を一時保存し、24時間経過後の再訪時に削除します。共有端末は避け、離れる前に下書きを削除してください。','Text is saved in this browser and cleared when you return after 24 hours. Avoid shared devices and clear your draft before leaving.'],
        'saveFiles' => ['在此私人设备上同时暂存证件（默认关闭）','この個人端末に旅券の写しも一時保存する（初期設定はオフ）','Also save passport files on this private device (off by default)'],
        'reselect' => ['证件未暂存，请为该住客重新选择 {count} 份文件。','旅券の写しは保存されていません。この方のファイルを再度 {count} 件選択してください。','Documents were not saved. Please reselect {count} file(s) for this guest.'],
        'conflict' => ['酒店已收到原登记，本次修改未保存。如需更正，请联系酒店。','元の登録は受け付けました。今回の変更は保存されていません。訂正は宿泊施設にご連絡ください。','The original registration was received. Your changes were not saved. Contact the hotel for corrections.'],
    ];
    global $lang;
    $index=match($lang){'zh'=>0,'zh-TW'=>1,'ja'=>2,'ko'=>3,default=>4};
    return array_map(static fn($row)=>guest_text(...$row),$messages)+[
        'transfer'=>['正在上传','正在上傳','アップロード中','업로드 중','Uploading'][$index],
        'saveLocal'=>['暂存到本机','暫存到本機','端末に保存','기기에 저장','Save on device'][$index],
    ];
}

function party_guest_messages(): array {
    global $lang;
    $index=match($lang){'zh'=>0,'zh-TW'=>1,'ja'=>2,'ko'=>3,default=>4};
    $messages=[
        'partyPicker'=>['选择文件','選擇檔案','ファイルを選択','파일 선택','Choose files'],
        'partySave'=>['保存草稿','儲存草稿','下書きを保存','임시 저장','Save draft'],
        'partySaved'=>['草稿已保存，尚未提交。','草稿已儲存，尚未送出。','下書き保存済み・未送信','임시 저장됨 · 아직 제출되지 않음','Draft saved · Not submitted'],
        'partyDirty'=>['有更改未保存','有變更尚未儲存','未保存の変更があります','저장하지 않은 변경 사항이 있습니다','Unsaved changes'],
        'partySaving'=>['保存中…','儲存中…','保存中…','저장 중…','Saving…'],
        'partyFiles'=>['已保存 {count} 份证件','已儲存 {count} 份證件','保存済み書類：{count}件','저장된 서류 {count}개','Saved documents: {count}'],
        'partyAppend'=>['追加护照照片或 PDF（可选）','新增護照照片或 PDF（選填）','旅券の写真またはPDFを追加（任意）','여권 사진 또는 PDF 추가(선택)','Add a passport photo or PDF (optional)'],
        'partyMinimum'=>[
            '不能移除已保存证件的住客。如需更正，请联系酒店。',
            '無法移除已儲存證件的住客。如需更正，請聯絡飯店。',
            '書類を保存した宿泊者は削除できません。訂正は宿泊施設にご連絡ください。',
            '서류가 저장된 투숙객은 삭제할 수 없습니다. 수정은 숙소에 문의하세요.',
            'Guests with saved documents cannot be removed. Contact the hotel for corrections.',
        ],
        'partyEvidence'=>[
            '请核对证件属于此人。保存后仅能追加，不能查看、删除、替换或转给他人。有误请联系酒店。',
            '請確認證件屬於此人。儲存後只能新增，不能查看、刪除、替換或轉給他人。如有錯誤請聯絡飯店。',
            'ご本人の書類であることをご確認ください。保存後は追加のみ可能で、閲覧・削除・差し替え・別の方への移動はできません。誤りは宿泊施設にご連絡ください。',
            '이 투숙객의 서류인지 확인해 주세요. 저장 후에는 추가만 가능하며 열람, 삭제, 교체 또는 다른 사람에게 이전할 수 없습니다. 잘못 저장한 경우 숙소에 문의하세요.',
            'Check that these documents belong to this guest. Once saved, you can only add more, not view, remove, replace or transfer them. Contact the hotel for corrections.',
        ],
        'partySubmit'=>['确认提交全员资料','確認送出全員資料','全員分を確定・送信','전원 최종 제출','Submit for everyone'],
        'partyConfirm'=>[
            '确认已填写全部 {count} 人的资料（包括儿童和婴儿）？提交后不能再修改人数、资料或证件。',
            '確認已填寫全部 {count} 人的資料（包括兒童和嬰兒）？送出後無法再修改人數、資料或證件。',
            'お子様や乳幼児を含め、全員（{count}名）の登録を確定しますか？送信後は人数・情報・書類を変更できません。',
            '어린이와 영유아를 포함한 총 {count}명의 등록을 확정할까요? 제출 후에는 인원, 정보, 서류를 수정할 수 없습니다.',
            'Submit for everyone, including children and infants ({count} in total)? You cannot edit the guest count, details or documents after submitting.',
        ],
        'partyLocked'=>[
            '已完成 {count} 人的登记。提交后不再显示个人资料。如需更正，请联系酒店。',
            '已完成 {count} 人的登記。送出後不再顯示個人資料。如需更正，請聯絡飯店。',
            '{count}名分の登録が完了しました。送信後は個人情報を表示しません。訂正は宿泊施設にご連絡ください。',
            '총 {count}명 등록이 완료되었습니다. 제출 후에는 개인 정보가 표시되지 않습니다. 수정은 숙소에 문의하세요.',
            'Everyone is registered ({count} in total). Personal details are now hidden. Contact the hotel for corrections.',
        ],
        'partyUnknown'=>[
            '无法确认结果，请用同一链接重新打开，核对后再操作。',
            '無法確認結果，請用同一連結重新開啟，核對後再操作。',
            '結果を確認できません。同じリンクを開き直し、最新の状況をご確認ください。',
            '결과를 확인할 수 없습니다. 같은 링크를 다시 열어 최신 상태를 확인해 주세요.',
            'Couldn’t confirm the result. Reopen this link and check the latest status before trying again.',
        ],
        'partyDuplicate'=>[
            '有住客姓名相同，请确认没有重复登记。同名的不同住客可正常提交。',
            '有住客姓名相同，請確認未重複登記。同名的不同住客可正常送出。',
            '同じ氏名の方がいます。重複入力がないかご確認ください。同姓同名の別の方であればそのまま送信できます。',
            '같은 이름이 있습니다. 중복 등록이 아닌지 확인하세요. 동명이인이면 그대로 제출할 수 있습니다.',
            'Two or more guests have the same name. Check for duplicates. If they are different people, you can still submit.',
        ],
        'partyShrink'=>[
            '减少到 {count} 人会移除末尾住客的资料和未保存的文件。确定继续吗？',
            '減至 {count} 人會移除最後幾位住客的資料和未儲存的檔案。確定繼續嗎？',
            '{count}名に減らすと、末尾の宿泊者の情報と未保存のファイルが削除されます。続けますか？',
            '{count}명으로 줄이면 목록 끝에 있는 투숙객의 정보와 저장하지 않은 파일이 삭제됩니다. 계속할까요?',
            'Reducing the total to {count} will remove details and unsaved files for the last guest(s). Continue?',
        ],
        'partySwitch'=>[
            '保存草稿和所选证件后再切换语言吗？保存的证件只能追加，不能删除。取消则留在本页。',
            '要儲存草稿和所選證件再切換語言嗎？儲存的證件只能新增，無法刪除。取消則留在本頁。',
            '下書きと選択した書類を保存してから言語を切り替えますか？保存した書類は追加のみ可能で、削除できません。キャンセルするとこのページに留まります。',
            '임시 작성 내용과 선택한 서류를 저장하고 언어를 변경할까요? 저장한 서류는 추가만 가능하며 삭제할 수 없습니다. 취소하면 이 페이지에 남습니다.',
            'Save this draft and selected documents before switching languages? Saved documents cannot be removed. Cancel to stay on this page.',
        ],
        'partyDiscardFiles'=>[
            '更改此选项会清除此人的未保存文件，确定继续吗？',
            '變更此選項會清除此人的未儲存檔案，確定繼續嗎？',
            '区分を変更すると、この方の未保存のファイルは削除されます。続けますか？',
            '이 항목을 변경하면 이 투숙객의 저장하지 않은 파일이 삭제됩니다. 계속할까요?',
            'Changing this selection will remove this guest’s unsaved files. Continue?',
        ],
        'passportCorrection'=>[
            '护照号码（{hint}）· 仅更正时填写新号码，留空保留原号码。',
            '護照號碼（{hint}）· 僅更正時填入新號碼，留空保留原號碼。',
            '旅券番号（{hint}）· 訂正する場合のみ新しい番号をご入力ください。空欄なら変更されません。',
            '여권 번호({hint}) · 수정할 때만 새 번호를 입력하세요. 비워 두면 기존 번호가 유지됩니다.',
            'Passport number ({hint}) · Enter a new number only to correct it. Leave blank to keep the saved number.',
        ],
        'partyStale'=>[
            '登记已在别处更改或提交。本页的修改未保存，请重新打开查看最新状态。',
            '登記已在其他地方變更或送出。本頁的變更未儲存，請重新開啟查看最新狀態。',
            '別の画面で登録が変更または送信されました。この画面の変更は保存されていません。再読み込みしてご確認ください。',
            '다른 곳에서 등록 내용이 변경되거나 제출되었습니다. 이 페이지의 변경 사항은 저장되지 않았습니다. 새로 고침하여 확인해 주세요.',
            'This registration changed or was submitted elsewhere. Your changes were not saved. Reload to check the latest status.',
        ],
        'partyReload'=>['重新打开','重新開啟','再読み込み','새로 고침','Reload'],
        'partyBusy'=>[
            '另一个标签页正在保存或提交，请稍后核对结果。',
            '另一個分頁正在儲存或送出，請稍後核對結果。',
            '別のタブで保存または送信中です。しばらくしてから結果をご確認ください。',
            '다른 탭에서 저장 또는 제출 중입니다. 잠시 후 결과를 확인해 주세요.',
            'Another tab is saving or submitting this registration. Wait and check the result.',
        ],
        'partyIntro'=>[
            '请由一名代表填写所有实际入住者的资料，包括儿童和婴儿。调整人数或日期不会修改订单。',
            '請由一位代表填寫所有實際入住者的資料，包括兒童和嬰兒。調整人數或日期不會變更訂單。',
            '代表者お一人が、お子様や乳幼児を含む宿泊者全員の情報をご入力ください。人数や日付を修正しても予約は変更されません。',
            '대표자 한 분이 어린이와 영유아를 포함해 실제로 숙박하는 모든 분의 정보를 입력해 주세요. 인원이나 날짜를 수정해도 예약은 변경되지 않습니다.',
            'One representative should register everyone staying, including children and infants. Changing the number of guests or dates here won’t change your reservation.',
        ],
        'partyPrivacy'=>[
            '请勿转发此专属链接。最终提交前，任何人拿到链接都能查看和修改已保存的资料。保存后，您可在其他设备上打开同一链接继续填写，无需登录。',
            '請勿轉傳此專屬連結。最終送出前，任何人取得連結都能查看和修改已儲存的資料。儲存後，您可在其他裝置上開啟同一連結繼續填寫，無須登入。',
            'この専用リンクは共有しないでください。最終送信まではリンクを知っている人なら誰でも保存した情報を閲覧・編集できます。保存後は別の端末でも同じリンクからログインせずに入力を再開できます。',
            '이 전용 링크를 공유하지 마세요. 최종 제출 전에는 링크를 가진 누구나 저장된 정보를 보고 수정할 수 있습니다. 저장한 후 다른 기기에서도 같은 링크로 로그인 없이 이어서 작성할 수 있습니다.',
            'Keep this link private. Anyone with it can view and edit saved details until final submission. Save to continue on another device using the same link, without signing in.',
        ],
    ];
    return array_map(static fn($row)=>$row[$index],$messages);
}