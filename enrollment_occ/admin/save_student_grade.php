<?php
require_once '../config/database.php';
require_once '../config/session_helper.php';

header('Content-Type: application/json');

if (!isLoggedIn() || !isAdmin()) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$user_id = $_POST['user_id'] ?? null;
$subject_id = $_POST['subject_id'] ?? null; // This will be curriculum_id
$academic_year = $_POST['academic_year'] ?? null;
$semester = $_POST['semester'] ?? null;
$grade = $_POST['grade'] ?? null;
$grade_id = $_POST['grade_id'] ?? null;

if (!$user_id || !$subject_id || !$academic_year || !$semester || $grade === null) {
    echo json_encode(['success' => false, 'message' => 'Missing required fields']);
    exit;
}

// Validate grade
if ($grade < 0 || $grade > 5) {
    echo json_encode(['success' => false, 'message' => 'Invalid grade value']);
    exit;
}

try {
    $conn = (new Database())->getConnection();
    
    // Get the corresponding letter grade
    $grade_scale_query = "SELECT grade_letter FROM grade_scale 
                         WHERE grade_numeric = :grade 
                         OR (grade_numeric >= :grade - 0.12 AND grade_numeric <= :grade + 0.12)
                         ORDER BY ABS(grade_numeric - :grade)
                         LIMIT 1";
    $grade_scale_stmt = $conn->prepare($grade_scale_query);
    $grade_scale_stmt->bindParam(':grade', $grade);
    $grade_scale_stmt->execute();
    $grade_scale = $grade_scale_stmt->fetch(PDO::FETCH_ASSOC);
    $grade_letter = $grade_scale ? $grade_scale['grade_letter'] : 'N/A';
    
    if ($grade_id) {
        // Update existing grade
        $update_query = "UPDATE student_grades 
                        SET grade = :grade,
                            grade_letter = :grade_letter,
                            status = 'pending',
                            updated_at = NOW()
                        WHERE id = :grade_id AND user_id = :user_id";
        $update_stmt = $conn->prepare($update_query);
        $update_stmt->bindParam(':grade', $grade);
        $update_stmt->bindParam(':grade_letter', $grade_letter);
        $update_stmt->bindParam(':grade_id', $grade_id);
        $update_stmt->bindParam(':user_id', $user_id);
        $update_stmt->execute();
    } else {
        // Insert new grade (subject_id is actually curriculum_id)
        $insert_query = "INSERT INTO student_grades 
                        (user_id, curriculum_id, academic_year, semester, grade, grade_letter, status)
                        VALUES (:user_id, :curriculum_id, :academic_year, :semester, :grade, :grade_letter, 'pending')
                        ON DUPLICATE KEY UPDATE 
                        grade = :grade,
                        grade_letter = :grade_letter,
                        status = 'pending',
                        updated_at = NOW()";
        $insert_stmt = $conn->prepare($insert_query);
        $insert_stmt->bindParam(':user_id', $user_id);
        $insert_stmt->bindParam(':curriculum_id', $subject_id); // subject_id contains curriculum_id
        $insert_stmt->bindParam(':academic_year', $academic_year);
        $insert_stmt->bindParam(':semester', $semester);
        $insert_stmt->bindParam(':grade', $grade);
        $insert_stmt->bindParam(':grade_letter', $grade_letter);
        $insert_stmt->execute();
    }
    
    echo json_encode(['success' => true, 'message' => 'Grade saved successfully']);
    
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
?>

