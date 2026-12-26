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
    return array_map(static fn($row)=>guest_text(...$row),$messages);
}
function direct_unavailable(string $code): string {
    return match($code){
        'zh'=>'暂时无法确认预订，请稍后重试或联系住宿方。',
        'zh-TW'=>'暫時無法確認預訂，請稍後重試或聯絡住宿方。',
        'ja'=>'現在ご予約を確認できません。しばらくしてからもう一度お試しいただくか、宿泊施設にお問い合わせください。',
        'ko'=>'지금은 예약을 확인할 수 없습니다. 잠시 후 다시 시도하거나 숙소에 문의해 주세요.',
        default=>'We cannot verify your reservation right now. Please try again later or contact your host.'};
}
