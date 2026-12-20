<?php
declare(strict_types=1);

$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url(is_string($requestUri) ? $requestUri : '/', PHP_URL_PATH);
$path = is_string($path) ? $path : '/';
$serverPort = $_SERVER['SERVER_PORT'] ?? 80;
$serverPort = is_int($serverPort) || is_string($serverPort) ? (int) $serverPort : 80;

if ($path === '/status/404') {
    http_response_code(404);
    header('Content-Type: text/plain');
    echo 'not found';
    return;
}

if ($path === '/status/503') {
    http_response_code(503);
    header('Retry-After: 0');
    echo 'unavailable';
    return;
}

if ($path === '/binary') {
    header('Content-Type: application/octet-stream');
    echo "\x00\x01\xfe\xffbinary";
    return;
}

if ($path === '/echo-method') {
    header('Content-Type: text/plain');
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    echo is_string($method) ? $method : '';
    return;
}

if ($path === '/echo') {
    header('Content-Type: application/octet-stream');
    echo file_get_contents('php://input');
    return;
}

if ($path === '/echo-headers') {
    header('Content-Type: application/json');
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    echo json_encode($headers, JSON_THROW_ON_ERROR);
    return;
}

if ($path === '/large') {
    header('Content-Type: application/octet-stream');
    echo str_repeat('x', 4096);
    return;
}

if ($path === '/large-headers') {
    header('X-Synthetic-Large: ' . str_repeat('h', 2048));
    echo 'bounded';
    return;
}

if ($path === '/truncated') {
    header('Content-Length: 100');
    echo 'partial synthetic response';
    return;
}

if ($path === '/duplicate-headers') {
    header('Set-Cookie: first=synthetic', false);
    header('Set-Cookie: second=synthetic', false);
    echo 'duplicates';
    return;
}

if ($path === '/slow') {
    usleep(250000);
    echo 'late';
    return;
}

if ($path === '/redirect/relative') {
    http_response_code(302);
    header('Location: ../binary');
    return;
}

if ($path === '/redirect/cross-safe') {
    http_response_code(303);
    header('Location: http://other.test:' . $serverPort . '/echo-headers');
    return;
}

if ($path === '/redirect/cross-body') {
    http_response_code(307);
    header('Location: http://other.test:' . $serverPort . '/echo');
    return;
}

if ($path === '/redirect/disallowed') {
    http_response_code(302);
    header('Location: http://blocked.test:' . $serverPort . '/binary');
    return;
}

header('Content-Type: text/plain');
echo 'ok';
