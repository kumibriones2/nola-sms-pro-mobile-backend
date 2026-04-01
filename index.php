<?php
// Get the requested URI
$request_uri = $_SERVER['REQUEST_URI'];

// Remove query string if present
$request_path = strtok($request_uri, '?');

// If requesting an API endpoint
if (strpos($request_path, '/api/') === 0) {
    // Convert URL path to file path
    $api_file = __DIR__ . $request_path;
    
    // Check if the file exists
    if (file_exists($api_file)) {
        // Include and execute the file instead of returning false
        require $api_file;
        exit;
    } else {
        // File not found
        http_response_code(404);
        header('Content-Type: application/json');
        echo json_encode([
            "error" => "API endpoint not found",
            "path" => $request_path,
            "file" => $api_file
        ]);
        exit;
    }
}

// For root or non-API requests, show API info
header('Content-Type: application/json');
echo json_encode([
    "status" => "ok",
    "message" => "NOLA SMS Pro API",
    "endpoints" => [
        "POST /api/get_user_data.php" => "Get user data by Firebase UID"
    ],
    "usage" => "POST to /api/get_user_data.php with JSON body: {\"firebase_uid\":\"user-id\"}"
]);
?>