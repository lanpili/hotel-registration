<?php
// Kept in the update package to retire earlier installations in place.
http_response_code(410);
header('Cache-Control: no-store');
exit;
