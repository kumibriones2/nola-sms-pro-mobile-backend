<?php
header("Content-Type: application/json; charset=utf-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: POST, OPTIONS");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require __DIR__ . '/firestore_helper.php';

try {
    $raw = file_get_contents("php://input");
    $input = json_decode($raw, true);

    if (!is_array($input)) {
        json_response(400, [
            "ok" => false,
            "error" => "Invalid JSON body"
        ]);
    }

    $uid        = trim((string)($input['firebase_uid'] ?? ''));
    $locationId = trim((string)($input['location_id'] ?? ''));
    $senderId   = trim((string)($input['sender_id'] ?? 'NOLACRM'));
    $ghlToken   = trim((string)($input['ghl_token'] ?? ''));

    if ($uid === '') json_response(400, ["ok" => false, "error" => "Missing firebase_uid"]);
    if ($locationId === '') json_response(400, ["ok" => false, "error" => "Missing location_id"]);
    if ($ghlToken === '') json_response(400, ["ok" => false, "error" => "Missing ghl_token"]);

    $nowMs = fs_now_ms();

    $res = firestore_patch_document('users/' . $uid, [
        'locationId' => $locationId,
        'location_id' => $locationId,
        'ghlToken' => $ghlToken,
        'ghl_token' => $ghlToken,
        'senderId' => $senderId,
        'sender_id' => $senderId,
        'connected' => true,
        'updatedAt' => $nowMs,
    ]);

    if (!$res['ok']) {
        json_response(500, [
            "ok" => false,
            "error" => "Failed to save GHL connection",
            "details" => $res
        ]);
    }

    json_response(200, [
        "ok" => true,
        "connected" => true,
        "location_id" => $locationId,
        "sender_id" => $senderId
    ]);
} catch (Throwable $e) {
    json_response(500, [
        "ok" => false,
        "error" => $e->getMessage()
    ]);
}