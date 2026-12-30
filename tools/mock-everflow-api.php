<?php
/**
 * Local stand-in for Everflow's tracking-link endpoint, for
 * tools/test-everflow-link-errors.php only (php -S 127.0.0.1:<port> this file).
 * The path picks the canned answer; each request's shape is appended to
 * MOCK_EF_LOG with the key reduced to "present", never stored.
 */
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$raw  = (string) file_get_contents('php://input');
$log  = getenv('MOCK_EF_LOG');
if (is_string($log) && $log !== '') {
    file_put_contents($log, json_encode([
        'path'         => $path,
        'method'       => $_SERVER['REQUEST_METHOD'] ?? '',
        'content_type' => $_SERVER['CONTENT_TYPE'] ?? ($_SERVER['HTTP_CONTENT_TYPE'] ?? ''),
        'key_present'  => ($_SERVER['HTTP_X_EFLOW_API_KEY'] ?? '') !== '',
        'body'         => json_decode($raw, true),
    ]) . "\n", FILE_APPEND | LOCK_EX);
}

header('Content-Type: application/json');
switch ($path) {
    case '/ok':
        echo json_encode(['url' => 'https://www.f0cg2trk.com/MOCK1071/MOCKOFFER/']);
        break;
    case '/not-approved':
        http_response_code(400);
        echo json_encode(['error' => "The affiliate can't run this offer"]);
        break;
    case '/bad-request':
        http_response_code(400);
        echo json_encode(['error' => 'network_offer_id is required; lead jane@example.com']);
        break;
    case '/server-error':
        http_response_code(500);
        echo '<html>upstream exploded</html>';
        break;
    case '/malformed':
        echo '{"url": ';
        break;
    case '/http-url':
        echo json_encode(['url' => 'http://www.f0cg2trk.com/MOCK1071/MOCKOFFER/']);
        break;
    case '/slow':
        sleep(3);
        echo json_encode(['url' => 'https://www.f0cg2trk.com/MOCK1071/MOCKOFFER/']);
        break;
    default:
        http_response_code(404);
        echo json_encode(['error' => 'not found']);
}
