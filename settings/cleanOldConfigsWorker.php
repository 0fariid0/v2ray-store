<?php
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
chdir(dirname(__DIR__));
require_once dirname(__DIR__).'/config.php';
expiryRun();
