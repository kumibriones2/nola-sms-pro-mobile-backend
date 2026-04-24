<?php

require __DIR__ . '/../services/CreditManager.php';

ini_set('display_errors', '1');
error_reporting(E_ALL);

header("Content-Type: application/json; charset=utf-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: POST, OPTIONS");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require __DIR__ . '/firestore_helper.php';
$config = require __DIR__ . '/config.php';

$SEMAPHORE_API_KEY = $config['SEMAPHORE_API_KEY'] ?? '';
$SEMAPHORE_URL = $config['SEMAPHORE_URL'] ?? 'https://api.semaphore.co/api/v4/messages';

function log_sms($label, $data)
{
    if (is_array($data) && isset($data['apikey'])) {
        $data['apikey'] = '[redacted]';
    }

    $line = "[" . date('Y-m-d H:i:s') . "] {$label}: " .
        json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;

    file_put_contents(__DIR__ . '/sms_log.txt', $line, FILE_APPEND);
}

function now_ms()
{
    return (int) round(microtime(true) * 1000);
}

function build_message_doc_id()
{
    return 'msg_' . bin2hex(random_bytes(8)) . '_' . time();
}

function build_local_conversation_id($phone)
{
    return 'local_' . clean_phone_digits($phone);
}

function is_local_contact($contactId)
{
    return $contactId === '' || strpos($contactId, 'local_') === 0;
}

function find_existing_conversation_id($ownerUid, $phone, $contactId = '', $locationId = '')
{
    $cleanPhone = clean_phone_digits($phone);

    if ($contactId !== '' && $locationId !== '' && !is_local_contact($contactId)) {
        $threadId = $locationId . '_' . $contactId;
        $docRes = firestore_get_document('conversations/' . $threadId);

        if ($docRes['ok'] && !empty($docRes['document'])) {
            $doc = $docRes['document'];
            $sameOwner = (($doc['owner_uid'] ?? '') === $ownerUid);
            $isMerged = !empty($doc['merged_into']);
            $isInactive = array_key_exists('active', $doc) && $doc['active'] === false;

            if ($sameOwner && !$isMerged && !$isInactive) {
                return [
                    'conversation_id' => $threadId,
                    'source' => 'contact_id',
                    'document' => $doc,
                ];
            }
        }
    }

    $exactRes = firestore_query_collection('conversations', [
        ['field' => 'owner_uid', 'value' => $ownerUid],
        ['field' => 'number', 'value' => $phone],
    ], [
        ['field' => 'last_at', 'direction' => 'DESCENDING']
    ], 10);

    if ($exactRes['ok'] && !empty($exactRes['documents'])) {
        foreach ($exactRes['documents'] as $doc) {
            $isMerged = !empty($doc['merged_into']);
            $isInactive = array_key_exists('active', $doc) && $doc['active'] === false;

            if (!$isMerged && !$isInactive) {
                return [
                    'conversation_id' => (string)($doc['__id'] ?? ''),
                    'source' => 'phone_exact',
                    'document' => $doc,
                ];
            }
        }
    }

    $fallbackRes = firestore_query_collection('conversations', [
        ['field' => 'owner_uid', 'value' => $ownerUid],
    ]);

    if ($fallbackRes['ok'] && !empty($fallbackRes['documents'])) {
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

            return [
                'conversation_id' => (string)($matches[0]['__id'] ?? ''),
                'source' => 'phone_digits',
                'document' => $matches[0],
            ];
        }
    }

    return null;
}

try {
    $raw = file_get_contents('php://input');
    $payload = json_decode($raw, true);

    if (!is_array($payload)) {
        $payload = $_POST;
    }

    log_sms("INCOMING", $payload);

    if (!is_array($payload) || empty($payload)) {
        json_response(400, [
            "ok" => false,
            "message" => "No payload received"
        ]);
    }

    if (!$SEMAPHORE_API_KEY) {
        json_response(500, [
            "ok" => false,
            "message" => "Semaphore API key missing"
        ]);
    }

    $number                = trim((string)($payload['number'] ?? ''));
    $message               = trim((string)($payload['message'] ?? ''));
    $locationId            = trim((string)($payload['locationId'] ?? ''));
    $contactId             = trim((string)($payload['contactId'] ?? ''));
    $contactName           = trim((string)($payload['contactName'] ?? ''));
    $ownerUid              = trim((string)($payload['ownerUid'] ?? ''));
    $senderName            = trim((string)($payload['sendername'] ?? 'NOLACRM'));
    $requestId             = trim((string)($payload['requestId'] ?? ''));
    $providedConversationId = trim((string)($payload['conversationId'] ?? ''));
    $isBulk                = !empty($payload['isBulk']);
    $bulkMembers           = isset($payload['bulkMembers']) && is_array($payload['bulkMembers'])
        ? $payload['bulkMembers']
        : [];

    if ($message === '') {
        json_response(400, [
            "ok" => false,
            "message" => "Message cannot be empty"
        ]);
    }

    if ($ownerUid === '') {
        json_response(400, [
            "ok" => false,
            "message" => "ownerUid is required"
        ]);
    }

    $validNumbers = clean_numbers($number);
    $validNumbersIntl = clean_numbers_international($number);

    if (empty($validNumbers)) {
        json_response(400, [
            "ok" => false,
            "message" => "Invalid phone number"
        ]);
    }

    $phoneLocal = $validNumbers[0];
    $numbersToUse = !empty($validNumbersIntl) ? $validNumbersIntl : $validNumbers;
    $sender = $senderName !== '' ? $senderName : 'NOLACRM';

    if ($requestId !== '') {
        $existingMsgRes = firestore_query_collection('messages', [
            ['field' => 'owner_uid', 'value' => $ownerUid],
            ['field' => 'request_id', 'value' => $requestId],
        ], [], 1);

        if ($existingMsgRes['ok'] && !empty($existingMsgRes['documents'])) {
            $existingMsg = $existingMsgRes['documents'][0];
            json_response(200, [
                "ok" => true,
                "message" => "Duplicate request ignored",
                "conversation_id" => $existingMsg['conversation_id'] ?? null,
                "message_doc_id" => $existingMsg['__id'] ?? null,
                "status" => $existingMsg['status'] ?? 'Sent',
                "duplicate" => true,
            ]);
        }
    }

    $conversationId = null;
    $conversationSource = null;

    if ($isBulk && $providedConversationId !== '') {
        $conversationId = $providedConversationId;
        $conversationSource = 'client_bulk_thread';
    } else {
        $existingConversation = find_existing_conversation_id(
            $ownerUid,
            $phoneLocal,
            $contactId,
            $locationId
        );

        if ($existingConversation && !empty($existingConversation['conversation_id'])) {
            $conversationId = $existingConversation['conversation_id'];
            $conversationSource = $existingConversation['source'] ?? 'existing';
        } else {
            if ($providedConversationId !== '') {
                $conversationId = $providedConversationId;
                $conversationSource = 'client_provided';
            } elseif ($contactId !== '' && $locationId !== '' && !is_local_contact($contactId)) {
                $conversationId = $locationId . '_' . $contactId;
                $conversationSource = 'new_ghl_thread';
            } else {
                $conversationId = build_local_conversation_id($phoneLocal);
                $conversationSource = 'new_local_thread';
            }
        }
    }

    $now = now_ms();
    $messageDocId = build_message_doc_id();

    $conversationPayload = [
        'conversation_id' => $conversationId,
        'owner_uid' => $ownerUid,
        'number' => $isBulk ? '' : $phoneLocal,
        'name' => $contactName !== '' ? $contactName : ($isBulk ? 'Bulk Message' : $phoneLocal),
        'contact_id' => $contactId,
        'location_id' => $locationId,
        'last_message' => $message,
        'last_at' => $now,
        'status' => 'Pending',
        'updated_at' => $now,
        'active' => true,
        'is_bulk' => $isBulk,
        'type' => $isBulk ? 'bulk' : 'single',
    ];

    if ($isBulk) {
        $conversationPayload['members'] = $bulkMembers;
        $conversationPayload['numbers'] = $validNumbers;
    }

    firestore_patch_document('conversations/' . $conversationId, $conversationPayload);

    $messagePayload = [
        'owner_uid' => $ownerUid,
        'conversation_id' => $conversationId,
        'location_id' => $locationId,
        'contact_id' => $contactId,
        'name' => $contactName !== '' ? $contactName : ($isBulk ? 'Bulk Message' : $phoneLocal),
        'number' => $isBulk ? '' : $phoneLocal,
        'message' => $message,
        'direction' => 'outbound',
        'status' => 'Pending',
        'sender_id' => $sender,
        'created_at' => $now,
        'created_at_ms' => $now,
        'updated_at' => $now,
        'request_id' => $requestId,
        'is_bulk' => $isBulk,
        'type' => $isBulk ? 'bulk' : 'single',
    ];

    if ($isBulk) {
        $messagePayload['numbers'] = $validNumbers;
        $messagePayload['member_names'] = array_values(array_map(function ($m) {
            return (string)($m['name'] ?? '');
        }, $bulkMembers));
    }

    firestore_patch_document('messages/' . $messageDocId, $messagePayload);

    $smsData = [
        "apikey" => $SEMAPHORE_API_KEY,
        "number" => implode(',', $numbersToUse),
        "message" => $message,
    ];

    if ($sender !== '' && strlen($sender) <= 11 && preg_match('/^[A-Za-z0-9]+$/', $sender)) {
        $smsData['sendername'] = $sender;
    }

    log_sms("SEMAPHORE_REQUEST", [
        "number" => $smsData["number"],
        "message" => $smsData["message"],
        "sendername" => $smsData["sendername"] ?? null,
        "locationId" => $locationId,
        "contactId" => $contactId,
        "contactName" => $contactName,
        "ownerUid" => $ownerUid,
        "conversationId" => $conversationId,
        "conversationSource" => $conversationSource,
        "requestId" => $requestId,
        "isBulk" => $isBulk,
    ]);

    $ch = curl_init($SEMAPHORE_URL);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            "Content-Type: application/x-www-form-urlencoded",
            "Accept: application/json",
        ],
        CURLOPT_POSTFIELDS => http_build_query($smsData),
        CURLOPT_TIMEOUT => 25,
    ]);

    $smsResponse = curl_exec($ch);
    $httpStatus = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if ($smsResponse === false) {
        $err = curl_error($ch);
        curl_close($ch);

        firestore_patch_document('messages/' . $messageDocId, [
            'status' => 'Failed',
            'error' => 'cURL error: ' . $err,
            'updated_at' => now_ms(),
        ]);

        firestore_patch_document('conversations/' . $conversationId, [
            'status' => 'Failed',
            'updated_at' => now_ms(),
        ]);

        json_response(500, [
            "ok" => false,
            "message" => "cURL error: " . $err,
            "conversation_id" => $conversationId,
        ]);
    }

    curl_close($ch);

    $result = json_decode($smsResponse, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        $result = ["raw" => $smsResponse];
    }

    log_sms("SEMAPHORE_RESPONSE", $result);

    if ($httpStatus !== 200) {
        firestore_patch_document('messages/' . $messageDocId, [
            'status' => 'Failed',
            'provider_response' => $result,
            'updated_at' => now_ms(),
        ]);

        firestore_patch_document('conversations/' . $conversationId, [
            'status' => 'Failed',
            'updated_at' => now_ms(),
        ]);

        json_response(502, [
            "ok" => false,
            "message" => "Semaphore returned HTTP {$httpStatus}",
            "response" => $result,
            "conversation_id" => $conversationId,
        ]);
    }

    $providerMessageId = null;
    $statusTxt = null;

    if (is_array($result) && isset($result[0]) && is_array($result[0])) {
        $providerMessageId = $result[0]['message_id'] ?? null;
        $statusTxt = $result[0]['status'] ?? null;
    } elseif (is_array($result)) {
        $providerMessageId = $result['message_id'] ?? null;
        $statusTxt = $result['status'] ?? null;
    }

$finalStatus = 'Sent';

if (is_string($statusTxt) && $statusTxt !== '') {
    $lower = strtolower($statusTxt);

    if (strpos($lower, 'fail') !== false) {
        $finalStatus = 'Failed';
    } else {
        $finalStatus = 'Sent'; 
    }
}

/* ===========================================
   CREDIT DEDUCTION AFTER SUCCESSFUL SEND
=========================================== */

if ($finalStatus === 'Sent') {
    try {
        $creditManager = new CreditManager();
        $requiredCredits = CreditManager::calculateRequiredCredits($message, count($validNumbers));

        $agency_id = '';
        $agencyDoc = firestore_get_document('agency_subaccounts/' . $locationId);
        if ($agencyDoc['ok'] && !empty($agencyDoc['document']['agency_id'])) {
            $agency_id = $agencyDoc['document']['agency_id'];
        }

        $result = $creditManager->deduct_subaccount_only(
            $locationId,
            $agency_id,
            $requiredCredits,
            'sms_' . bin2hex(random_bytes(4)),
            'SMS sent from mobile app',
            null,
            null,
            'semaphore'
        );

        // CHECK THE RETURN VALUE!
        if (!is_array($result) || empty($result['success'])) {
            $errorMsg = $result['error'] ?? 'Unknown deduction error';
            throw new Exception("Credit deduction failed: $errorMsg");
        }

        log_sms('CREDITS_DEDUCTED', [
            'locationId' => $locationId,
            'credits' => $requiredCredits,
            'balance_after' => $result['balance_after'] ?? 'unknown'
        ]);

    } catch (Throwable $e) {
        log_sms('CREDIT_DEDUCTION_ERROR', [
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString()
        ]);

        // IMPORTANT: Do NOT mark message as Sent
        $finalStatus = 'Failed';

        // Update message document with failure reason
        firestore_patch_document('messages/' . $messageDocId, [
            'status' => 'Failed',
            'error' => 'Credit deduction failed: ' . $e->getMessage(),
            'updated_at' => now_ms(),
        ]);

        // Return error response to app
        json_response(402, [
            "ok" => false,
            "message" => "Insufficient credits or deduction error: " . $e->getMessage(),
            "conversation_id" => $conversationId,
        ]);
        exit;
    }
}

/* ===========================================
   END CREDIT DEDUCTION
=========================================== */

    firestore_patch_document('messages/' . $messageDocId, [
        'status' => $finalStatus,
        'semaphore_message_id' => $providerMessageId,
        'provider_status' => $statusTxt,
        'provider_response' => $result,
        'updated_at' => now_ms(),
    ]);

    firestore_patch_document('conversations/' . $conversationId, [
        'status' => $finalStatus,
        'last_message' => $message,
        'last_at' => now_ms(),
        'updated_at' => now_ms(),
        'semaphore_message_id' => $providerMessageId,
        'active' => true,
    ]);

    json_response(200, [
        "ok" => true,
        "message" => "SMS sent successfully",
        "sender_used" => $sender,
        "numbers" => $validNumbers,
        "message_id" => $providerMessageId,
        "status" => $statusTxt,
        "conversation_id" => $conversationId,
        "conversation_source" => $conversationSource,
        "message_doc_id" => $messageDocId,
        "response" => $result
    ]);
} catch (Throwable $e) {
    json_response(500, [
        "ok" => false,
        "message" => $e->getMessage()
    ]);
}