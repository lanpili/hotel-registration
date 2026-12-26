<?php
// Retire 3.5.0 entry points on upgrades: the OTA installer replaces but never deletes files.
if(PHP_SAPI==='cli'){fwrite(STDERR,"Order import retired in 3.5.1.\n");exit(2);}
http_response_code(410);
exit;
