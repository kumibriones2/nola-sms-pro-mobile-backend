<?php
header("Content-Type: text/html; charset=utf-8");

$code = $_GET['code'] ?? '';
$state = $_GET['state'] ?? '';

if ($code === '' || $state === '') {
  http_response_code(400);
  echo "Missing code/state";
  exit;
}

$decoded = json_decode(base64_decode($state), true);
$uid = $decoded['uid'] ?? '';
if ($uid === '') {
  http_response_code(400);
  echo "Invalid state";
  exit;
}

$clientId = 'YOUR_GHL_CLIENT_ID';
$clientSecret = 'YOUR_GHL_CLIENT_SECRET';
$redirectUri = 'http://192.168.100.166/nola_backend/ghl/oauth_callback.php';

$tokenUrl = "https://services.leadconnectorhq.com/oauth/token";

$payload = http_build_query([
  "grant_type" => "authorization_code",
  "client_id" => $clientId,
  "client_secret" => $clientSecret,
  "code" => $code,
  "redirect_uri" => $redirectUri,
]);

$ch = curl_init($tokenUrl);
curl_setopt_array($ch, [
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_POST => true,
  CURLOPT_POSTFIELDS => $payload,
  CURLOPT_HTTPHEADER => [
    "Content-Type: application/x-www-form-urlencoded"
  ],
]);

$res = curl_exec($ch);
$err = curl_error($ch);
curl_close($ch);

if ($res === false) {
  http_response_code(500);
  echo "Curl error: " . htmlspecialchars($err);
  exit;
}

$data = json_decode($res, true);
if (!is_array($data) || empty($data['access_token'])) {
  http_response_code(500);
  echo "Token exchange failed: " . htmlspecialchars($res);
  exit;
}

// Save tokens in Firestore under users/{uid}/integrations/ghl
// ---- Use your existing Firestore init code (you already have service account setup) ----
// For now, pseudo-save:
file_put_contents(__DIR__."/token_$uid.json", json_encode($data)); // replace with Firestore save

echo "<h2>Connected!</h2><p>You can now return to the app.</p>";