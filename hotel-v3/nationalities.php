<?php
function nationality_catalog(): array {
    return [
        ['Japan','日本','日本'], ['China','中国','中国'], ['South Korea','韩国','韓国'],
        ['United States','美国','アメリカ'], ['United Kingdom','英国','イギリス'],
        ['France','法国','フランス'], ['Germany','德国','ドイツ'], ['Italy','意大利','イタリア'],
        ['Spain','西班牙','スペイン'], ['Canada','加拿大','カナダ'], ['Australia','澳大利亚','オーストラリア'],
        ['New Zealand','新西兰','ニュージーランド'], ['Singapore','新加坡','シンガポール'],
        ['Malaysia','马来西亚','マレーシア'], ['Thailand','泰国','タイ'], ['Vietnam','越南','ベトナム'],
        ['Philippines','菲律宾','フィリピン'], ['Indonesia','印度尼西亚','インドネシア'],
        ['India','印度','インド'], ['Brazil','巴西','ブラジル'],
    ];
}
function normalize_nationality(string $value): string {
    $value=trim($value);
    $aliases=['usa'=>'United States','us'=>'United States','uk'=>'United Kingdom','korea'=>'South Korea','中国大陆'=>'China','日本国'=>'Japan'];
    foreach(nationality_catalog() as $entry)foreach($entry as $name)if(mb_strtolower($value)===mb_strtolower($name))return $entry[0];
    return $aliases[mb_strtolower($value)]??$value;
}
function nationality_label(string $value): string {
    global $lang;
    $normalized=normalize_nationality($value);
    foreach(nationality_catalog() as $entry)if($entry[0]===$normalized)return $entry[$lang==='zh'?1:($lang==='ja'?2:0)];
    return $value;
}
