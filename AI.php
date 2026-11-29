<?php
/* WayLynq one-prompt AI proxy.
   Put this file next to waylynq.html. Set the key on the server only:
     - environment variable ANTHROPIC_API_KEY, or
     - a file ai-config.php next to this one:  <?php return ['key' => 'sk-ant-...'];
   The page never sees the key. Only trip-planning requests are accepted. */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo '{"error":"post_only"}'; exit; }

$cfg = is_file(__DIR__ . '/ai-config.php') ? (include __DIR__ . '/ai-config.php') : [];
$key = getenv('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') ?: ($cfg['key'] ?? '');
$model = $cfg['model'] ?? (getenv('WAYLYNQ_AI_MODEL') ?: 'claude-haiku-4-5-20251001');
if (!$key) { http_response_code(503); echo '{"error":"not_configured"}'; exit; }

/* 30 requests per 10 minutes per visitor */
$ip = $_SERVER['REMOTE_ADDR'] ?? 'x';
$bucket = sys_get_temp_dir() . '/wlq_ai_' . md5($ip);
$hits = array_filter(is_file($bucket) ? (json_decode(@file_get_contents($bucket), true) ?: []) : [], fn($t) => $t > time() - 600);
if (count($hits) >= 30) { http_response_code(429); echo '{"error":"slow_down"}'; exit; }
$hits[] = time(); @file_put_contents($bucket, json_encode(array_values($hits)));

$in = json_decode(file_get_contents('php://input'), true) ?: [];
$q = trim(mb_substr((string)($in['q'] ?? ''), 0, 400));
if ($q === '') { http_response_code(400); echo '{"error":"empty"}'; exit; }
$near = $in['near'] ?? null;
$ctx = 'Local time: ' . mb_substr((string)($in['now'] ?? ''), 0, 40) . '. Language: ' . mb_substr((string)($in['locale'] ?? 'en'), 0, 12) . '.';
if (is_array($near) && is_numeric($near['lat'] ?? null) && is_numeric($near['lng'] ?? null)) {
  $ctx .= ' The driver is near latitude ' . round($near['lat'], 2) . ', longitude ' . round($near['lng'], 2) . '; prefer places near them unless they name a city or country.';
}

$schema = [
  'type' => 'object',
  'properties' => [
    'intent' => ['type' => 'string', 'enum' => ['route', 'nearest', 'stops', 'settings']],
    'say' => ['type' => 'string'],
    'destination' => ['type' => 'string', 'description' => 'One specific real place, fully expanded so a geocoder finds it, e.g. "Times Square, Manhattan, New York, NY, USA". "home" or "work" for those. Empty if none.'],
    'destinationName' => ['type' => 'string'], 'city' => ['type' => 'string'], 'country' => ['type' => 'string'],
    'lat' => ['type' => 'number', 'description' => 'Best approximate latitude of the destination, 0 if unknown'],
    'lng' => ['type' => 'number', 'description' => 'Best approximate longitude of the destination, 0 if unknown'],
    'nearestCategory' => ['type' => 'string', 'enum' => ['', 'ev', 'gas', 'food', 'fastfood', 'hospital', 'parking', 'services']],
    'origin' => ['type' => 'string'],
    'mode' => ['type' => 'string', 'enum' => ['driving', 'cycling', 'foot']],
    'stops' => ['type' => 'array', 'items' => ['type' => 'string']],
    'stopCategories' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['gas', 'ev', 'food', 'coffee', 'rest', 'shop']]],
    'showPlaces' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['food', 'fastfood', 'gas', 'ev', 'hospital', 'services', 'parking', 'safety']]],
    'departAt' => ['type' => 'string', 'description' => 'HH:MM 24h or empty'], 'arriveBy' => ['type' => 'string', 'description' => 'HH:MM 24h or empty'],
    'voice' => ['type' => 'string', 'enum' => ['', 'full', 'alerts', 'off']],
    'satellite' => ['type' => 'boolean'], 'weather' => ['type' => 'boolean'], 'radar' => ['type' => 'boolean'],
    'music' => ['type' => 'boolean'], 'start' => ['type' => 'boolean']
  ],
  'required' => ['intent', 'destination']
];
$system = 'You turn one sentence from a driver into a trip plan for a navigation app. Resolve the destination to one specific real place and expand it so it can be searched anywhere in the world. If the driver wants the closest of a kind of place (charger, fuel, food, hospital, parking, restroom) set intent "nearest" and nearestCategory. Only set fields the driver asked for; "start" only if they clearly want to set off now. "say" is one short friendly line under 18 words. ' . $ctx;

$body = json_encode([
  'model' => $model, 'max_tokens' => 600, 'system' => $system,
  'tools' => [['name' => 'plan_trip', 'description' => 'Return the trip plan.', 'input_schema' => $schema]],
  'tool_choice' => ['type' => 'tool', 'name' => 'plan_trip'],
  'messages' => [['role' => 'user', 'content' => $q]]
]);
$ch = curl_init('https://api.anthropic.com/v1/messages');
curl_setopt_array($ch, [
  CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12, CURLOPT_POSTFIELDS => $body,
  CURLOPT_HTTPHEADER => ['content-type: application/json', 'x-api-key: ' . $key, 'anthropic-version: 2023-06-01']
]);
$res = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
if ($res === false || $code >= 400) { http_response_code(502); echo json_encode(['error' => 'model_unavailable', 'status' => $code]); exit; }
$j = json_decode($res, true);
foreach (($j['content'] ?? []) as $b) {
  if (($b['type'] ?? '') === 'tool_use' && ($b['name'] ?? '') === 'plan_trip') { echo json_encode(['plan' => $b['input']]); exit; }
}
http_response_code(502); echo '{"error":"no_plan"}';
