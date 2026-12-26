<?php
// OTA must overwrite old copies, including the former relay dispatch.
http_response_code(410);
header('Cache-Control: no-store');
exit;
