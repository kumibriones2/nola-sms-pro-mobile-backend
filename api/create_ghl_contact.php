<?php
/**
 * create_ghl_contact.php
 * - Reads users/{firebase_uid} from Firestore (REST API using Service Account OAuth JWT)
 * - Extracts locationId + ghlToken
 * - Creates a new contact in GHL via:
 *     POST https://services.leadconnectorhq.com/contacts/
 *     Headers: Authorization: Bearer <ghlToken>, Version: 2021-07-28
 */

header("Content-Type: application/json; charset=utf-8");
ini_set('display_errors', '0');
error_reporting(E_ALL);

// ✅ Adjust paths
$serviceAccountPath = __DIR__ . '/../secure/firebase_service_account.json';

// ✅ Your Firebase project id
$projectId = "YOUR_FIREBASE_PROJECT_ID";

if (!file_exists($serviceAccountPath)) {
  echo json_encode(["ok" => false, "error" => "Service account not found"]);
  exit;
}

$raw = file_get_contents("php://input");
$input = json_decode($raw, true);
if (!is_array($input)) {
  echo json_encode(["ok" => false, "error" => "Invalid JSON body"]);
  exit;
}

$uid = trim($input["firebase_uid"] ?? "");
$firstName = trim($input["firstName"] ?? "");
$lastName  = trim($input["lastName"] ?? "");
$phone     = trim($input["phone"] ?? "");
$email     = trim($input["email"] ?? "");

if ($uid === "") {
  echo json_encode(["ok" => false, "error" => "Missing firebase_uid"]);
  exit;
}
if ($firstName === "" || $phone === "") {
  echo json_encode(["ok" => false, "error" => "firstName and phone are required"]);
  exit;
}

// ---------------------
// Google OAuth (JWT -> access_token)
// ---------------------
$sa = json_decode(file_get_contents($serviceAccountPath), true);
if (!is_array($sa)) {
  echo json_encode(["ok" => false, "error" => "Invalid service account JSON"]);
  exit;
}

$clientEmail = $sa["client_email"] ?? "";
$privateKey  = $sa["private_key"] ?? "";
$tokenUri    = $sa["token_uri"] ?? "https://oauth2.googleapis.com/token";

if ($clientEmail === "" || $privateKey === "") {
  echo json_encode(["ok" => false, "error" => "Service account missing keys"]);
  exit;
}

function b64url($data) {
  return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

$now = time();
$header = ["alg" => "RS256", "typ" => "JWT"];
$claims = [
  "iss" => $clientEmail,
  "scope" => "https://www.googleapis.com/auth/datastore",
  "aud" => $tokenUri,
  "iat" => $now,
  "exp" => $now + 3600
];

$jwtHeader = b64url(json_encode($header));
$jwtClaims = b64url(json_encode($claims));
$toSign = $jwtHeader . "." . $jwtClaims;

openssl_sign($toSign, $signature, $privateKey, "sha256WithRSAEncryption");
$jwt = $toSign . "." . b64url($signature);

$tokenPayload = http_build_query([
  "grant_type" => "urn:ietf:params:oauth:grant-type:jwt-bearer",
  "assertion" => $jwt
]);

$ch = curl_init($tokenUri);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, ["Content-Type: application/x-www-form-urlencoded"]);
curl_setopt($ch, CURLOPT_POSTFIELDS, $tokenPayload);
$tokenRes = curl_exec($ch);
$tokenCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($tokenRes === false || $tokenCode < 200 || $tokenCode >= 300) {
  echo json_encode(["ok" => false, "error" => "Failed to get Google access token", "details" => $tokenRes]);
  exit;
}

$tokenJson = json_decode($tokenRes, true);
$accessToken = $tokenJson["access_token"] ?? "";
if ($accessToken === "") {
  echo json_encode(["ok" => false, "error" => "Google access_token missing"]);
  exit;
}

// ---------------------
// Read Firestore user doc
// ---------------------
$docUrl = "https://firestore.googleapis.com/v1/projects/$projectId/databases/(default)/documents/users/" . urlencode($uid);

$ch = curl_init($docUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, [
  "Authorization: Bearer $accessToken"
]);
$docRes = curl_exec($ch);
$docCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($docRes === false || $docCode < 200 || $docCode >= 300) {
  echo json_encode(["ok" => false, "error" => "Failed to read Firestore user doc", "details" => $docRes]);
  exit;
}

$docJson = json_decode($docRes, true);
$fields = $docJson["fields"] ?? [];

function fs_str($fields, $key) {
  if (!isset($fields[$key])) return "";
  $v = $fields[$key];
  return $v["stringValue"] ?? "";
}

$locationId = fs_str($fields, "locationId");
$ghlToken   = fs_str($fields, "ghlToken");

if ($locationId === "" || $ghlToken === "") {
  echo json_encode(["ok" => false, "error" => "Missing locationId/ghlToken in Firestore user doc"]);
  exit;
}

// ---------------------
// Create contact in GHL
// ---------------------
$ghlUrl = "https://services.leadconnectorhq.com/contacts/";

$body = [
  "locationId" => $locationId,
  "firstName"  => $firstName,
  "lastName"   => $lastName,
  "phone"      => $phone,
];

if ($email !== "") $body["email"] = $email;

$ch = curl_init($ghlUrl);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, [
  "Authorization: Bearer $ghlToken",
  "Version: 2021-07-28",
  "Content-Type: application/json",
  "Accept: application/json"
]);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));

$ghlRes = curl_exec($ch);
$ghlCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

$out = json_decode($ghlRes, true);

if ($ghlRes === false || $ghlCode < 200 || $ghlCode >= 300) {
  echo json_encode([
    "ok" => false,
    "error" => "GHL create contact failed (HTTP $ghlCode)",
    "details" => $out ?? $ghlRes
  ]);
  exit;
}

echo json_encode([
  "ok" => true,
  "message" => "Contact created.",
  "data" => $out
]);