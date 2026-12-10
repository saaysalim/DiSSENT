<?php
/*
 * Help assistant answers as JSON (plan phase 2, 10/12/2026), used by assets/JavaScript/help.js.
 *   POST q=<question>  ->  {status, items: [{id, q, excerpt, section_title}], source}
 * Public: visitors without an account can ask too. Read-only: nothing but daily counts and the
 * per-minute limit is saved, never the question (backend/help.php).
 */
require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/content.php';
require_once __DIR__ . '/../backend/help.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(array('status' => 'invalid', 'items' => array()));
    exit();
}

// Only from DiSSENT's own pages (browsers send Origin with fetch POST requests).
$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
$host = (string) ($_SERVER['HTTP_HOST'] ?? '');
if ($origin !== '' && parse_url($origin, PHP_URL_HOST) . (parse_url($origin, PHP_URL_PORT) ? ':' . parse_url($origin, PHP_URL_PORT) : '') !== $host) {
    http_response_code(403);
    echo json_encode(array('status' => 'invalid', 'items' => array()));
    exit();
}

try {
    $result = help_answer($_POST['q'] ?? '');
} catch (Throwable $error) {
    error_log('DiSSENT: help assistant failed: ' . get_class($error));
    $result = array('status' => 'none', 'items' => array(), 'source' => '');
}

if ($result['status'] === 'limited') {
    http_response_code(429);
}
echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
