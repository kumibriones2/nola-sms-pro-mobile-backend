<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

function json_response($http, $payload)
{
    http_response_code($http);
    header("Content-Type: application/json; charset=utf-8");
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

function fs_now_ms()
{
    return (int) round(microtime(true) * 1000);
}

function clean_phone_digits($phone)
{
    return preg_replace('/\D/', '', (string)$phone);
}

function normalize_ph_number($num)
{
    $num = trim((string)$num);
    $num = preg_replace('/\s+/', '', $num);
    $num = preg_replace('/[^\d\+]/', '', $num);

    if (strpos($num, '+63') === 0) $num = '0' . substr($num, 3);
    if (preg_match('/^63\d{10}$/', $num)) $num = '0' . substr($num, 2);
    if (preg_match('/^9\d{9}$/', $num)) $num = '0' . $num;

    if (preg_match('/^09\d{9}$/', $num)) return $num;
    return null;
}

function normalize_to_international($num)
{
    $num = trim((string)$num);
    $num = preg_replace('/\s+/', '', $num);
    $num = preg_replace('/[^\d\+]/', '', $num);

    if (strpos($num, '0') === 0) return '+63' . substr($num, 1);
    if (strpos($num, '63') === 0 && strpos($num, '+63') !== 0) return '+' . $num;
    if (strpos($num, '+63') === 0) return $num;

    return '+63' . $num;
}

function clean_numbers($numberString)
{
    $numbers = explode(',', (string)$numberString);
    $clean = [];

    foreach ($numbers as $n) {
        $fixed = normalize_ph_number($n);
        if ($fixed) $clean[] = $fixed;
    }

    return array_values(array_unique($clean));
}

function clean_numbers_international($numberString)
{
    $numbers = explode(',', (string)$numberString);
    $clean = [];

    foreach ($numbers as $n) {
        $fixed = normalize_to_international($n);
        if ($fixed) $clean[] = $fixed;
    }

    return array_values(array_unique($clean));
}

function get_thread_id($locationId, $contactId, $phone)
{
    $cleanPhone = clean_phone_digits($phone);

    if ($contactId && strpos($contactId, 'local_') !== 0) {
        return trim($locationId) . '_' . trim($contactId);
    }

    return trim($locationId) . '_' . $cleanPhone;
}

function firestore_service_account_path()
{
    return __DIR__ . '/../secure/firebase_service_account.json';
}

function firestore_load_service_account()
{
    $jsonFromEnv = getenv('FIREBASE_SERVICE_ACCOUNT_JSON');
    $sa = null;

    if ($jsonFromEnv !== false && trim($jsonFromEnv) !== '') {
        $sa = json_decode($jsonFromEnv, true);

        if (!is_array($sa)) {
            throw new Exception("Invalid FIREBASE_SERVICE_ACCOUNT_JSON");
        }
    } else {
        $path = firestore_service_account_path();

        if (!file_exists($path)) {
            throw new Exception("Service account not found: " . $path);
        }

        $sa = json_decode(file_get_contents($path), true);

        if (!is_array($sa)) {
            throw new Exception("Invalid service account JSON");
        }
    }

    $clientEmail = $sa['client_email'] ?? '';
    $privateKey  = $sa['private_key'] ?? '';
    $projectId   = $sa['project_id'] ?? '';
    $tokenUri    = $sa['token_uri'] ?? 'https://oauth2.googleapis.com/token';

    if ($clientEmail === '' || $privateKey === '' || $projectId === '') {
        throw new Exception("Service account missing required fields");
    }

    return [
        'client_email' => $clientEmail,
        'private_key' => $privateKey,
        'project_id' => $projectId,
        'token_uri' => $tokenUri,
    ];
}

function base64url_encode_custom($data)
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function firestore_get_access_token()
{
    static $cachedToken = null;
    static $cachedExpiry = 0;

    if ($cachedToken && time() < ($cachedExpiry - 60)) {
        return $cachedToken;
    }

    $sa = firestore_load_service_account();

    $now = time();
    $header = ['alg' => 'RS256', 'typ' => 'JWT'];
    $claims = [
        'iss'   => $sa['client_email'],
        'scope' => 'https://www.googleapis.com/auth/datastore',
        'aud'   => $sa['token_uri'],
        'iat'   => $now,
        'exp'   => $now + 3600,
    ];

    $jwtHeader = base64url_encode_custom(json_encode($header));
    $jwtClaims = base64url_encode_custom(json_encode($claims));
    $toSign = $jwtHeader . "." . $jwtClaims;

    $signature = '';
    if (!openssl_sign($toSign, $signature, $sa['private_key'], OPENSSL_ALGO_SHA256)) {
        throw new Exception("Failed to sign JWT");
    }

    $jwt = $toSign . "." . base64url_encode_custom($signature);

    $payload = http_build_query([
        'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
        'assertion'  => $jwt,
    ]);

    $ch = curl_init($sa['token_uri']);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_TIMEOUT => 25,
    ]);

    $body = curl_exec($ch);
    $err = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($body === false) {
        throw new Exception("Token request failed: " . $err);
    }

    $json = json_decode($body, true);
    if ($code < 200 || $code >= 300 || !is_array($json)) {
        throw new Exception("Token request failed");
    }

    $accessToken = $json['access_token'] ?? '';
    $expiresIn = (int)($json['expires_in'] ?? 3600);

    if ($accessToken === '') {
        throw new Exception("No access_token in token response");
    }

    $cachedToken = $accessToken;
    $cachedExpiry = time() + $expiresIn;

    return $cachedToken;
}

function firestore_project_id()
{
    $sa = firestore_load_service_account();
    return $sa['project_id'];
}

function firestore_doc_url($path)
{
    $projectId = firestore_project_id();
    return "https://firestore.googleapis.com/v1/projects/{$projectId}/databases/(default)/documents/" . ltrim($path, '/');
}

function firestore_collection_url($collectionPath)
{
    $projectId = firestore_project_id();
    return "https://firestore.googleapis.com/v1/projects/{$projectId}/databases/(default)/documents/" . ltrim($collectionPath, '/');
}

function firestore_request($method, $url, $bodyArr = null, $extraHeaders = [])
{
    $token = firestore_get_access_token();

    $headers = array_merge([
        "Authorization: Bearer {$token}",
        "Accept: application/json",
    ], $extraHeaders);

    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 30,
    ];

    if ($bodyArr !== null) {
        $headers[] = "Content-Type: application/json";
        $opts[CURLOPT_HTTPHEADER] = $headers;
        $opts[CURLOPT_POSTFIELDS] = json_encode($bodyArr);
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, $opts);

    $body = curl_exec($ch);
    $err = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($body === false) {
        return [
            "ok" => false,
            "http_code" => $code,
            "curl_error" => $err,
        ];
    }

    $json = json_decode($body, true);

    if ($code >= 200 && $code < 300) {
        return [
            "ok" => true,
            "http_code" => $code,
            "data" => is_array($json) ? $json : ["raw" => $body],
        ];
    }

    return [
        "ok" => false,
        "http_code" => $code,
        "data" => is_array($json) ? $json : ["raw" => $body],
    ];
}

function fs_value_encode($value)
{
    if (is_null($value)) {
        return ["nullValue" => null];
    }

    if (is_bool($value)) {
        return ["booleanValue" => $value];
    }

    if (is_int($value)) {
        return ["integerValue" => (string)$value];
    }

    if (is_float($value)) {
        return ["doubleValue" => $value];
    }

    if ($value instanceof DateTimeInterface) {
        return ["timestampValue" => $value->format(DateTime::RFC3339)];
    }

    if (is_array($value)) {
        $isAssoc = array_keys($value) !== range(0, count($value) - 1);

        if ($isAssoc) {
            $fields = [];
            foreach ($value as $k => $v) {
                $fields[$k] = fs_value_encode($v);
            }
            return ["mapValue" => ["fields" => $fields]];
        }

        $vals = [];
        foreach ($value as $v) {
            $vals[] = fs_value_encode($v);
        }
        return ["arrayValue" => ["values" => $vals]];
    }

    return ["stringValue" => (string)$value];
}

function fs_fields_encode($assoc)
{
    $fields = [];
    foreach ($assoc as $k => $v) {
        $fields[$k] = fs_value_encode($v);
    }
    return ["fields" => $fields];
}

function fs_decode_value($v)
{
    if (!is_array($v)) return null;
    if (array_key_exists('stringValue', $v)) return (string)$v['stringValue'];
    if (array_key_exists('integerValue', $v)) return (int)$v['integerValue'];
    if (array_key_exists('doubleValue', $v)) return (float)$v['doubleValue'];
    if (array_key_exists('booleanValue', $v)) return (bool)$v['booleanValue'];
    if (array_key_exists('nullValue', $v)) return null;
    if (array_key_exists('timestampValue', $v)) return (string)$v['timestampValue'];

    if (isset($v['mapValue']['fields']) && is_array($v['mapValue']['fields'])) {
        $out = [];
        foreach ($v['mapValue']['fields'] as $k => $child) {
            $out[$k] = fs_decode_value($child);
        }
        return $out;
    }

    if (isset($v['arrayValue']['values']) && is_array($v['arrayValue']['values'])) {
        $out = [];
        foreach ($v['arrayValue']['values'] as $child) {
            $out[] = fs_decode_value($child);
        }
        return $out;
    }

    return null;
}

function fs_doc_decode($doc)
{
    $fields = $doc['fields'] ?? [];
    $out = [];

    if (is_array($fields)) {
        foreach ($fields as $k => $v) {
            $out[$k] = fs_decode_value($v);
        }
    }

    if (isset($doc['name'])) {
        $parts = explode('/', $doc['name']);
        $out['__id'] = end($parts);
        $out['__name'] = $doc['name'];
    }

    return $out;
}

function firestore_get_document($docPath)
{
    $url = firestore_doc_url($docPath);
    $res = firestore_request('GET', $url);

    if ($res['ok']) {
        return [
            "ok" => true,
            "http_code" => $res['http_code'],
            "document" => fs_doc_decode($res['data']),
            "data" => $res['data'],
        ];
    }

    return $res;
}

function firestore_set_document($docPath, $data, $merge = true)
{
    $url = firestore_doc_url($docPath);

    if ($merge) {
        $params = [];
        foreach (array_keys($data) as $field) {
            $params[] = 'updateMask.fieldPaths=' . urlencode($field);
        }
        if (!empty($params)) {
            $url .= '?' . implode('&', $params);
        }
    }

    return firestore_request('PATCH', $url, fs_fields_encode($data));
}

function firestore_create_document($collectionPath, $data, $documentId = null)
{
    $url = firestore_collection_url($collectionPath);

    if ($documentId !== null && $documentId !== '') {
        $url .= '?documentId=' . urlencode($documentId);
    }

    return firestore_request('POST', $url, fs_fields_encode($data));
}

function firestore_patch_document($docPath, $data)
{
    return firestore_set_document($docPath, $data, true);
}

function firestore_run_query($structuredQuery)
{
    $projectId = firestore_project_id();
    $url = "https://firestore.googleapis.com/v1/projects/{$projectId}/databases/(default)/documents:runQuery";

    $res = firestore_request('POST', $url, [
        "structuredQuery" => $structuredQuery
    ]);

    if (!$res['ok']) {
        return $res;
    }

    $rows = $res['data'];
    $docs = [];

    if (is_array($rows)) {
        foreach ($rows as $row) {
            if (isset($row['document']) && is_array($row['document'])) {
                $docs[] = fs_doc_decode($row['document']);
            }
        }
    }

    return [
        "ok" => true,
        "http_code" => $res['http_code'],
        "documents" => $docs,
    ];
}

function firestore_query_collection($collectionId, $filters = [], $orderBy = [], $limit = null)
{
    $where = null;

    if (!empty($filters)) {
        $subFilters = [];
        foreach ($filters as $f) {
            $subFilters[] = [
                "fieldFilter" => [
                    "field" => ["fieldPath" => $f['field']],
                    "op" => $f['op'] ?? 'EQUAL',
                    "value" => fs_value_encode($f['value']),
                ]
            ];
        }

        if (count($subFilters) === 1) {
            $where = $subFilters[0];
        } else {
            $where = [
                "compositeFilter" => [
                    "op" => "AND",
                    "filters" => $subFilters
                ]
            ];
        }
    }

    $query = [
        "from" => [
            ["collectionId" => $collectionId]
        ],
    ];

    if ($where !== null) {
        $query["where"] = $where;
    }

    if (!empty($orderBy)) {
        $query["orderBy"] = [];
        foreach ($orderBy as $o) {
            $query["orderBy"][] = [
                "field" => ["fieldPath" => $o['field']],
                "direction" => $o['direction'] ?? 'ASCENDING'
            ];
        }
    }

    if ($limit !== null) {
        $query["limit"] = (int)$limit;
    }

    return firestore_run_query($query);
}