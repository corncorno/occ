<?php
require_once '../config/database.php';
require_once '../config/session_helper.php';

header('Content-Type: application/json');

if (!isLoggedIn() || !isAdmin()) {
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
    
    // Get all subjects this student is enrolled in (using curriculum table)
    $subjects_query = "SELECT DISTINCT 
                       c.id as subject_id,
                       c.course_code as subject_code,
                       c.course_name as subject_name,
                       c.units,
                       s.academic_year,
                       s.semester,
                       s.year_level
                       FROM section_enrollments se
                       JOIN sections s ON se.section_id = s.id
                       JOIN section_schedules ss ON s.id = ss.section_id
                       JOIN curriculum c ON ss.curriculum_id = c.id
                       WHERE se.user_id = :user_id 
                       AND se.status = 'active'
                       ORDER BY s.academic_year DESC, s.semester DESC, c.course_code";
    
    $subjects_stmt = $conn->prepare($subjects_query);
    $subjects_stmt->bindParam(':user_id', $user_id);
    $subjects_stmt->execute();
    $subjects = $subjects_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Get all grades for this student
    $grades_query = "SELECT sg.*, 
                     sg.curriculum_id as subject_id,
                     gs.grade_letter,
                     a.first_name as verified_by_name,
                     a.last_name as verified_by_lastname
                     FROM student_grades sg
                     LEFT JOIN grade_scale gs ON sg.grade = gs.grade_numeric
                     LEFT JOIN admins a ON sg.verified_by = a.id
                     WHERE sg.user_id = :user_id";
    
    $grades_stmt = $conn->prepare($grades_query);
    $grades_stmt->bindParam(':user_id', $user_id);
    $grades_stmt->execute();
    $grades = $grades_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    echo json_encode([
        'success' => true,
        'subjects' => $subjects,
        'grades' => $grades
    ]);
    
} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
?>

