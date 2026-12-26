<?php
function nationality_catalog(): array {
    return [
        ['Japan','日本','日本','日本','일본'], ['China','中国','中国','中國','중국'], ['South Korea','韩国','韓国','韓國','한국'],
        ['United States','美国','アメリカ','美國','미국'], ['United Kingdom','英国','イギリス','英國','영국'],
        ['France','法国','フランス','法國','프랑스'], ['Germany','德国','ドイツ','德國','독일'], ['Italy','意大利','イタリア','義大利','이탈리아'],
        ['Spain','西班牙','スペイン','西班牙','스페인'], ['Canada','加拿大','カナダ','加拿大','캐나다'], ['Australia','澳大利亚','オーストラリア','澳洲','호주'],
        ['New Zealand','新西兰','ニュージーランド','紐西蘭','뉴질랜드'], ['Singapore','新加坡','シンガポール','新加坡','싱가포르'],
        ['Malaysia','马来西亚','マレーシア','馬來西亞','말레이시아'], ['Thailand','泰国','タイ','泰國','태국'], ['Vietnam','越南','ベトナム','越南','베트남'],
        ['Philippines','菲律宾','フィリピン','菲律賓','필리핀'], ['Indonesia','印度尼西亚','インドネシア','印尼','인도네시아'],
        ['India','印度','インド','印度','인도'], ['Brazil','巴西','ブラジル','巴西','브라질'],
    ];
}
function normalize_nationality(string $value): string {
    $value=trim($value);
    $aliases=['usa'=>'United States','us'=>'United States','uk'=>'United Kingdom','korea'=>'South Korea','中国大陆'=>'China','日本国'=>'Japan','日本國'=>'Japan','대한민국'=>'South Korea'];
    foreach(nationality_catalog() as $entry)foreach($entry as $name)if(mb_strtolower($value)===mb_strtolower($name))return $entry[0];
    return $aliases[mb_strtolower($value)]??$value;
}
function nationality_label(string $value): string {
    global $lang;
    $normalized=normalize_nationality($value);
    foreach(nationality_catalog() as $entry)if($entry[0]===$normalized)return $entry[match($lang){'zh'=>1,'ja'=>2,'zh-TW'=>3,'ko'=>4,default=>0}];
    return $value;
}