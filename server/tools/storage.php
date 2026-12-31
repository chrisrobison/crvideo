<?php
// Managed storage maintenance.
//   php server/tools/storage.php cors        allow browser uploads and playback from CRVIDEO_BASE_URL
//   php server/tools/storage.php reconcile   make the database match the bucket (deletes orphan objects)
//   php server/tools/storage.php inspect     inspect waiting uploads now
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../app/bootstrap.php';

try {
    switch ($argv[1] ?? '') {
        case 'cors':
            $origin = parse_url(Config::require('CRVIDEO_BASE_URL'));
            $origin = $origin['scheme'] . '://' . $origin['host'] . (isset($origin['port']) ? ":{$origin['port']}" : '');
            $xml = '<CORSConfiguration><CORSRule><AllowedOrigin>' . htmlspecialchars($origin, ENT_XML1) . '</AllowedOrigin>'
                . '<AllowedMethod>GET</AllowedMethod><AllowedMethod>HEAD</AllowedMethod><AllowedMethod>PUT</AllowedMethod>'
                . '<AllowedHeader>content-type</AllowedHeader><AllowedHeader>range</AllowedHeader><ExposeHeader>ETag</ExposeHeader>'
                . '<MaxAgeSeconds>3600</MaxAgeSeconds></CORSRule></CORSConfiguration>';
            $r = S3::fromConfig()->send('PUT', '', ['cors' => ''], $xml, ['content-md5' => base64_encode(md5($xml, true))]);
            echo $r['status'] === 200 ? "CORS set for $origin.\n" : "Refused (HTTP {$r['status']}); set CORS in the Cloudflare dashboard.\n";
            exit($r['status'] === 200 ? 0 : 1);
        case 'reconcile':
            echo json_encode(Storage::reconcile()), "\n";
            break;
        case 'inspect':
            echo Storage::inspect(100), " inspected\n";
            break;
        default:
            fwrite(STDERR, "Usage: storage.php cors|reconcile|inspect\n");
            exit(2);
    }
} catch (ApiError $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
