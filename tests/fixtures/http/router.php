<?php

// PHP's built-in server, for StreamTransportTest: echoes the request, or
// answers with a redirect.

if ($_SERVER['REQUEST_URI'] === '/redirect') {
    header('Location: https://elsewhere.example.com/api', true, 301);
    exit;
}

http_response_code($_SERVER['REQUEST_URI'] === '/refused' ? 422 : 202);
header('Content-Type: application/json');

echo json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'site' => $_SERVER['HTTP_X_TORTUGA_SITE'] ?? null,
    'content_type' => $_SERVER['CONTENT_TYPE'] ?? null,
    'body' => file_get_contents('php://input'),
]);
