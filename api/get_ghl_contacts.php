<?php
/**
 * get_ghl_contacts.php
 * - Reads users/{firebase_uid} from Firestore (via Service Account + Google OAuth JWT)
 * - Accepts Firestore fields (either style):
 *      locationId OR location_id
 *      ghlToken   OR ghl_token   (Private Integration Token)
 *
 * Query params:
 *   firebase_uid (required)
 *   q           (optional search text)
 *   limit       (optional, default 50, max 100)
 */

header("Content-Type: application/json; charset=utf-8");
ini_set('display_errors', '0');
error_reporting(E_ALL);

$serviceAccountPath = __DIR__ . '/../secure/firebase_service_account.json';

if (!file_exists($serviceAccountPath)) {
  echo json_encode([
    "ok" => false,
    "error" => "Service account not found",
    "path" => $serviceAccountPath
  ]);
  exit;
}

// ---- Inputs ----
$uid = trim($_GET['firebase_uid'] ?? '');
$q = trim($_GET['q'] ?? '');
$limit = intval($_GET['limit'] ?? 50);
if ($limit <= 0) $limit = 50;
if ($limit > 100) $limit = 100;

if ($uid === '') {
  echo json_encode(["ok" => false, "error" => "Missing firebase_uid"]);
  exit;
}

// ---- Read service account ----
$sa = json_decode(file_get_contents($serviceAccountPath), true);
if (!is_array($sa)) {
  echo json_encode(["ok" => false, "error" => "Invalid service account JSON"]);
  exit;
}

$clientEmail = $sa['client_email'] ?? '';
$privateKey  = $sa['private_key'] ?? '';
$projectId   = $sa['project_id'] ?? '';

if ($clientEmail === '' || $privateKey === '' || $projectId === '') {
  echo json_encode(["ok" => false, "error" => "Service account missing required fields"]);
  exit;
}

// ---- Helpers ----
function base64url_encode($data) {
  return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function http_post_form($url, $form) {
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => http_build_query($form),
    CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
    CURLOPT_TIMEOUT => 25,
  ]);
  $body = curl_exec($ch);
  $err  = curl_error($ch);
  $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);

  if ($body === false) return ["ok" => false, "http_code" => $code, "curl_error" => $err];

  $json = json_decode($body, true);
  if (!is_array($json)) return ["ok" => false, "http_code" => $code, "raw" => substr($body, 0, 500)];

  return ($code >= 200 && $code < 300)
    ? ["ok" => true, "data" => $json]
    : ["ok" => false, "http_code" => $code, "data" => $json];
}

function http_get($url, $headers) {
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => $headers,
    CURLOPT_TIMEOUT => 25,
  ]);
  $body = curl_exec($ch);
  $err  = curl_error($ch);
  $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);

  if ($body === false) return ["ok" => false, "http_code" => $code, "curl_error" => $err];

  $json = json_decode($body, true);
  if (!is_array($json)) return ["ok" => false, "http_code" => $code, "raw" => substr($body, 0, 500)];

  return ($code >= 200 && $code < 300)
    ? ["ok" => true, "data" => $json]
    : ["ok" => false, "http_code" => $code, "data" => $json];
}

function fs_string($fields, $key) {
  if (!is_array($fields)) return '';
  if (!isset($fields[$key])) return '';
  $v = $fields[$key];
  if (!is_array($v)) return '';
  // common Firestore value types
  if (isset($v["stringValue"])) return (string)$v["stringValue"];
  if (isset($v["integerValue"])) return (string)$v["integerValue"];
  if (isset($v["doubleValue"])) return (string)$v["doubleValue"];
  if (isset($v["booleanValue"])) return $v["booleanValue"] ? "true" : "false";
  return '';
}

// ---- 1) Build JWT for Google OAuth (service account) ----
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

$signature = '';
if (!openssl_sign($toSign, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
  echo json_encode(["ok" => false, "error" => "Failed to sign JWT"]);
  exit;
}
$jwt = $toSign . "." . base64url_encode($signature);

// ---- 2) Exchange JWT for Google access token ----
$tokenRes = http_post_form('https://oauth2.googleapis.com/token', [
  'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
  'assertion'  => $jwt,
]);

if ($tokenRes['ok'] !== true) {
  echo json_encode(["ok" => false, "error" => "Token request failed", "details" => $tokenRes]);
  exit;
}

$googleAccessToken = $tokenRes['data']['access_token'] ?? '';
if ($googleAccessToken === '') {
  echo json_encode(["ok" => false, "error" => "No access_token in token response"]);
  exit;
}

// ---- 3) Read Firestore doc: users/{uid} ----
$docUrl = "https://firestore.googleapis.com/v1/projects/{$projectId}/databases/(default)/documents/users/{$uid}";

$docRes = http_get($docUrl, [
  "Authorization: Bearer {$googleAccessToken}",
  "Accept: application/json",
]);

if ($docRes["ok"] !== true) {
  echo json_encode([
    "ok" => false,
    "error" => "Failed to read Firestore user doc",
    "details" => $docRes
  ]);
  exit;
}

$fields = $docRes["data"]["fields"] ?? [];

// ✅ Support BOTH naming styles
$locationId = trim(fs_string($fields, "locationId"));
if ($locationId === '') $locationId = trim(fs_string($fields, "location_id"));

$ghlToken = trim(fs_string($fields, "ghlToken"));
if ($ghlToken === '') $ghlToken = trim(fs_string($fields, "ghl_token"));

// optional fields (not required)
$senderId = trim(fs_string($fields, "senderId"));
if ($senderId === '') $senderId = trim(fs_string($fields, "sender_id"));

if ($locationId === '' || $ghlToken === '') {
  // Helpful debug: list keys present (so you know what was saved)
  $keys = [];
  if (is_array($fields)) {
    foreach ($fields as $k => $_) $keys[] = $k;
  }

  echo json_encode([
    "ok" => false,
    "error" => "Missing locationId/ghlToken in Firestore. Connect GHL first.",
    "debug" => [
      "uid" => $uid,
      "found_fields" => $keys,
      "has_locationId" => $locationId !== '',
      "has_ghlToken" => $ghlToken !== '',
    ]
  ]);
  exit;
}

// ---- 4) Call GHL Contacts ----
$ghlUrl = "https://services.leadconnectorhq.com/contacts/?locationId=" . urlencode($locationId)
        . "&limit=" . urlencode((string)$limit);

if ($q !== '') {
  // Some accounts accept query=, some don't. Keep it; if it errors we can switch to search endpoint.
  $ghlUrl .= "&query=" . urlencode($q);
}

$ghlRes = http_get($ghlUrl, [
  "Accept: application/json",
  "Authorization: Bearer {$ghlToken}",
  "Version: 2021-07-28",
]);

if ($ghlRes["ok"] !== true) {
  $details = $ghlRes;
  if (isset($details["data"])) {
    $details["data_preview"] = json_encode($details["data"]);
    unset($details["data"]);
  }

  echo json_encode([
    "ok" => false,
    "error" => "GHL contacts request failed",
    "details" => $details
  ]);
  exit;
}

// ---- 5) Normalize response for Flutter ----
$data = $ghlRes["data"];
$contactsRaw = $data["contacts"] ?? $data["data"] ?? [];

$out = [];
if (is_array($contactsRaw)) {
  foreach ($contactsRaw as $c) {
    if (!is_array($c)) continue;

    $id = (string)($c["id"] ?? $c["contactId"] ?? $c["contact_id"] ?? "");
    if (trim($id) === "") continue;

    $first = (string)($c["firstName"] ?? $c["first_name"] ?? "");
    $last  = (string)($c["lastName"] ?? $c["last_name"] ?? "");
    $name  = trim($first . " " . $last);
    if ($name === "") {
      $name = (string)($c["name"] ?? $c["fullName"] ?? $c["full_name"] ?? "Unknown");
    }

    $phone = (string)($c["phone"] ?? $c["phoneNumber"] ?? $c["number"] ?? "");

    $out[] = [
      "id" => trim($id),
      "name" => trim($name),
      "phone" => trim($phone),
    ];
  }
}

echo json_encode([
  "ok" => true,
  "contacts" => $out,
  "count" => count($out),
  "location_id" => $locationId,
  "sender_id" => $senderId,
]);
exit;