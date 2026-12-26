<?php
function google_map_url(string $value, bool $embed=false): string {
    $value=trim($value);if($value==='')return '';
    if($embed && str_contains($value,'<')){
        if(!preg_match('/<iframe\b[^>]*\bsrc\s*=\s*([\'"])(.*?)\1/is',$value,$matches))throw new RuntimeException(t('请填写有效的Google地图链接或嵌入代码。'));
        $value=html_entity_decode($matches[2],ENT_QUOTES|ENT_HTML5,'UTF-8');
    }
    $parts=parse_url($value);
    if(!$parts||!filter_var($value,FILTER_VALIDATE_URL)||($parts['scheme']??'')!=='https'||isset($parts['user'])||isset($parts['pass'])||(isset($parts['port'])&&$parts['port']!==443))throw new RuntimeException(t('请填写有效的Google地图链接或嵌入代码。'));
    $host=strtolower($parts['host']??'');$path=$parts['path']??'';
    $google=preg_match('/\A(?:www\.|maps\.)?google\.(?:com|co\.jp)\z/',$host)===1;
    $allowed=$embed
        ? $google && preg_match('~\A/maps/(?:embed(?:/|$)|d/embed$)~',$path)
        : ($host==='maps.app.goo.gl'||($host==='goo.gl'&&str_starts_with($path,'/maps'))||($google&&(str_starts_with($host,'maps.')||str_starts_with($path,'/maps'))));
    if(!$allowed)throw new RuntimeException(t('请填写有效的Google地图链接或嵌入代码。'));
    return $value;
}

function hotel_contact_footer(bool $showMap=true, bool $showAddress=true): void {
    $address=$showAddress?hotel_setting('hotel_address'):'';$phone=hotel_setting('hotel_phone');
    $map=$showMap?hotel_setting('hotel_map_url'):'';$embed=$showMap?hotel_setting('hotel_map_embed'):'';
    try{$map=google_map_url($map);$embed=google_map_url($embed,true);}catch(Throwable $error){$map='';$embed='';}
    if($address===''&&$phone===''&&$map===''&&$embed==='')return;
    echo '<section class="hotel-contact card" aria-label="'.e(t('酒店信息')).'"><h2>'.e(t('酒店信息')).'</h2><div class="hotel-contact-details">';
    if($address!=='')echo '<p><strong>'.e(t('酒店地址')).'</strong> '.($map!==''?'<a href="'.e($map).'" target="_blank" rel="noopener noreferrer">'.e($address).'</a>':e($address)).'</p>';
    if($phone!==''){
        $dial=preg_replace('/[^0-9+]/','',$phone);
        echo '<p><strong>'.e(t('酒店电话')).'</strong> '.($dial!==''?'<a href="tel:'.e($dial).'">'.e($phone).'</a>':e($phone)).'</p>';
    }
    if($map!=='')echo '<a class="button secondary" href="'.e($map).'" target="_blank" rel="noopener noreferrer">'.e(t('在Google地图中打开')).'</a>';
    echo '</div>';
    if($embed!=='')echo '<iframe class="hotel-map" src="'.e($embed).'" title="'.e(t('酒店地图')).'" loading="lazy" referrerpolicy="no-referrer" allowfullscreen></iframe>';
    echo '</section>';
}
