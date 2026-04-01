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

    $ownerUid         = trim((string)($input["ownerUid"] ?? ""));
    $phone            = trim((string)($input["phone"] ?? ""));
    $primaryContactId = trim((string)($input["primaryContactId"] ?? ""));
    $locationId       = trim((string)($input["locationId"] ?? ""));

    if ($ownerUid === '' || $phone === '') {
        json_response(400, [
            "ok" => false,
            "error" => "ownerUid and phone required"
        ]);
    }

    $cleanPhone = clean_phone_digits($phone);

    // Query by owner only, then compare normalized phone in PHP
    $convRes = firestore_query_collection('conversations', [
        ['field' => 'owner_uid', 'value' => $ownerUid],
    ]);

    if (!$convRes['ok']) {
        json_response(500, [
            "ok" => false,
            "error" => "Failed to query conversations",
            "details" => $convRes
        ]);
    }

    $conversations = [];

    foreach ($convRes['documents'] as $doc) {
        $num = (string)($doc['number'] ?? '');
        if ($num === '') {
            continue;
        }

        if (clean_phone_digits($num) !== $cleanPhone) {
            continue;
        }

        $conversations[] = $doc;
    }

    if (count($conversations) <= 1) {
        json_response(200, [
            "ok" => true,
            "message" => "No duplicates found",
            "count" => count($conversations)
        ]);
    }

    // Prefer active + newest conversation as primary
    usort($conversations, function ($a, $b) {
        $aMerged = !empty($a['merged_into']) ? 1 : 0;
        $bMerged = !empty($b['merged_into']) ? 1 : 0;

        if ($aMerged !== $bMerged) {
            return $aMerged <=> $bMerged;
        }

        $aInactive = (array_key_exists('active', $a) && $a['active'] === false) ? 1 : 0;
        $bInactive = (array_key_exists('active', $b) && $b['active'] === false) ? 1 : 0;

        if ($aInactive !== $bInactive) {
            return $aInactive <=> $bInactive;
        }

        return ((int)($b['last_at'] ?? 0)) <=> ((int)($a['last_at'] ?? 0));
    });

    $primaryConversation = $conversations[0];
    $primaryId = (string)($primaryConversation['conversation_id'] ?? $primaryConversation['__id']);
    $mergedIds = [];
    $movedMessageIds = [];

    for ($i = 1; $i < count($conversations); $i++) {
        $dup = $conversations[$i];
        $dupDocId = (string)($dup['__id'] ?? '');
        $dupId = (string)($dup['conversation_id'] ?? $dupDocId);

        if ($dupDocId === '' || $dupId === '' || $dupId === $primaryId) {
            continue;
        }

        // Skip already merged records into the same primary
        if (!empty($dup['merged_into']) && $dup['merged_into'] === $primaryId) {
            continue;
        }

        $mergedIds[] = $dupId;

        // Move messages from duplicate conversation -> primary conversation
        $msgRes = firestore_query_collection('messages', [
            ['field' => 'conversation_id', 'value' => $dupId],
        ]);

        if ($msgRes['ok'] && !empty($msgRes['documents'])) {
            foreach ($msgRes['documents'] as $msgDoc) {
                $msgDocId = (string)($msgDoc['__id'] ?? '');
                if ($msgDocId === '') {
                    continue;
                }

                firestore_patch_document('messages/' . $msgDocId, [
                    'conversation_id' => $primaryId,
                    'merged_from' => $dupId,
                    'merged_at' => fs_now_ms(),
                    'updated_at' => fs_now_ms(),
                ]);

                $movedMessageIds[] = $msgDocId;
            }
        }

        // Mark duplicate conversation inactive instead of deleting it
        firestore_patch_document('conversations/' . $dupDocId, [
            'merged_into' => $primaryId,
            'merged_at' => fs_now_ms(),
            'active' => false,
            'updated_at' => fs_now_ms(),
        ]);
    }

    $update = [
        'merged_count' => count($mergedIds),
        'updated_at' => fs_now_ms(),
        'active' => true,
        'number' => $phone,
    ];

    if ($primaryContactId !== '' && $locationId !== '') {
        $update['contact_id'] = $primaryContactId;
        $update['thread_id'] = $locationId . '_' . $primaryContactId;
        $update['location_id'] = $locationId;
    }

    // Keep latest last_at from all merged conversations
    $latestLastAt = (int)($primaryConversation['last_at'] ?? 0);
    $latestLastMessage = (string)($primaryConversation['last_message'] ?? '');

    foreach ($conversations as $conv) {
        $convLastAt = (int)($conv['last_at'] ?? 0);
        if ($convLastAt > $latestLastAt) {
            $latestLastAt = $convLastAt;
            $latestLastMessage = (string)($conv['last_message'] ?? $latestLastMessage);
        }
    }

    if ($latestLastAt > 0) {
        $update['last_at'] = $latestLastAt;
    }
    if ($latestLastMessage !== '') {
        $update['last_message'] = $latestLastMessage;
    }

    firestore_patch_document('conversations/' . $primaryConversation['__id'], $update);

    json_response(200, [
        "ok" => true,
        "message" => "Merged " . count($mergedIds) . " duplicate conversations",
        "primary_id" => $primaryId,
        "merged_ids" => $mergedIds,
        "moved_message_count" => count($movedMessageIds),
    ]);
} catch (Throwable $e) {
    json_response(500, [
        "ok" => false,
        "error" => $e->getMessage()
    ]);
}