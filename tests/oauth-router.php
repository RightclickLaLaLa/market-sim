<?php
// Router for PHP's built-in server in tests: the Apache AliasMatch of scripts/setup-apache.ps1 for OAuth discovery.
$path=(string)parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);
if(preg_match('#^/\.well-known/(oauth-authorization-server|oauth-protected-resource)(/.*)?$#D',$path)){require dirname(__DIR__).'/public/oauth-metadata.php';return true;}
return false;
