<?php
header("Content-Type: application/json");

$locationId = $_GET["location_id"] ?? "";
if (!$locationId) {
  echo json_encode(["ok" => false, "error" => "Missing location_id"]);
  exit;
}

// ✅ Load token securely (example only)
// Ideally from DB or env, NOT hardcoded
$ghlAccessToken = getenv("GHL_ACCESS_TOKEN");
if (!$ghlAccessToken) {
  echo json_encode(["ok" => false, "error" => "Missing GHL token on server"]);
  exit;
}

// ✅ Call GHL Contacts API
$url = "https://services.leadconnectorhq.com/contacts/?locationId=" . urlencode($locationId) . "&limit=100";

$ch = curl_init($url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, [
  "Authorization: Bearer " . $ghlAccessToken,
  "Version: 2021-07-28",
  "Accept: application/json"
]);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($httpCode !== 200) {
  echo json_encode(["ok" => false, "error" => "GHL API error", "details" => $response]);
  exit;
}

$data = json_decode($response, true);

// ✅ GHL usually returns something like { contacts: [...] }
$contacts = $data["contacts"] ?? $data["data"] ?? [];

$out = [];
foreach ($contacts as $c) {
  $out[] = [
    "id" => $c["id"] ?? "",
    "name" => trim(($c["firstName"] ?? "") . " " . ($c["lastName"] ?? "")),
    "phone" => $c["phone"] ?? ""
  ];
}

echo json_encode(["ok" => true, "data" => $out]);