<?php
declare(strict_types=1);

function respond(int $status, string $message = ''): never
{
    http_response_code($status);
    if ($message !== '') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => $message], JSON_UNESCAPED_SLASHES);
    }
    exit;
}

function request_header(string $name): ?string
{
    $serverName = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    if (isset($_SERVER[$serverName])) {
        return (string) $_SERVER[$serverName];
    }

    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $header => $value) {
            if (strcasecmp((string) $header, $name) === 0) {
                return (string) $value;
            }
        }
    }

    return null;
}

function object_key(mixed $value): string
{
    if (!is_string($value) || $value === '' || strlen($value) > 1024) {
        respond(400, 'A non-empty key of at most 1024 bytes is required.');
    }

    if (str_contains($value, '\\') || preg_match('/[\x00-\x1F\x7F]/', $value)) {
        respond(400, 'Invalid object key.');
    }

    $parts = explode('/', $value);
    foreach ($parts as $part) {
        if ($part === '' || $part === '.' || $part === '..' || strlen($part) > 255
            || str_starts_with($part, '.r2s-')
        ) {
            respond(400, 'Invalid object key.');
        }
    }

    return $value;
}

function object_path(string $root, string $key, bool $createParents): string
{
    $parts = explode('/', $key);
    $directory = $root;
    $parentParts = array_slice($parts, 0, -1);

    foreach ($parentParts as $part) {
        $directory .= DIRECTORY_SEPARATOR . $part;
        clearstatcache(true, $directory);
        if (is_link($directory)) {
            respond(400, 'Invalid object path.');
        }
        if (!is_dir($directory)) {
            if (!$createParents) {
                respond(404, 'Object not found.');
            }
            if (!@mkdir($directory, 0700) && !is_dir($directory)) {
                respond(500, 'Could not create the object directory.');
            }
        }
        clearstatcache(true, $directory);
        if (is_link($directory) || !is_dir($directory)) {
            respond(400, 'Invalid object path.');
        }
    }

    $path = $directory . DIRECTORY_SEPARATOR . end($parts);
    clearstatcache(true, $path);
    if (is_link($path)) {
        respond(400, 'Invalid object path.');
    }

    return $path;
}

function stream_object(string $path, int $start, int $length): void
{
    $handle = @fopen($path, 'rb');
    if ($handle === false) {
        respond(500, 'Could not open the object.');
    }
    if ($start > 0 && fseek($handle, $start) !== 0) {
        fclose($handle);
        respond(500, 'Could not seek in the object.');
    }

    while ($length > 0 && !feof($handle)) {
        $chunk = fread($handle, min(1024 * 1024, $length));
        if ($chunk === false || $chunk === '') {
            break;
        }
        echo $chunk;
        $length -= strlen($chunk);
    }
    fclose($handle);
}

// Large objects (GB) take minutes to transfer: no PHP execution time limit (where the host
// allows it; its web server and PHP-FPM wall-clock timeouts still apply, see
// docs/cpanel-install.md "Large files").
@set_time_limit(0);

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

$https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
if ($https === '' || $https === 'off' || $https === 'false') {
    respond(403, 'HTTPS is required.');
}

$configPath = __DIR__ . '/config.php';
if (!is_file($configPath)) {
    respond(500, 'Server configuration is missing.');
}
$config = require $configPath;
if (!is_array($config)
    || !isset($config['storage_dir'], $config['max_object_bytes'])
    || !is_string($config['storage_dir'])
    || !str_starts_with($config['storage_dir'], DIRECTORY_SEPARATOR)
    || !is_int($config['max_object_bytes'])
    || $config['max_object_bytes'] < 1
    || $config['max_object_bytes'] >= PHP_INT_MAX
) {
    respond(500, 'Server configuration is invalid.');
}

$apiToken = $config['api_token'] ?? null;
$apiKeys = $config['api_keys'] ?? [];
if (($apiToken !== null
        && (!is_string($apiToken) || !preg_match('/^[A-Za-z0-9._~-]{32,}$/D', $apiToken)))
    || !is_array($apiKeys)
    || ($apiToken === null && $apiKeys === [])
) {
    respond(500, 'Server authentication configuration is invalid.');
}
foreach ($apiKeys as $keyId => $secretKey) {
    if (!is_string($keyId)
        || !preg_match('/^[A-Za-z][A-Za-z0-9._-]{0,63}$/D', $keyId)
        || !is_string($secretKey)
        || !preg_match('/^[A-Fa-f0-9]{64}$/D', $secretKey)
    ) {
        respond(500, 'Server key-pair configuration is invalid.');
    }
}

$authorization = request_header('Authorization');
$method = $_SERVER['REQUEST_METHOD'] ?? '';
$rangeHeader = request_header('Range');
$range = $rangeHeader ?? '';
$authType = null;
$payloadHash = null;

if ($authorization !== null
    && preg_match('/^Bearer ([A-Za-z0-9._~-]+)$/D', $authorization, $bearerMatch)
) {
    if ($apiToken === null || !hash_equals($apiToken, $bearerMatch[1])) {
        header('WWW-Authenticate: Bearer');
        respond(401, 'A valid bearer token is required.');
    }
    $authType = 'bearer';
} elseif ($authorization !== null
    && preg_match('/^R2S-HMAC-SHA256 Credential=([A-Za-z][A-Za-z0-9._-]{0,63}), Signature=([a-f0-9]{64})$/D', $authorization, $signatureMatch)
) {
    $requestDate = request_header('X-R2S-Date');
    $payloadHash = request_header('X-R2S-Content-SHA256');
    if ($requestDate === null
        || !preg_match('/^[0-9]{8}T[0-9]{6}Z$/D', $requestDate)
        || $payloadHash === null
        || !preg_match('/^[a-f0-9]{64}$/D', $payloadHash)
    ) {
        header('WWW-Authenticate: R2S-HMAC-SHA256');
        respond(401, 'A valid signed key-pair request is required.');
    }

    $parsedDate = DateTimeImmutable::createFromFormat('!Ymd\THis\Z', $requestDate, new DateTimeZone('UTC'));
    if ($parsedDate === false
        || $parsedDate->format('Ymd\THis\Z') !== $requestDate
        || abs(time() - $parsedDate->getTimestamp()) > 300
    ) {
        header('WWW-Authenticate: R2S-HMAC-SHA256');
        respond(401, 'The signed request date is invalid or expired.');
    }

    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($host === '') {
        respond(400, 'The request host is missing.');
    }
    $rangeField = $range === '' ? '-' : $range;
    $canonicalRequest = implode("\n", [
        $method,
        $_SERVER['REQUEST_URI'] ?? '/',
        $host,
        $requestDate,
        $payloadHash,
        $rangeField,
    ]);
    $keyId = $signatureMatch[1];
    $secretKey = $apiKeys[$keyId] ?? str_repeat('0', 64);
    $expectedSignature = hash_hmac('sha256', $canonicalRequest, $secretKey);
    if (!isset($apiKeys[$keyId]) || !hash_equals($expectedSignature, $signatureMatch[2])) {
        header('WWW-Authenticate: R2S-HMAC-SHA256');
        respond(401, 'A valid signed key-pair request is required.');
    }
    $authType = 'key-pair';
} else {
    header('WWW-Authenticate: Bearer, R2S-HMAC-SHA256');
    respond(401, 'Authentication is required.');
}

if ($method !== 'PUT') {
    if (isset($_SERVER['CONTENT_LENGTH'])
        && (!ctype_digit((string) $_SERVER['CONTENT_LENGTH']) || (int) $_SERVER['CONTENT_LENGTH'] !== 0)
    ) {
        respond(400, 'This method does not accept a request body.');
    }
    $input = @fopen('php://input', 'rb');
    $unexpectedBody = $input === false ? false : fread($input, 1);
    if (is_resource($input)) {
        fclose($input);
    }
    if ($unexpectedBody === false) {
        respond(500, 'Could not read the request body.');
    }
    if ($unexpectedBody !== '') {
        respond(400, 'This method does not accept a request body.');
    }
    if ($authType === 'key-pair' && !hash_equals(hash('sha256', ''), $payloadHash)) {
        respond(401, 'A valid signed key-pair request is required.');
    }
}

$storageDir = $config['storage_dir'];
if (!is_dir($storageDir) && !@mkdir($storageDir, 0700, true) && !is_dir($storageDir)) {
    respond(500, 'Storage directory is not available.');
}
$root = realpath($storageDir);
$documentRoot = isset($_SERVER['DOCUMENT_ROOT']) ? realpath((string) $_SERVER['DOCUMENT_ROOT']) : false;
if ($root === false || is_link($storageDir)) {
    respond(500, 'Storage directory is not available.');
}
if ($documentRoot !== false
    && ($root === $documentRoot
        || str_starts_with($root . DIRECTORY_SEPARATOR, $documentRoot . DIRECTORY_SEPARATOR)
        || str_starts_with($documentRoot . DIRECTORY_SEPARATOR, $root . DIRECTORY_SEPARATOR))
) {
    respond(500, 'Storage directory must be outside the web document root.');
}
if (!@chmod($root, 0700)) {
    respond(500, 'Storage directory permissions could not be secured.');
}

$temporaryDir = $root . DIRECTORY_SEPARATOR . '.r2s-tmp';
if (is_link($temporaryDir) || (!is_dir($temporaryDir) && !@mkdir($temporaryDir, 0700))) {
    respond(500, 'Temporary upload directory is not available.');
}
if (!@chmod($temporaryDir, 0700)) {
    respond(500, 'Temporary upload directory permissions could not be secured.');
}

if (!in_array($method, ['GET', 'HEAD', 'PUT', 'POST', 'DELETE'], true)) {
    header('Allow: GET, HEAD, PUT, POST, DELETE');
    respond(405, 'Method not allowed.');
}
$key = object_key($_GET['key'] ?? null);

// Chunked uploads: objects larger than one request may carry (the web server's body limit,
// its timeouts) are sent in parts appended in order to a temporary file, then moved in place.
//   PUT    ?key=K&upload=ID&offset=N   a part, written at byte N (N <= bytes received so far:
//                                      a part sent again replaces it and what followed)
//   POST   ?key=K&upload=ID&size=S     complete: S must be the bytes received; the object
//                                      appears at K at once
//   DELETE ?key=K&upload=ID            abort
// ID: 32 lowercase hex characters chosen by the client. Uploads left unfinished are removed
// after a day.
$uploadId = $_GET['upload'] ?? null;
if ($uploadId !== null) {
    if (!is_string($uploadId) || !preg_match('/^[a-f0-9]{32}$/D', $uploadId)) {
        respond(400, 'Invalid upload id.');
    }
    $partialPath = $temporaryDir . DIRECTORY_SEPARATOR . 'multipart-'
        . hash('sha256', $key . "\n" . $uploadId);
    clearstatcache(true, $partialPath);
    if (is_link($partialPath)) {
        respond(400, 'Invalid upload.');
    }

    if ($method === 'PUT') {
        $offsetParam = $_GET['offset'] ?? null;
        if (!is_string($offsetParam) || !ctype_digit($offsetParam) || strlen($offsetParam) > 18) {
            respond(400, 'A numeric offset is required.');
        }
        $offset = (int) $offsetParam;
        $contentLength = $_SERVER['CONTENT_LENGTH'] ?? null;
        if (!is_string($contentLength) || !ctype_digit($contentLength)) {
            respond(411, 'Content-Length is required for uploads.');
        }
        $expectedBytes = (int) $contentLength;
        if ($expectedBytes > $config['max_object_bytes'] - $offset) {
            respond(413, 'Object exceeds the configured size limit.');
        }
        $receivedBytes = is_file($partialPath) ? filesize($partialPath) : 0;
        if ($receivedBytes === false) {
            respond(500, 'Could not read the upload.');
        }
        if ($offset > $receivedBytes) {
            respond(409, 'Upload offset is beyond the data received so far.');
        }
        if ($offset === 0) {
            foreach (glob($temporaryDir . DIRECTORY_SEPARATOR . 'multipart-*') ?: [] as $stale) {
                if (is_file($stale) && !is_link($stale) && filemtime($stale) < time() - 86400) {
                    @unlink($stale);
                }
            }
        }

        $input = @fopen('php://input', 'rb');
        $output = @fopen($partialPath, 'c+b');
        if ($input === false || $output === false || fseek($output, $offset) !== 0) {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($output)) {
                fclose($output);
            }
            respond(500, 'Could not start the upload part.');
        }
        @chmod($partialPath, 0600);
        // A part failing leaves the upload as it was before it
        $fail = static function (int $status, string $message) use ($input, $output, $offset): never {
            fclose($input);
            ftruncate($output, $offset);
            fclose($output);
            respond($status, $message);
        };

        $copiedBytes = 0;
        $bodyHash = hash_init('sha256');
        while (!feof($input)) {
            $chunk = fread($input, min(1024 * 1024, $expectedBytes + 1 - $copiedBytes));
            if ($chunk === false) {
                $fail(500, 'Could not read the upload.');
            }
            if ($chunk === '') {
                break;
            }
            $copiedBytes += strlen($chunk);
            if ($copiedBytes > $expectedBytes) {
                $fail(400, 'Upload size does not match Content-Length.');
            }
            hash_update($bodyHash, $chunk);
            $written = 0;
            while ($written < strlen($chunk)) {
                $count = fwrite($output, substr($chunk, $written));
                if ($count === false || $count === 0) {
                    $fail(500, 'Could not store the upload part.');
                }
                $written += $count;
            }
        }
        if ($copiedBytes !== $expectedBytes) {
            $fail(400, 'Upload size does not match Content-Length.');
        }
        if ($authType === 'key-pair' && !hash_equals(hash_final($bodyHash), $payloadHash)) {
            $fail(400, 'Upload body does not match its signed digest.');
        }
        if (!fflush($output) || !ftruncate($output, $offset + $copiedBytes)) {
            $fail(500, 'Could not finish the upload part.');
        }
        fclose($input);
        fclose($output);
        header('X-R2S-Upload-Size: ' . ($offset + $copiedBytes));
        http_response_code(204);
        exit;
    }

    if ($method === 'POST') {
        $sizeParam = $_GET['size'] ?? null;
        if (!is_string($sizeParam) || !ctype_digit($sizeParam) || strlen($sizeParam) > 18) {
            respond(400, 'A numeric size is required.');
        }
        if (!is_file($partialPath)) {
            respond(404, 'Upload not found.');
        }
        $receivedBytes = filesize($partialPath);
        if ($receivedBytes !== (int) $sizeParam) {
            respond(409, 'Upload size does not match the data received.');
        }
        if ($receivedBytes > $config['max_object_bytes']) {
            respond(413, 'Object exceeds the configured size limit.');
        }
        $path = object_path($root, $key, true);
        if (is_dir($path) || !@rename($partialPath, $path)) {
            respond(500, 'Could not store the object.');
        }
        http_response_code(201);
        exit;
    }

    if ($method === 'DELETE') {
        if (is_file($partialPath) && !@unlink($partialPath)) {
            respond(500, 'Could not abort the upload.');
        }
        http_response_code(204);
        exit;
    }

    respond(400, 'An upload id is only for PUT, POST and DELETE.');
}
if ($method === 'POST') {
    header('Allow: GET, HEAD, PUT, DELETE');
    respond(405, 'POST completes a chunked upload: an upload id is required.');
}
$path = object_path($root, $key, $method === 'PUT');

if ($method === 'PUT') {
    $contentLength = $_SERVER['CONTENT_LENGTH'] ?? null;
    if (!is_string($contentLength) || !ctype_digit($contentLength)) {
        respond(411, 'Content-Length is required for uploads.');
    }
    $expectedBytes = (int) $contentLength;
    if ($expectedBytes > $config['max_object_bytes']) {
        respond(413, 'Object exceeds the configured size limit.');
    }

    $input = @fopen('php://input', 'rb');
    $temporaryPath = @tempnam($temporaryDir, 'upload-');
    // An upload cut short (client gone, PHP stopped by a host limit) leaves no partial file
    if (is_string($temporaryPath)) {
        register_shutdown_function(static function () use ($temporaryPath): void {
            if (is_file($temporaryPath)) {
                @unlink($temporaryPath);
            }
        });
    }
    $output = $temporaryPath === false ? false : @fopen($temporaryPath, 'wb');
    if ($input === false || $output === false) {
        if (is_resource($input)) {
            fclose($input);
        }
        if (is_resource($output)) {
            fclose($output);
        }
        if (is_string($temporaryPath)) {
            @unlink($temporaryPath);
        }
        respond(500, 'Could not start the upload.');
    }

    $copiedBytes = 0;
    $bodyHash = hash_init('sha256');
    while (!feof($input)) {
        $chunk = fread($input, min(1024 * 1024, $config['max_object_bytes'] + 1 - $copiedBytes));
        if ($chunk === false) {
            fclose($input);
            fclose($output);
            @unlink($temporaryPath);
            respond(500, 'Could not read the upload.');
        }
        if ($chunk === '') {
            break;
        }
        $copiedBytes += strlen($chunk);
        if ($copiedBytes > $config['max_object_bytes']) {
            fclose($input);
            fclose($output);
            @unlink($temporaryPath);
            respond(413, 'Object exceeds the configured size limit.');
        }
        hash_update($bodyHash, $chunk);
        $offset = 0;
        while ($offset < strlen($chunk)) {
            $written = fwrite($output, substr($chunk, $offset));
            if ($written === false || $written === 0) {
                fclose($input);
                fclose($output);
                @unlink($temporaryPath);
                respond(500, 'Could not store the upload.');
            }
            $offset += $written;
        }
    }
    fclose($input);
    $flushed = fflush($output);
    fclose($output);
    if (!$flushed) {
        @unlink($temporaryPath);
        respond(500, 'Could not finish the upload.');
    }
    if ($copiedBytes !== $expectedBytes) {
        @unlink($temporaryPath);
        respond(400, 'Upload size does not match Content-Length.');
    }
    if ($authType === 'key-pair' && !hash_equals(hash_final($bodyHash), $payloadHash)) {
        @unlink($temporaryPath);
        respond(400, 'Upload body does not match its signed digest.');
    }
    if (is_dir($path) || !@rename($temporaryPath, $path)) {
        @unlink($temporaryPath);
        respond(500, 'Could not store the object.');
    }

    http_response_code(201);
    exit;
}

if ($method === 'GET' || $method === 'HEAD') {
    clearstatcache(true, $path);
    if (!is_file($path) || is_link($path)) {
        respond(404, 'Object not found.');
    }
    $fileSize = filesize($path);
    $modified = filemtime($path);
    if ($fileSize === false || $modified === false) {
        respond(500, 'Could not read object metadata.');
    }

    $start = 0;
    $length = $fileSize;
    if ($rangeHeader !== null) {
        if (!preg_match('/^bytes=(\d*)-(\d*)$/D', $rangeHeader, $rangeParts)
            || ($rangeParts[1] === '' && $rangeParts[2] === '')
        ) {
            header('Content-Range: bytes */' . $fileSize);
            respond(416, 'Invalid byte range.');
        }

        if ($rangeParts[1] === '') {
            $suffixLength = (int) $rangeParts[2];
            if ($suffixLength <= 0 || $fileSize === 0) {
                header('Content-Range: bytes */' . $fileSize);
                respond(416, 'Byte range is not satisfiable.');
            }
            $length = min($suffixLength, $fileSize);
            $start = $fileSize - $length;
        } else {
            $start = (int) $rangeParts[1];
            $end = $rangeParts[2] === '' ? $fileSize - 1 : (int) $rangeParts[2];
            if ($start >= $fileSize || $end < $start) {
                header('Content-Range: bytes */' . $fileSize);
                respond(416, 'Byte range is not satisfiable.');
            }
            $end = min($end, $fileSize - 1);
            $length = $end - $start + 1;
        }
        http_response_code(206);
        header("Content-Range: bytes $start-" . ($start + $length - 1) . '/' . $fileSize);
    }

    header('Accept-Ranges: bytes');
    header('Content-Length: ' . $length);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $modified) . ' GMT');
    header('Content-Type: application/octet-stream');
    header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode(basename($key)));
    header("Content-Security-Policy: sandbox");
    if ($method === 'GET') {
        stream_object($path, $start, $length);
    }
    exit;
}

if ($method === 'DELETE') {
    clearstatcache(true, $path);
    if (!is_file($path) || is_link($path)) {
        respond(404, 'Object not found.');
    }
    if (!@unlink($path)) {
        respond(500, 'Could not delete the object.');
    }

    $directory = dirname($path);
    while ($directory !== $root && str_starts_with($directory, $root . DIRECTORY_SEPARATOR)) {
        if (!@rmdir($directory)) {
            break;
        }
        $directory = dirname($directory);
    }
    http_response_code(204);
    exit;
}

header('Allow: GET, HEAD, PUT, DELETE');
respond(405, 'Method not allowed.');
