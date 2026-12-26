<?php
// Overwrite retired v4.0.0 endpoints on in-place upgrades.
http_response_code(410);
header('Cache-Control: no-store');
