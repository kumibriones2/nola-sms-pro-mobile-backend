<?php
// oauth_start.php
$uid = $_GET['uid'] ?? '';
if ($uid === '') { die('Missing uid'); }

$clientId = 'YOUR_GHL_CLIENT_ID';
$redirectUri = 'http://192.168.100.166/nola_backend/ghl/oauth_callback.php';

$state = base64_encode(json_encode([
  'uid' => $uid,
  'ts' => time()
]));

// scopes depend on your app; contacts usually needs contacts.readonly or contacts.read
$scope = urlencode('contacts.readonly');

$authUrl =
  "https://marketplace.gohighlevel.com/oauth/chooselocation" .
  "?response_type=code" .
  "&client_id=" . urlencode($clientId) .
  "&redirect_uri=" . urlencode($redirectUri) .
  "&scope=$scope" .
  "&state=" . urlencode($state);

header("Location: $authUrl");
exit;