<?php
declare(strict_types=1);

$allowedOrigins = ['https://vindem.tech', 'https://www.vindem.tech', 'http://693filler.com', 'http://www.693filler.com', 'https://693filler.com', 'https://www.693filler.com'];
$origin = $_SERVER['HTTP_ORIGIN'] ?? 'https://vindem.tech';
$responseOrigin = in_array($origin, $allowedOrigins, true) ? $origin : 'https://vindem.tech';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: ' . $responseOrigin);
header('Vary: Origin');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Allow-Methods: POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    header('X-Vindem-Contact-Protocol: relay-v2');
    header('Cache-Control: no-store');
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

function request_origin(): string
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';

    if ($origin !== '') {
        return strtolower(rtrim($origin, '/'));
    }

    $referer = $_SERVER['HTTP_REFERER'] ?? '';

    if ($referer === '') {
        return '';
    }

    $scheme = parse_url($referer, PHP_URL_SCHEME);
    $host = parse_url($referer, PHP_URL_HOST);
    $port = parse_url($referer, PHP_URL_PORT);

    if (!$scheme || !$host) {
        return '';
    }

    $source = strtolower($scheme . '://' . $host);

    if ($port) {
        $source .= ':' . $port;
    }

    return $source;
}

function response_error(int $status, string $message): void
{
    http_response_code($status);
    echo json_encode(['success' => false, 'message' => $message]);
    exit;
}

function relay_nonce(string $body, string $origin): ?string
{
    $claim = $_SERVER['HTTP_X_VINDEM_RELAY'] ?? '';
    if ($claim === '') {
        return null; // Preserve the existing path until both servers are configured.
    }
    if ($origin !== 'https://693filler.com'
        || !preg_match('/\A([0-9]{10})\.([0-9a-f]{32})\.([A-Za-z0-9_-]{342,683})\z/D', $claim, $parts)
        || abs(time() - (int)$parts[1]) > 300) {
        response_error(403, 'Request source is not allowed.');
    }

    $pem = getenv('VINDEM_CONTACT_RELAY_PUBLIC_KEY');
    $docRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    if ((!is_string($pem) || trim($pem) === '') && is_string($docRoot)
        && str_starts_with(realpath(__DIR__) . '/', $docRoot . '/')) {
        $path = dirname($docRoot) . '/.vindem-contact-relay-public.pem';
        $mode = @fileperms($path);
        if (!is_link($path) && is_file($path) && is_int($mode) && ($mode & 0022) === 0) {
            $pem = @file_get_contents($path, false, null, 0, 4097);
        }
    }
    $pem = is_string($pem) ? trim(str_replace('\n', "\n", $pem)) : '';
    $key = extension_loaded('openssl') && strlen($pem) <= 4096 && str_starts_with($pem, '-----BEGIN PUBLIC KEY-----')
        ? @openssl_pkey_get_public($pem) : false;
    $details = $key !== false ? openssl_pkey_get_details($key) : false;
    if (!is_array($details) || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] < 2048 || $details['bits'] > 4096) {
        response_error(503, 'Contact form temporarily unavailable. Please try again later.');
    }

    $signature = base64_decode(strtr($parts[3], '-_', '+/'), true);
    if (!is_string($signature) || strlen($signature) !== intdiv($details['bits'] + 7, 8)
        || rtrim(strtr(base64_encode($signature), '+/', '-_'), '=') !== $parts[3]
        || openssl_verify($parts[1] . '.' . $parts[2] . '.' . $body, $signature, $key, OPENSSL_ALGO_SHA256) !== 1) {
        response_error(403, 'Request source is not allowed.');
    }
    return $parts[2];
}

function enforce_rate_limit(?string $nonce): void
{
    // Use the server's peer address, not caller-supplied forwarding headers.
    // A proxy may normalize REMOTE_ADDR at the web server, if configured.
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $packed = filter_var($ip, FILTER_VALIDATE_IP) ? inet_pton($ip) : false;
    if (is_string($packed) && strlen($packed) === 16) {
        $packed = substr($packed, 0, 8); // Group IPv6 privacy addresses by /64.
    }
    $key = $nonce === null ? hash('sha256', $packed === false ? 'unknown' : $packed) : 'verified-693filler';
    $directory = sys_get_temp_dir() . '/vindem-contact-' . hash('sha256', __DIR__);

    if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
        response_error(503, 'Contact form temporarily unavailable. Please try again later.');
    }

    $dirMode = @fileperms($directory);
    if (is_link($directory) || !is_int($dirMode) || ($dirMode & 0077) !== 0) {
        response_error(503, 'Contact form temporarily unavailable. Please try again later.');
    }
    $path = $directory . '/budget.json';
    if (is_link($path) || (file_exists($path) && !is_file($path))) {
        response_error(503, 'Contact form temporarily unavailable. Please try again later.');
    }
    $oldUmask = umask(0077);
    $handle = @fopen($path, 'c+');
    umask($oldUmask);
    if (!$handle || !flock($handle, LOCK_EX)) {
        response_error(503, 'Contact form temporarily unavailable. Please try again later.');
    }

    $cutoff = time() - 3600;
    $raw = stream_get_contents($handle, 16385);
    $decoded = $raw === '' ? [] : (is_string($raw) ? json_decode($raw, true) : null);
    if (!is_array($decoded) || !is_string($raw) || strlen($raw) > 16384) {
        response_error(503, 'Contact form temporarily unavailable. Please try again later.');
    }
    $entries = array_values(array_filter($decoded, static function ($entry) use ($cutoff): bool {
        return is_array($entry) && isset($entry[0], $entry[1])
            && is_int($entry[0]) && $entry[0] > $cutoff && is_string($entry[1]);
    }));
    $peerCount = count(array_filter($entries, static fn(array $entry): bool => $entry[1] === $key));
    if ($nonce !== null && in_array($nonce, array_column($entries, 2), true)) {
        response_error(409, 'Request already handled.');
    }
    if ($peerCount >= ($nonce === null ? 8 : 30) || count($entries) >= 60) {
        header('Retry-After: 3600');
        response_error(429, 'Too many requests. Please try again later.');
    }

    $entries[] = [time(), $key, $nonce];
    $data = json_encode($entries);
    if (!is_string($data) || !rewind($handle) || !ftruncate($handle, 0)
        || fwrite($handle, $data) !== strlen($data) || !fflush($handle)) {
        response_error(503, 'Contact form temporarily unavailable. Please try again later.');
    }
    fclose($handle);
}

$requestOrigin = request_origin();
if (!in_array($requestOrigin, $allowedOrigins, true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Request source is not allowed.']);
    exit;
}

$rawInput = file_get_contents('php://input', false, null, 0, 16385);
if ($rawInput === false || strlen($rawInput) > 16384) {
    response_error(413, 'Request body is too large.');
}
$relayNonce = relay_nonce($rawInput, $requestOrigin);
$input = json_decode($rawInput, true);

if (!is_array($input)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid request body.']);
    exit;
}

function clean_input($value): string
{
    return is_string($value) ? trim($value) : '';
}

if (clean_input($input['botcheck'] ?? '') !== '') {
    echo json_encode(['success' => true]);
    exit;
}

$name = clean_input($input['name'] ?? '');
$company = clean_input($input['company'] ?? '');
$email = clean_input($input['email'] ?? '');
$interest = clean_input($input['interest'] ?? '');
$message = clean_input($input['message'] ?? '');

if ($name === '' || $email === '' || $interest === '' || $message === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Please complete the required fields.']);
    exit;
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Please enter a valid email address.']);
    exit;
}

if (strlen($name) > 200 || strlen($company) > 200 || strlen($interest) > 200
    || strlen($email) > 254 || strlen($message) > 8000) {
    response_error(400, 'One or more fields exceed the allowed length.');
}

enforce_rate_limit($relayNonce);

$to = 'info@vindem.tech';
$subject = 'New inquiry from vindem.tech';
$body = implode("\n", [
    'New inquiry from vindem.tech',
    '',
    'Name: ' . $name,
    'Company: ' . ($company !== '' ? $company : 'Not provided'),
    'Email: ' . $email,
    'Area of interest: ' . $interest,
    '',
    'Project details:',
    $message,
]);
$headers = [
    'From: Vindem Labs <info@vindem.tech>',
    'Reply-To: ' . $email,
    'Content-Type: text/plain; charset=UTF-8',
    'X-Mailer: PHP/' . phpversion(),
];

$sent = mail($to, $subject, $body, implode("\r\n", $headers));

if (!$sent) {
    http_response_code(502);
    echo json_encode(['success' => false, 'message' => 'Unable to send message right now.']);
    exit;
}

echo json_encode(['success' => true]);
