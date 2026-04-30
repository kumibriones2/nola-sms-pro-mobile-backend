<?php
session_start();

// Get the Firebase UID from the query parameter
$uid = $_GET['uid'] ?? '';
if (empty($uid)) {
    http_response_code(400);
    die('Missing uid');
}

// Store UID in session for later (or encode in state)
$_SESSION['oauth_uid'] = $uid;

// Your GHL app credentials – use environment variables!
$clientId = getenv('GHL_CLIENT_ID') ?: 'YOUR_GHL_CLIENT_ID';
$clientSecret = getenv('GHL_CLIENT_SECRET') ?: 'YOUR_GHL_CLIENT_SECRET';

// IMPORTANT: This must match EXACTLY what you set in GHL Marketplace > App > Redirect URI
$redirectUri = 'https://nola-mobile-backend-116662437564.us-central1.run.app/ghl/oauth_callback.php';
$scope = 'contacts.readonly contacts.write';
$userType = 'Location'; // or 'Company' for agency level

// Generate state to prevent CSRF – encode the UID inside
$stateData = json_encode(['uid' => $uid, 'time' => time()]);
$state = base64_encode($stateData);
$_SESSION['oauth_state'] = $state;

$authUrl = 'https://marketplace.leadconnectorhq.com/oauth/chooselocation?' . http_build_query([
    'client_id' => $clientId,
    'response_type' => 'code',
    'redirect_uri' => $redirectUri,
    'scope' => $scope,
    'user_type' => $userType,
    'state' => $state,
]);

header('Location: ' . $authUrl);
exit;