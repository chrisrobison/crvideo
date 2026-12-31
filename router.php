<?php
// Router for PHP's built-in server (development): php -S 127.0.0.1:8080 router.php
// It applies the same "never serve these" rules as .htaccess and
// deploy/nginx.conf.sample, which production web servers need.

declare(strict_types=1);

$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$denied = '#(^|/)\.'                                        // dotfiles: .git, .env, .publish, .announcer
    . '|^/+server/(app|config|db|lib|tools|tests)(/|$)'
    . '|^/+(ia-import|youtube-import)(/|$)'
    . '|^/+channels/(publish|announcer)(/|$)'
    . '|^/+channels/(publish|announce|announce-worker|announce-gc)\.php$'
    . '|^/+channels/(filler/build-quotes|ustv/build-schedule)\.php$'
    . '|^/+server/download-cache\.php$'
    . '|/tests/'
    . '|\.(log|lock|sql|sh)$'
    . '|\.local\.php$'
    . '|(?<!schedule\.json)\.bak$'                          // the admin UI diffs schedule.json.bak
    . '|^/+server/(service-account\.json|publish-secret\.php)$#i';

if (PHP_SAPI !== 'cli-server' || preg_match($denied, $path) === 1) {
    http_response_code(404);
    return true;
}
return false;
