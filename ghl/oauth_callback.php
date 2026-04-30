<?php
require_once __DIR__ . '/../webhook/firestore_client.php';
require_once __DIR__ . '/../firestore_helper.php'; // Add this line

header('Content-Type: application/json');

$code = $_GET['code'] ?? '';
$state = $_GET['state'] ?? '';

if (empty($code) || empty($state)) {
    http_response_code(400);
    die(json_encode(['error' => 'Missing code or state']));
}

$stateData = json_decode(base64_decode($state), true);
$uid = $stateData['uid'] ?? '';
if (empty($uid)) {
    http_response_code(400);
    die(json_encode(['error' => 'Invalid state – no uid']));
}

$clientId = getenv('GHL_CLIENT_ID');
$clientSecret = getenv('GHL_CLIENT_SECRET');
if (!$clientId || !$clientSecret) {
    http_response_code(500);
    die(json_encode(['error' => 'Server configuration error']));
}

$redirectUri = 'https://nola-mobile-backend-116662437564.us-central1.run.app/ghl/oauth_callback.php';

$payload = http_build_query([
    'grant_type'    => 'authorization_code',
    'client_id'     => $clientId,
    'client_secret' => $clientSecret,
    'code'          => $code,
    'redirect_uri'  => $redirectUri,
    'user_type'     => 'Location',
]);

$ch = curl_init('https://services.leadconnectorhq.com/oauth/token');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $payload,
    CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
    CURLOPT_TIMEOUT        => 30,
]);
$response = curl_exec($ch);
$error = curl_error($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($response === false || $httpCode !== 200) {
    error_log("Token exchange failed: $error");
    http_response_code(500);
    die(json_encode(['error' => "Token exchange failed: $error"]));
}

$data = json_decode($response, true);
if (empty($data['access_token'])) {
    error_log("Invalid token response: " . json_encode($data));
    http_response_code(500);
    die(json_encode(['error' => 'Invalid token response', 'details' => $data]));
}

try {
    $db = get_firestore();
    $expiresIn = (int)($data['expires_in'] ?? 86400);
    $now = new DateTimeImmutable();
    $expiresAt = $now->modify("+$expiresIn seconds");

    $locationId = $data['locationId'] ?? $data['location_id'] ?? '';
    $companyId  = $data['companyId'] ?? $data['company_id'] ?? '';

    // Get location name and additional info
    $locationName = '';
    $locationEmail = '';
    $locationPhone = '';
    
    if ($locationId) {
        $chLoc = curl_init("https://services.leadconnectorhq.com/locations/$locationId");
        curl_setopt_array($chLoc, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $data['access_token'],
                'Version: 2021-07-28',
                'Accept: application/json',
            ],
            CURLOPT_TIMEOUT => 15,
        ]);
        $locResponse = curl_exec($chLoc);
        $locHttpCode = curl_getinfo($chLoc, CURLINFO_HTTP_CODE);
        curl_close($chLoc);
        
        if ($locHttpCode === 200) {
            $locData = json_decode($locResponse, true);
            $locationName = $locData['name'] ?? $locData['location']['name'] ?? '';
            $locationEmail = $locData['email'] ?? $locData['location']['email'] ?? '';
            $locationPhone = $locData['phone'] ?? $locData['location']['phone'] ?? '';
        }
    }

    // Save to integrations subcollection
    $connectionData = [
        'access_token'  => $data['access_token'],
        'refresh_token' => $data['refresh_token'],
        'expires_at'    => $expiresAt->getTimestamp() * 1000, // Store as milliseconds
        'scope'         => $data['scope'] ?? '',
        'location_id'   => $locationId,
        'location_name' => $locationName,
        'location_email' => $locationEmail,
        'location_phone' => $locationPhone,
        'company_id'    => $companyId,
        'connected_at'  => $now->getTimestamp() * 1000,
        'updated_at'    => $now->getTimestamp() * 1000,
    ];
    
    // Save to Firestore using firestore_helper functions
    $integrationPath = "users/$uid/integrations/ghl";
    firestore_set_document($integrationPath, $connectionData, true);
    
    // Also update main user document for quick access
    $userData = [
        'ghl_connected' => true,
        'ghl_token' => $data['access_token'],
        'ghl_refresh_token' => $data['refresh_token'],
        'ghl_token_expiry' => $expiresAt->getTimestamp() * 1000,
        'active_location_id' => $locationId,
        'active_location_name' => $locationName,
        'ghl_connected_at' => $now->getTimestamp() * 1000,
    ];
    firestore_set_document("users/$uid", $userData, true);

    // Save location reference
    $locationData = [
        'location_id'   => $locationId,
        'location_name' => $locationName,
        'user_id'       => $uid,
        'company_id'    => $companyId,
        'connected_at'  => $now->getTimestamp() * 1000,
    ];
    firestore_set_document("ghl_tokens/$locationId", $locationData, true);
    
    // Fetch and save contacts
    $allContacts = [];
    $page = 1;
    $perPage = 100;
    $maxPages = 10;
    $accessToken = $data['access_token'];
    
    error_log("Starting to fetch contacts for location: $locationId");
    
    while ($page <= $maxPages) {
        $contactsUrl = "https://services.leadconnectorhq.com/contacts/?" . http_build_query([
            "locationId" => $locationId,
            "limit" => $perPage,
            "page" => $page,
            "sortBy" => "dateAdded",
            "sortOrder" => "desc"
        ]);
        
        $chContacts = curl_init($contactsUrl);
        curl_setopt_array($chContacts, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $accessToken,
                'Version: 2021-07-28',
                'Accept: application/json',
            ],
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
        ]);
        
        $contactsResponse = curl_exec($chContacts);
        $contactsHttpCode = curl_getinfo($chContacts, CURLINFO_HTTP_CODE);
        curl_close($chContacts);
        
        if ($contactsHttpCode !== 200) {
            error_log("Failed to fetch contacts page $page: HTTP $contactsHttpCode");
            break;
        }
        
        $contactsData = json_decode($contactsResponse, true);
        $contacts = $contactsData['contacts'] ?? $contactsData['data']['contacts'] ?? [];
        
        if (empty($contacts)) {
            break;
        }
        
        $allContacts = array_merge($allContacts, $contacts);
        error_log("Fetched " . count($contacts) . " contacts from page $page, total so far: " . count($allContacts));
        
        if (count($contacts) < $perPage) {
            break;
        }
        
        $page++;
    }
    
    // Save contacts to Firestore using batch operations
    $contactCount = 0;
    $batchSize = 0;
    $contactsCollection = "users/$uid/ghl_contacts";
    
    // First, delete old contacts (optional - to keep fresh data)
    $oldContactsQuery = [
        "from" => [["collectionId" => "ghl_contacts"]],
        "parent" => "users/$uid"
    ];
    // Note: For simplicity, we'll just add/update contacts without deleting old ones
    
    foreach ($allContacts as $contact) {
        $contactId = $contact['id'];
        $contactPath = "$contactsCollection/$contactId";
        
        // Prepare contact data
        $contactData = [
            'id' => $contact['id'],
            'firstName' => $contact['firstName'] ?? '',
            'lastName' => $contact['lastName'] ?? '',
            'email' => $contact['email'] ?? '',
            'phone' => $contact['phone'] ?? '',
            'companyName' => $contact['companyName'] ?? '',
            'address1' => $contact['address1'] ?? '',
            'city' => $contact['city'] ?? '',
            'state' => $contact['state'] ?? '',
            'postalCode' => $contact['postalCode'] ?? '',
            'country' => $contact['country'] ?? '',
            'tags' => $contact['tags'] ?? [],
            'customFields' => $contact['customFields'] ?? [],
            'dateAdded' => $contact['dateAdded'] ?? '',
            'dateUpdated' => $contact['dateUpdated'] ?? '',
            'synced_at' => $now->getTimestamp() * 1000,
        ];
        
        firestore_set_document($contactPath, $contactData, true);
        $contactCount++;
        
        // Log progress every 100 contacts
        if ($contactCount % 100 === 0) {
            error_log("Saved $contactCount contacts so far...");
        }
    }
    
    // Update sync metadata
    $syncData = [
        'last_contact_sync' => $now->getTimestamp() * 1000,
        'total_contacts' => $contactCount,
        'sync_status' => 'completed',
    ];
    firestore_set_document("users/$uid/ghl_sync/metadata", $syncData, true);
    
    error_log("OAuth success for uid=$uid, locationId=$locationId, synced $contactCount contacts");

} catch (Exception $e) {
    error_log("Firestore save error: " . $e->getMessage());
    error_log("Stack trace: " . $e->getTraceAsString());
    http_response_code(500);
    die(json_encode(['error' => 'Failed to save tokens', 'message' => $e->getMessage()]));
}

// Redirect back to mobile app with success
$deepLink = 'yourapp://oauth/success?' . http_build_query([
    'company_id' => $companyId,
    'location_id' => $locationId,
    'location_name' => $locationName,
    'contact_count' => $contactCount ?? 0,
]);
header('Location: ' . $deepLink);
exit;