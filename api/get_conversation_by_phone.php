<?php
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

    $ownerUid   = trim((string)($input["ownerUid"] ?? ""));
    $phone      = trim((string)($input["phone"] ?? ""));
    $contactId  = trim((string)($input["contactId"] ?? ""));
    $locationId = trim((string)($input["locationId"] ?? ""));

    if ($ownerUid === '' || $phone === '') {
        json_response(400, [
            "ok" => false,
            "error" => "ownerUid and phone required"
        ]);
    }

    $cleanPhone = clean_phone_digits($phone);

    // 1) Direct lookup by GHL thread id first
    if ($contactId !== '' && $locationId !== '' && strpos($contactId, 'local_') !== 0) {
        $threadId = $locationId . '_' . $contactId;
        $docRes = firestore_get_document('conversations/' . $threadId);

        if ($docRes['ok'] && !empty($docRes['document'])) {
            $doc = $docRes['document'];

            if (
                (($doc['owner_uid'] ?? '') === $ownerUid) &&
                (
                    empty($doc['merged_into']) &&
                    !isset($doc['active']) || $doc['active'] !== false
                )
            ) {
                json_response(200, [
                    "ok" => true,
                    "conversation_id" => $threadId,
                    "source" => "contact_id",
                    "document" => $doc
                ]);
            }
        }
    }

    // 2) Exact owner_uid + raw number match
    $queryRes = firestore_query_collection('conversations', [
        ['field' => 'owner_uid', 'value' => $ownerUid],
        ['field' => 'number', 'value' => $phone],
    ], [
        ['field' => 'last_at', 'direction' => 'DESCENDING']
    ], 10);

    if ($queryRes['ok'] && !empty($queryRes['documents'])) {
        foreach ($queryRes['documents'] as $doc) {
            $isMerged = !empty($doc['merged_into']);
            $isInactive = array_key_exists('active', $doc) && $doc['active'] === false;

            if (!$isMerged && !$isInactive) {
                json_response(200, [
                    "ok" => true,
                    "conversation_id" => $doc['__id'],
                    "source" => "phone_exact",
                    "document" => $doc
                ]);
            }
        }
    }

    // 3) Fallback: fetch all conversations of owner and compare normalized digits
    $fallbackRes = firestore_query_collection('conversations', [
        ['field' => 'owner_uid', 'value' => $ownerUid],
    ]);

    if (!$fallbackRes['ok']) {
        json_response(500, [
            "ok" => false,
            "error" => "Failed to query conversations",
            "details" => $fallbackRes
        ]);
    }

    $matches = [];

    foreach ($fallbackRes['documents'] as $doc) {
        $isMerged = !empty($doc['merged_into']);
        $isInactive = array_key_exists('active', $doc) && $doc['active'] === false;
        if ($isMerged || $isInactive) {
            continue;
        }

        $num = (string)($doc['number'] ?? '');
        if ($num === '') {
            continue;
        }

        if (clean_phone_digits($num) === $cleanPhone) {
            $matches[] = $doc;
        }
    }

    if (!empty($matches)) {
        usort($matches, function ($a, $b) {
            return ((int)($b['last_at'] ?? 0)) <=> ((int)($a['last_at'] ?? 0));
        });

        json_response(200, [
            "ok" => true,
            "conversation_id" => $matches[0]['__id'],
            "source" => "phone_digits",
            "document" => $matches[0],
            "matched_count" => count($matches)
        ]);
    }

    json_response(404, [
        "ok" => false,
        "message" => "No existing conversation found"
    ]);
} catch (Throwable $e) {
    json_response(500, [
        "ok" => false,
        "error" => $e->getMessage()
    ]);
}