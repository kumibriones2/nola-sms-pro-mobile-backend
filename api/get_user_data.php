<?php
// ===== DEBUGGING FOR CLOUD RUN =====
// Enable error reporting and log to Cloud Run's stderr
ini_set('display_errors', '0');  // Keep this 0 for clean JSON responses
ini_set('log_errors', '1');      // Enable error logging
ini_set('error_log', '/dev/stderr'); // Log to stderr (Cloud Run console)
error_reporting(E_ALL);

// Custom error handler to ensure errors go to stderr
function error_to_stderr($errno, $errstr, $errfile, $errline) {
    $msg = "PHP Error [$errno]: $errstr in $errfile on line $errline";
    error_log($msg); // This will go to /dev/stderr
    return false; // Let PHP's internal handler also run
}
set_error_handler("error_to_stderr");

// Log script start
error_log("=== get_user_data.php started ===");

header("Content-Type: application/json; charset=utf-8");

$serviceAccountPath = __DIR__ . '/../secure/firebase_service_account.json';
error_log("Checking service account at: " . $serviceAccountPath);

if (!file_exists($serviceAccountPath)) {
  error_log("ERROR: Service account NOT found at " . $serviceAccountPath);
  // List directory contents for debugging
  $parentDir = dirname($serviceAccountPath);
  if (is_dir($parentDir)) {
    $files = scandir($parentDir);
    error_log("Files in " . $parentDir . ": " . implode(", ", $files));
  } else {
    error_log("Parent directory does not exist: " . $parentDir);
  }
  
  echo json_encode([
    "ok" => false,
    "error" => "Service account not found",
    "path" => $serviceAccountPath
  ]);
  exit;
}
error_log("Service account FOUND at: " . $serviceAccountPath);
error_log("File size: " . filesize($serviceAccountPath) . " bytes");
error_log("File readable: " . (is_readable($serviceAccountPath) ? "YES" : "NO"));

$raw = file_get_contents("php://input");
error_log("Raw input received: " . ($raw ?: "EMPTY"));

$input = json_decode($raw, true);
error_log("Decoded input: " . print_r($input, true));

if (!is_array($input)) {
  error_log("ERROR: Invalid JSON body received");
  echo json_encode(["ok" => false, "error" => "Invalid JSON body"]);
  exit;
}

$uid = trim($input['firebase_uid'] ?? '');
if ($uid === '') {
  error_log("ERROR: Missing firebase_uid in request");
  echo json_encode(["ok" => false, "error" => "Missing firebase_uid"]);
  exit;
}
error_log("Processing request for UID: " . $uid);

/**
 * Load service account JSON
 */
error_log("Loading service account JSON...");
$saContent = file_get_contents($serviceAccountPath);
if ($saContent === false) {
  error_log("ERROR: Failed to read service account file");
  echo json_encode(["ok" => false, "error" => "Failed to read service account file"]);
  exit;
}

$sa = json_decode($saContent, true);
if (!is_array($sa)) {
  error_log("ERROR: Invalid service account JSON - parse error");
  $jsonError = json_last_error_msg();
  error_log("JSON error: " . $jsonError);
  echo json_encode(["ok" => false, "error" => "Invalid service account JSON: " . $jsonError]);
  exit;
}

error_log("Service account loaded successfully");
error_log("Service account fields: " . implode(", ", array_keys($sa)));

$clientEmail = $sa['client_email'] ?? '';
$privateKey  = $sa['private_key'] ?? '';
$projectId   = $sa['project_id'] ?? '';

error_log("client_email: " . ($clientEmail ? "PRESENT" : "MISSING"));
error_log("private_key: " . ($privateKey ? "PRESENT (length: " . strlen($privateKey) . ")" : "MISSING"));
error_log("project_id: " . ($projectId ?: "MISSING"));

if ($clientEmail === '' || $privateKey === '' || $projectId === '') {
  $missing = [];
  if ($clientEmail === '') $missing[] = 'client_email';
  if ($privateKey === '') $missing[] = 'private_key';
  if ($projectId === '') $missing[] = 'project_id';
  
  error_log("ERROR: Service account missing required fields: " . implode(", ", $missing));
  echo json_encode([
    "ok" => false,
    "error" => "Service account missing required fields",
    "missing" => $missing
  ]);
  exit;
}

/**
 * Helper: base64url
 */
function base64url_encode($data) {
  return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

/**
 * Helper: HTTP POST form
 */
function http_post_form($url, $form) {
  error_log("HTTP POST request to: " . $url);
  
  if (!function_exists('curl_init')) {
    error_log("ERROR: CURL extension is not installed");
    return ["ok" => false, "error" => "CURL not available"];
  }
  
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => http_build_query($form),
    CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
    CURLOPT_TIMEOUT => 20,
    CURLOPT_VERBOSE => true,
  ]);

  $body = curl_exec($ch);
  $err  = curl_error($ch);
  $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $info = curl_getinfo($ch);
  curl_close($ch);

  error_log("HTTP POST response code: " . $code);
  if ($err) {
    error_log("CURL error: " . $err);
  }
  error_log("Response body length: " . strlen($body));

  if ($body === false) {
    return ["ok" => false, "http_code" => $code, "curl_error" => $err];
  }

  $json = json_decode($body, true);
  if (!is_array($json)) {
    error_log("Failed to decode JSON response: " . substr($body, 0, 200));
    return ["ok" => false, "http_code" => $code, "raw" => substr($body, 0, 300)];
  }

  return ($code >= 200 && $code < 300)
    ? ["ok" => true, "data" => $json]
    : ["ok" => false, "http_code" => $code, "data" => $json];
}

/**
 * Helper: HTTP GET JSON
 */
function http_get_json($url, $headers = []) {
  error_log("HTTP GET request to: " . $url);
  
  if (!function_exists('curl_init')) {
    error_log("ERROR: CURL extension is not installed");
    return ["ok" => false, "error" => "CURL not available"];
  }
  
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPGET => true,
    CURLOPT_HTTPHEADER => $headers,
    CURLOPT_TIMEOUT => 20,
    CURLOPT_VERBOSE => true,
  ]);

  $body = curl_exec($ch);
  $err  = curl_error($ch);
  $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);

  error_log("HTTP GET response code: " . $code);
  if ($err) {
    error_log("CURL error: " . $err);
  }

  if ($body === false) {
    return ["ok" => false, "http_code" => $code, "curl_error" => $err];
  }

  $json = json_decode($body, true);
  if (!is_array($json)) {
    error_log("Failed to decode JSON response: " . substr($body, 0, 200));
    return ["ok" => false, "http_code" => $code, "raw" => substr($body, 0, 300)];
  }

  return ($code >= 200 && $code < 300)
    ? ["ok" => true, "data" => $json]
    : ["ok" => false, "http_code" => $code, "data" => $json];
}

/**
 * 1️⃣ Build JWT (Service Account OAuth)
 */
error_log("Step 1: Building JWT...");
$now = time();

$header = ['alg' => 'RS256', 'typ' => 'JWT'];
$claims = [
  'iss'   => $clientEmail,
  'scope' => 'https://www.googleapis.com/auth/datastore',
  'aud'   => 'https://oauth2.googleapis.com/token',
  'iat'   => $now,
  'exp'   => $now + 3600,
];

$jwtHeader = base64url_encode(json_encode($header));
$jwtClaims = base64url_encode(json_encode($claims));
$toSign = $jwtHeader . "." . $jwtClaims;

error_log("JWT header and claims encoded");

$signature = '';
$signOk = openssl_sign($toSign, $signature, $privateKey, OPENSSL_ALGO_SHA256);

if (!$signOk) {
  error_log("ERROR: Failed to sign JWT - openssl_sign returned false");
  error_log("openssl error: " . openssl_error_string());
  echo json_encode(["ok" => false, "error" => "Failed to sign JWT"]);
  exit;
}
error_log("JWT signed successfully");

$jwt = $toSign . "." . base64url_encode($signature);
error_log("JWT created, length: " . strlen($jwt));

/**
 * 2️⃣ Exchange JWT for access token
 */
error_log("Step 2: Exchanging JWT for access token...");
$tokenRes = http_post_form('https://oauth2.googleapis.com/token', [
  'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
  'assertion'  => $jwt,
]);

if ($tokenRes['ok'] !== true) {
  error_log("ERROR: Token request failed");
  error_log("Token response details: " . print_r($tokenRes, true));
  echo json_encode([
    "ok" => false,
    "error" => "Token request failed",
    "details" => $tokenRes
  ]);
  exit;
}

$accessToken = $tokenRes['data']['access_token'] ?? '';
if ($accessToken === '') {
  error_log("ERROR: No access_token in response");
  error_log("Token response data: " . print_r($tokenRes['data'], true));
  echo json_encode(["ok" => false, "error" => "No access_token"]);
  exit;
}
error_log("Access token obtained successfully");
error_log("Access token (first 50 chars): " . substr($accessToken, 0, 50) . "...");

/**
 * 3️⃣ Read Firestore document
 */
error_log("Step 3: Reading Firestore document for UID: " . $uid);
$docUrl = "https://firestore.googleapis.com/v1/projects/{$projectId}/databases/(default)/documents/users/{$uid}";
error_log("Firestore URL: " . $docUrl);

$docRes = http_get_json($docUrl, [
  "Authorization: Bearer {$accessToken}",
]);

if ($docRes['ok'] !== true) {
  error_log("ERROR: Firestore read failed");
  error_log("Firestore response: " . print_r($docRes, true));
  
  // Check if it's a "not found" error (which is OK - new user)
  if (isset($docRes['data']['error']['code']) && $docRes['data']['error']['code'] == 404) {
    error_log("User document not found in Firestore - this is normal for new users");
    echo json_encode([
      "ok" => true,
      "connected" => false,
      "location_id" => "",
      "sender_id" => "NOLACRM"
    ]);
    exit;
  }
  
  echo json_encode([
    "ok" => false,
    "error" => "Firestore read failed",
    "details" => $docRes
  ]);
  exit;
}
error_log("Firestore read successful");

$fields = $docRes['data']['fields'] ?? null;
if (!is_array($fields)) {
  error_log("No fields found in Firestore document - user exists but no data fields");
  echo json_encode([
    "ok" => true,
    "connected" => false,
    "location_id" => "",
    "sender_id" => "NOLACRM"
  ]);
  exit;
}
error_log("Fields found in Firestore: " . implode(", ", array_keys($fields)));

/**
 * Helper: read string field
 */
function getStringField($fields, $key, $default = '') {
  if (!isset($fields[$key])) {
    error_log("Field '{$key}' not found in document");
    return $default;
  }
  $f = $fields[$key];
  if (isset($f['stringValue'])) {
    error_log("Field '{$key}' = " . $f['stringValue']);
    return (string)$f['stringValue'];
  }
  error_log("Field '{$key}' exists but is not a string");
  return $default;
}

/**
 * 4️⃣ Extract fields
 */
error_log("Step 4: Extracting fields from Firestore document");
$locationId = getStringField($fields, 'locationId', '');
$senderId   = getStringField($fields, 'senderId', 'NOLACRM');
error_log("Extracted - locationId: " . ($locationId ?: "EMPTY") . ", senderId: " . $senderId);

/**
 * 5️⃣ Return response
 */
error_log("Step 5: Returning final response");
$response = [
  "ok" => true,
  "connected" => ($locationId !== ''),
  "location_id" => $locationId,
  "sender_id" => $senderId,
];
error_log("Final response: " . json_encode($response));

echo json_encode($response);
error_log("=== get_user_data.php completed successfully ===");
exit;
?>