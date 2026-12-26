<?php
// Inert OTA replacement: older updaters require this path.
if (PHP_SAPI !== 'cli') http_response_code(410);
