<?php
require_once '../config/database.php';
require_once '../config/session_helper.php';

if (!isLoggedIn() || !isAdmin()) {
    redirect('public/login.php');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('admin/dashboard.php');
}

$user_id = $_POST['user_id'] ?? null;

if (!$user_id) {
    $_SESSION['message'] = 'User ID required.';
    redirect('admin/dashboard.php');
}

try {
    $conn = (new Database())->getConnection();
    
    // Verify all steps are completed
    $verification_query = "SELECT * FROM enrollment_verification WHERE user_id = :user_id";
    $verification_stmt = $conn->prepare($verification_query);
    $verification_stmt->bindParam(':user_id', $user_id);
    $verification_stmt->execute();
    $verification = $verification_stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$verification) {
        $_SESSION['message'] = 'Verification record not found.';
        redirect('admin/dashboard.php');
    }
    
    // Check if all steps are completed
    $required_steps = [
        'pre_registration_completed',
        'admissions_visit_completed', 
        'interview_completed',
        'academic_requirements_verified',
        'library_requirement_verified',
        'medical_assessment_verified',
        'section_assigned',
        'cor_ready'
    ];
    
    $all_completed = true;
    foreach ($required_steps as $step) {
        if (!$verification[$step]) {
            $all_completed = false;
            break;
        }
    }
    
    if (!$all_completed) {
        $_SESSION['message'] = 'All verification steps must be completed before enrolling the student.';
        redirect('admin/dashboard.php');
    }
    
    // Verify student has active section assignments
    $section_check = "SELECT COUNT(*) as section_count FROM section_enrollments WHERE user_id = :user_id AND status = 'active'";
    $section_stmt = $conn->prepare($section_check);
    $section_stmt->bindParam(':user_id', $user_id);
    $section_stmt->execute();
    $section_result = $section_stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($section_result['section_count'] == 0) {
        $_SESSION['message'] = 'Student must have active section assignments before enrollment.';
        redirect('admin/dashboard.php');
    }
    
    // Update user enrollment status
    $update_user = "UPDATE users SET enrollment_status = 'enrolled' WHERE id = :user_id";
    $user_stmt = $conn->prepare($update_user);
    $user_stmt->bindParam(':user_id', $user_id);
    $user_stmt->execute();
    
    // Update or create enrolled_students record
    $check_enrolled = "SELECT id FROM enrolled_students WHERE user_id = :user_id";
    $check_stmt = $conn->prepare($check_enrolled);
    $check_stmt->bindParam(':user_id', $user_id);
    $check_stmt->execute();
    $enrolled_exists = $check_stmt->fetch();
    
    if ($enrolled_exists) {
        // Update existing record
        $update_enrolled = "UPDATE enrolled_students SET enrolled_date = NOW() WHERE user_id = :user_id";
        $update_stmt = $conn->prepare($update_enrolled);
        $update_stmt->bindParam(':user_id', $user_id);
        $update_stmt->execute();
    } else {
        // Get user details for enrolled_students table
        $user_query = "SELECT student_id, first_name, last_name, email, phone FROM users WHERE id = :user_id";
        $user_stmt = $conn->prepare($user_query);
        $user_stmt->bindParam(':user_id', $user_id);
        $user_stmt->execute();
        $user_details = $user_stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$user_details) {
            throw new Exception('User details not found');
        }
        
        // Create enrolled_students record
        $insert_enrolled = "INSERT INTO enrolled_students (user_id, student_id, first_name, last_name, email, phone, enrolled_date) 
                           VALUES (:user_id, :student_id, :first_name, :last_name, :email, :phone, NOW())";
        $insert_stmt = $conn->prepare($insert_enrolled);
        $insert_stmt->bindParam(':user_id', $user_id);
        $insert_stmt->bindParam(':student_id', $user_details['student_id']);
        $insert_stmt->bindParam(':first_name', $user_details['first_name']);
        $insert_stmt->bindParam(':last_name', $user_details['last_name']);
        $insert_stmt->bindParam(':email', $user_details['email']);
        $insert_stmt->bindParam(':phone', $user_details['phone']);
        $insert_stmt->execute();
    }
    
    $_SESSION['message'] = 'Student successfully enrolled after verification!';
    
} catch (Exception $e) {
    $_SESSION['message'] = 'Error enrolling student: ' . $e->getMessage();
}

redirect('admin/dashboard.php');
?>
