<?php
// Tiny mock of the WhatsApp Cloud API for local tests. Run: php -S 127.0.0.1:9090 mock_graph.php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = json_decode(file_get_contents('php://input') ?: '[]', true) ?: [];
header('Content-Type: application/json');
file_put_contents('/tmp/mock_graph.log', date('H:i:s') . ' ' . $_SERVER['REQUEST_METHOD'] . ' ' . $path . ' ' . json_encode($body) . "\n", FILE_APPEND);

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (str_contains($auth, 'BADTOKEN')) { http_response_code(401); echo json_encode(['error' => ['message' => 'Invalid OAuth access token', 'code' => 190]]); exit; }

if (preg_match('#/messages$#', $path)) {
    if (($body['to'] ?? '') === '910000000000') { http_response_code(400); echo json_encode(['error' => ['message' => 'Recipient phone number not in allowed list', 'code' => 131030]]); exit; }
    if (isset($body['status'])) { echo json_encode(['success' => true]); exit; }
    echo json_encode(['messaging_product' => 'whatsapp', 'contacts' => [['input' => $body['to'], 'wa_id' => $body['to']]], 'messages' => [['id' => 'wamid.MOCK' . bin2hex(random_bytes(6))]]]);
    exit;
}
if (preg_match('#/message_templates$#', $path)) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') { echo json_encode(['id' => '999', 'status' => 'PENDING', 'category' => $body['category']]); exit; }
    echo json_encode(['data' => [
        ['id' => '1', 'name' => 'hello_world', 'status' => 'APPROVED', 'category' => 'UTILITY', 'language' => 'en_US', 'components' => [['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Hello World'], ['type' => 'BODY', 'text' => 'Welcome and congratulations!! This message demonstrates your ability to send a WhatsApp message notification from the Cloud API.']]],
        ['id' => '2', 'name' => 'lead_followup', 'status' => 'APPROVED', 'category' => 'UTILITY', 'language' => 'en', 'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}, thanks for your interest in {{2}}. When is a good time for a quick call?']]],
        ['id' => '3', 'name' => 'diwali_offer', 'status' => 'PENDING', 'category' => 'MARKETING', 'language' => 'en', 'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}, our Diwali offer ends Sunday.']]],
    ]]);
    exit;
}
if (preg_match('#/subscribed_apps$#', $path)) { echo json_encode(['success' => true]); exit; }
if (preg_match('#/register$#', $path)) { echo json_encode(['success' => true]); exit; }
if (preg_match('#/v[\d.]+/(\d+)$#', $path, $m)) {
    echo json_encode(['display_phone_number' => '+1 555-152-4109', 'verified_name' => 'Test Number', 'quality_rating' => 'GREEN', 'id' => $m[1]]);
    exit;
}
http_response_code(404);
echo json_encode(['error' => ['message' => 'mock: unknown path ' . $path]]);
