<?php
require_once '../config/database.php';
require_once '../config/session_helper.php';

if (!isLoggedIn() || !isAdmin()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$user_id = $_GET['user_id'] ?? null;

if (!$user_id) {
    echo json_encode(['success' => false, 'message' => 'User ID required']);
    exit;
}

try {
    $conn = (new Database())->getConnection();
    
    // Get verification progress for the user
    $query = "SELECT * FROM enrollment_verification WHERE user_id = :user_id";
    $stmt = $conn->prepare($query);
    $stmt->bindParam(':user_id', $user_id);
    $stmt->execute();
    $verification = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$verification) {
        // Create initial record if none exists
        $insert = "INSERT INTO enrollment_verification (user_id) VALUES (:user_id)";
        $insert_stmt = $conn->prepare($insert);
        $insert_stmt->bindParam(':user_id', $user_id);
        $insert_stmt->execute();
        
        // Fetch the newly created record
        $stmt->execute();
        $verification = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    // Ensure all boolean values are properly converted
    $verification['pre_registration_completed'] = (bool)$verification['pre_registration_completed'];
    $verification['admissions_visit_completed'] = (bool)$verification['admissions_visit_completed'];
    $verification['interview_completed'] = (bool)$verification['interview_completed'];
    $verification['academic_requirements_verified'] = (bool)$verification['academic_requirements_verified'];
    $verification['library_requirement_verified'] = (bool)$verification['library_requirement_verified'];
    $verification['medical_assessment_verified'] = (bool)$verification['medical_assessment_verified'];
    $verification['section_assigned'] = (bool)$verification['section_assigned'];
    $verification['cor_ready'] = (bool)$verification['cor_ready'];
    
    echo json_encode([
        'success' => true,
        'progress' => $verification
    ]);
    
} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => 'Error: ' . $e->getMessage()
    ]);
}
?>
