<?php
declare(strict_types=1);
require_once __DIR__.'/integration.php';
function bot_state():array {
    try { $file=integration_secret_dir().'/bot-v1.json'; } catch(Throwable) { return []; }
    if(is_link($file))throw new RuntimeException('invalid storage');
    if(!is_file($file))return [];
    $v=json_decode(file_get_contents($file),true,8,JSON_THROW_ON_ERROR);
    if(!preg_match('/^[a-f0-9]{64}$/D',$v['hash']??'')||!is_array($v['scopes']??null))throw new RuntimeException('invalid grant');
    return $v;
}
function bot_hash():string{return bot_state()['hash']??'';}
function bot_allowed(string $rawToken,string $scope,bool $legacyEnabled=false):bool {
    if(!in_array($scope,['read','relay'],true)||!preg_match('/^[a-f0-9]{64}$/D',$rawToken))return false;
    $s=bot_state();
    if($scope==='read'&&!$legacyEnabled&&empty($s['direct_scope']))return false;
    return in_array($scope,$s['scopes']??[],true)&&hash_equals($s['hash'],hash('sha256',$rawToken));
}
function bot_change(string $action,array $scopes):string {
    require_once __DIR__.'/key_display.php';
    foreach($scopes as $scope)if(!in_array($scope,['read','relay'],true))throw new RuntimeException('scope');
    $dir=integration_secret_dir(true);$file=$dir.'/bot-v1.json';
    if(is_link($file.'.lock'))throw new RuntimeException('storage');
    $fp=fopen($file.'.lock','c');if(!$fp||!flock($fp,LOCK_EX))throw new RuntimeException('busy');
    try {
        $state=bot_state();$token='';
        if($action==='bot_revoke'&&$state){
            if(!unlink($file))throw new RuntimeException('storage');
            key_forget('bot',1);return '';
        }
        if($action==='bot_issue'&&!$state){
            $token=bin2hex(random_bytes(32));
            $state=['hash'=>hash('sha256',$token)];
            key_save('bot',1,$token);
        }elseif($action!=='bot_save'||!$state)throw new RuntimeException('conflict');
        $state['direct_scope']=true;
        $state['scopes']=array_values(array_unique($scopes));
        $tmp=$file.'.'.bin2hex(random_bytes(8));
        $body=json_encode($state,JSON_THROW_ON_ERROR);
        if(file_put_contents($tmp,$body)!==strlen($body)||!chmod($tmp,0600)||!rename($tmp,$file))throw new RuntimeException('storage');
        return $token;
    } finally {if(isset($tmp)&&is_file($tmp))@unlink($tmp);fclose($fp);}
}
function bot_admin(string $action):void {
    require_admin();csrf();
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||!in_array($_SERVER['HTTPS']??'',['on','1'],true))throw new RuntimeException();
    $token=bot_change($action,$_POST['scopes']??[]);
    $_SESSION['bot_result']=[time()+120,$token];
}
function bot_panel():void {
    require_admin();require_once __DIR__.'/key_controls.php';
    $secure=in_array($_SERVER['HTTPS']??'',['on','1'],true);
    $state=bot_state();
    if($state&&empty($state['direct_scope'])&&!integration_enabled('api'))$state['scopes']=array_diff($state['scopes'],['read']);
    $result=$_SESSION['bot_result']??null;unset($_SESSION['bot_result']);
    $tr=static fn(...$args)=>e(desk_text(...$args)); ?>
<section class="card integration">
<h2><?= $tr('机器人密钥 · 全部酒店','ボットキー · 全施設','Bot key · All hotels') ?></h2>
<p class="help"><?= $tr('一把密钥覆盖现有及以后新增的酒店。只勾选需要的权限。修改权限不需要更换密钥。旧版密钥独立有效，完成切换后请逐一撤销。','現在と今後追加する全施設に共通のキーです。権限は個別に変更できます。移行後に旧キーを個別に失効してください。','One key covers current and future hotels. Change permissions without rotating it. Legacy keys remain independent; revoke them after migration.') ?></p>
<?php if($result&&$result[0]>=time()): ?><p role="status"><?= $tr('已更新','更新しました','Updated') ?></p><?php endif; ?>
<?php if($state){if($result&&$result[0]>=time()&&$result[1]!==''&&hash_equals($state['hash'],hash('sha256',$result[1])))key_once($result[1]);else key_controls('bot',1);} ?>
<form method="post" action="admin.php?view=integration" class="integration-stack"><?= csrf_field() ?>
<?php foreach(['read'=>$tr('登记直查 · 只读 API（含姓名）','登録の直接照会 · 読み取り専用 API（氏名を含む）','Direct lookup · Read-only API (includes names)'),
'relay'=>$tr('消息通知 · Hostex 和登记变更（需启用中转）','メッセージ・登録通知の取得と受領確認（中継が必要）','Fetch and acknowledge messages and registration events (requires relay)'),
] as $scope=>$label): ?>
<label class="integration-option"><input type="checkbox" name="scopes[]" value="<?= $scope ?>" <?= in_array($scope,$state['scopes']??[],true)?'checked':'' ?>><?= $label ?></label>
<?php endforeach; ?>
<button name="action" value="<?= $state?'bot_save':'bot_issue' ?>"><?= $state?$tr('保存权限','権限を保存','Save permissions'):$tr('生成机器人密钥','ボットキーを発行','Create bot key') ?></button></form>
<?php if($state): ?><form method="post" action="admin.php?view=integration" data-confirm="<?= $tr('撤销后所有酒店使用此密钥的机器人将失去访问权限，继续？','全施設でこのキーが失効します。続けますか？','Revoke this key across all hotels?') ?>"><?= csrf_field() ?><button class="danger" name="action" value="bot_revoke"><?= $tr('撤销密钥','失効','Revoke key') ?></button></form><?php endif; ?>
    <div class="ai-tools"><button type="button" id="ai-copy" <?= !$secure?'disabled':'' ?>><?= $tr('复制 AI 配置说明','AI 設定手順をコピー','Copy AI setup instructions') ?></button><span role="status" id="ai-copied" data-ok="<?= $tr('已复制','コピーしました','Copied') ?>" data-manual="<?= $tr('请手动复制','手動でコピーしてください','Copy manually') ?>"></span></div>
</section><?php }