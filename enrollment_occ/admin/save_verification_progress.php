<?php
require_once '../config/database.php';
require_once '../config/session_helper.php';

if (!isLoggedIn() || !isAdmin()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$user_id = $_POST['user_id'] ?? null;
$step = $_POST['step'] ?? null;
$completed = $_POST['completed'] ?? '0';

if (!$user_id || !$step) {
    echo json_encode(['success' => false, 'message' => 'User ID and step required']);
    exit;
}

$completed = $completed === '1';

try {
    $conn = (new Database())->getConnection();
    
    // Check if record exists
    $check = "SELECT id FROM enrollment_verification WHERE user_id = :user_id";
    $check_stmt = $conn->prepare($check);
    $check_stmt->bindParam(':user_id', $user_id);
    $check_stmt->execute();
    $exists = $check_stmt->fetch();
    
    if ($exists) {
        // Update existing record
        $update = "UPDATE enrollment_verification SET {$step} = :completed WHERE user_id = :user_id";
        $stmt = $conn->prepare($update);
        $stmt->bindParam(':completed', $completed, PDO::PARAM_BOOL);
        $stmt->bindParam(':user_id', $user_id);
        $stmt->execute();
    } else {
        // Create new record
        $insert = "INSERT INTO enrollment_verification (user_id, {$step}) VALUES (:user_id, :completed)";
        $stmt = $conn->prepare($insert);
        $stmt->bindParam(':user_id', $user_id);
        $stmt->bindParam(':completed', $completed, PDO::PARAM_BOOL);
        $stmt->execute();
    }
    
    echo json_encode(['success' => true]);
    
} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => 'Error: ' . $e->getMessage()
    ]);
}
?>
