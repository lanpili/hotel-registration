<?php
if(PHP_SAPI!=='cli')exit;
require dirname(__DIR__).'/integration.php';
foreach(['example.com','example.com:8443/hook','https://example.com','https://example.com/','HTTPS://EXAMPLE.COM:443/a.php','https://example.com:8443/api/hook.v1/'] as $url){
    [$host,$port]=integration_endpoint($url);
    if($host!=='example.com'||$port!==(str_contains($url,'8443')?8443:443))throw new Exception('unexpected target');
}
foreach(['https://example.com/?secret=x','http://example.com/','https://127.0.0.1/','https://[::1]/','https://localhost/','https://example.com@localhost/','https://example.com:65536/','https://example.com/path#fragment','https://example.com/../x','https://example.com/%0a','https://example.com\\@localhost/'] as $url){
    try{integration_endpoint($url);}catch(RuntimeException){continue;}
    throw new Exception('unsafe target accepted');
}
echo "Target validation OK";
