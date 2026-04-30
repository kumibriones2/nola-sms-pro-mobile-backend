<?php

header("Content-Type: application/json; charset=utf-8");
ini_set('display_errors','0');
error_reporting(E_ALL);

require_once 'firestore_helper.php';

$uid = trim($_GET['firebase_uid'] ?? '');
$forceRefresh = isset($_GET['force_refresh']) ? filter_var($_GET['force_refresh'], FILTER_VALIDATE_BOOLEAN) : false;

if ($uid===''){
  echo json_encode([
    "ok"=>false,
    "error"=>"Missing firebase_uid"
  ]);
  exit;
}

// Get user data from Firestore
$userDoc = firestore_get_document("users/$uid");
if (!$userDoc['ok']) {
  echo json_encode([
    "ok"=>false,
    "error"=>"User not found"
  ]);
  exit;
}

$userFields = $userDoc['document'] ?? [];
$ghlConnected = $userFields['ghl_connected'] ?? false;
$accessToken = $userFields['ghl_token'] ?? '';
$locationId = $userFields['active_location_id'] ?? '';

if (!$ghlConnected || empty($accessToken) || empty($locationId)) {
  echo json_encode([
    "ok"=>false,
    "error"=>"GHL not connected",
    "disconnected"=>true
  ]);
  exit;
}

// Check if token is expired and refresh if needed
$tokenExpiry = $userFields['ghl_token_expiry'] ?? 0;
$currentTime = round(microtime(true) * 1000);

if ($tokenExpiry > 0 && $currentTime >= $tokenExpiry) {
  $refreshToken = $userFields['ghl_refresh_token'] ?? '';
  
  if (!empty($refreshToken)) {
    $clientId = getenv('GHL_CLIENT_ID');
    $clientSecret = getenv('GHL_CLIENT_SECRET');
    
    $ch = curl_init('https://services.leadconnectorhq.com/oauth/token');
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_POST => true,
      CURLOPT_POSTFIELDS => http_build_query([
        'client_id' => $clientId,
        'client_secret' => $clientSecret,
        'refresh_token' => $refreshToken,
        'grant_type' => 'refresh_token',
      ]),
      CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
      CURLOPT_TIMEOUT => 30,
    ]);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($httpCode === 200) {
      $tokenData = json_decode($response, true);
      $accessToken = $tokenData['access_token'];
      $newExpiry = round(microtime(true) * 1000) + ($tokenData['expires_in'] * 1000);
      
      // Update Firestore with new token
      firestore_set_document("users/$uid", [
        'ghl_token' => $accessToken,
        'ghl_token_expiry' => $newExpiry,
      ], true);
    }
  }
}

// If force refresh, fetch from GHL API
if ($forceRefresh) {
  $allContacts = [];
  $page = 1;
  $perPage = 100;
  $maxPages = 10;
  
  while ($page <= $maxPages) {
    $url = "https://services.leadconnectorhq.com/contacts/?" . http_build_query([
      "locationId" => $locationId,
      "limit" => $perPage,
      "page" => $page,
      "sortBy" => "dateAdded",
      "sortOrder" => "desc"
    ]);
    
    $ch = curl_init($url);
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_HTTPHEADER => [
        "Authorization: Bearer $accessToken",
        "Version: 2021-07-28",
        "Accept: application/json"
      ],
      CURLOPT_TIMEOUT => 30,
      CURLOPT_FOLLOWLOCATION => true,
    ]);
    
    $response = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($status != 200) {
      if ($status == 401) {
        echo json_encode([
          "ok" => false,
          "error" => "Token expired, please reconnect",
          "token_expired" => true
        ]);
        exit;
      }
      
      echo json_encode([
        "ok" => false,
        "error" => "GHL API error $status"
      ]);
      exit;
    }
    
    $data = json_decode($response, true);
    $contacts = $data['contacts'] ?? $data['data']['contacts'] ?? [];
    
    if (empty($contacts)) {
      break;
    }
    
    $allContacts = array_merge($allContacts, $contacts);
    
    // Save to Firestore cache
    $now = round(microtime(true) * 1000);
    foreach ($contacts as $contact) {
      $contactPath = "users/$uid/ghl_contacts/{$contact['id']}";
      firestore_set_document($contactPath, array_merge($contact, [
        'synced_at' => $now,
      ]), true);
    }
    
    if (count($contacts) < $perPage) {
      break;
    }
    
    $page++;
  }
  
  // Update sync metadata
  firestore_set_document("users/$uid/ghl_sync/metadata", [
    'last_contact_sync' => round(microtime(true) * 1000),
    'total_contacts' => count($allContacts),
    'sync_status' => 'completed',
  ], true);
  
  echo json_encode([
    "ok" => true,
    "total" => count($allContacts),
    "contacts" => $allContacts,
    "synced_at" => date('c')
  ]);
  exit;
} else {
  // Get cached contacts from Firestore
  $contactsQuery = [
    "from" => [["collectionId" => "ghl_contacts"]],
    "parent" => "users/$uid",
    "orderBy" => [
      ["field" => ["fieldPath" => "dateAdded"], "direction" => "DESCENDING"]
    ]
  ];
  
  $result = firestore_run_query($contactsQuery);
  
  if ($result['ok']) {
    $cachedContacts = $result['documents'] ?? [];
    echo json_encode([
      "ok" => true,
      "total" => count($cachedContacts),
      "contacts" => $cachedContacts,
      "from_cache" => true,
      "synced_at" => date('c')
    ]);
  } else {
    echo json_encode([
      "ok" => false,
      "error" => "Failed to get cached contacts"
    ]);
  }
  exit;
}