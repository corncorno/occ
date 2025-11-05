<?php
require_once '../config/database.php';
require_once '../config/session_helper.php';

if (!isLoggedIn()) {
    redirect('public/login.php');
}

$conn = (new Database())->getConnection();
$user_id = $_SESSION['user_id'];

// Check enrollment status from database (not session)
// Check if student is enrolled (check both users.enrollment_status and enrolled_students table)
$enrollment_check = "SELECT u.enrollment_status, 
                     (SELECT COUNT(*) FROM enrolled_students es WHERE es.user_id = u.id) as has_enrollment_record
                     FROM users u 
                     WHERE u.id = :user_id";
$enrollment_stmt = $conn->prepare($enrollment_check);
$enrollment_stmt->bindParam(':user_id', $user_id);
$enrollment_stmt->execute();
$enrollment_data = $enrollment_stmt->fetch(PDO::FETCH_ASSOC);

// Student is considered enrolled if enrollment_status is 'enrolled' OR has a record in enrolled_students table
$is_enrolled = ($enrollment_data && (
    $enrollment_data['enrollment_status'] === 'enrolled' || 
    $enrollment_data['has_enrollment_record'] > 0
));

// Only enrolled students can enroll for next semester
if (!$is_enrolled) {
    $_SESSION['message'] = 'Only enrolled students can enroll for the next semester.';
    redirect('student/dashboard.php');
}

// Check if student has verified grades
$grades_check = "SELECT COUNT(*) as grade_count FROM student_grades 
                WHERE user_id = :user_id AND status IN ('verified', 'finalized')";
$grades_stmt = $conn->prepare($grades_check);
$grades_stmt->bindParam(':user_id', $user_id);
$grades_stmt->execute();
$grades_result = $grades_stmt->fetch(PDO::FETCH_ASSOC);

if ($grades_result['grade_count'] == 0) {
    $_SESSION['message'] = 'You need to have verified grades before enrolling for the next semester.';
    redirect('student/dashboard.php');
}

// Get student's current year level from their sections
$current_level_query = "SELECT DISTINCT s.year_level, s.semester, s.academic_year
                        FROM section_enrollments se
                        JOIN sections s ON se.section_id = s.id
                        WHERE se.user_id = :user_id AND se.status = 'active'
                        ORDER BY s.academic_year DESC, s.semester DESC
                        LIMIT 1";
$current_level_stmt = $conn->prepare($current_level_query);
$current_level_stmt->bindParam(':user_id', $user_id);
$current_level_stmt->execute();
$current_level = $current_level_stmt->fetch(PDO::FETCH_ASSOC);

// Determine next term (year level and semester) BEFORE handling submission
$next_year_level = '1st Year';
$next_semester = 'First Semester';
if ($current_level) {
    $current_year = $current_level['year_level'];
    $current_sem = $current_level['semester'];

    // Normalize checks for semester strings
    $is_first = stripos($current_sem, 'First') !== false || stripos($current_sem, '1st') !== false;
    $is_second = stripos($current_sem, 'Second') !== false || stripos($current_sem, '2nd') !== false;

    if ($is_first) {
        // Next term: same year, Second Semester
        $next_year_level = $current_year;
        $next_semester = 'Second Semester';
    } elseif ($is_second) {
        // Next term: next year, First Semester
        switch ($current_year) {
            case '1st Year': $next_year_level = '2nd Year'; break;
            case '2nd Year': $next_year_level = '3rd Year'; break;
            case '3rd Year': $next_year_level = '4th Year'; break;
            default: $next_year_level = $current_year; break;
        }
        $next_semester = 'First Semester';
    } else {
        // Fallback if semester not recognized
        $next_year_level = $current_year;
        $next_semester = 'Second Semester';
    }
}

// Check for existing enrollment request
$existing_request = "SELECT * FROM next_semester_enrollments 
                    WHERE user_id = :user_id 
                    AND request_status IN ('pending', 'under_review')
                    ORDER BY created_at DESC LIMIT 1";
$existing_stmt = $conn->prepare($existing_request);
$existing_stmt->bindParam(':user_id', $user_id);
$existing_stmt->execute();
$pending_request = $existing_stmt->fetch(PDO::FETCH_ASSOC);

// Get student's program from their sections
$program_query = "SELECT DISTINCT p.id as program_id, p.program_code
                  FROM section_enrollments se
                  JOIN sections s ON se.section_id = s.id
                  JOIN programs p ON s.program_id = p.id
                  WHERE se.user_id = :user_id
                  AND se.status = 'active'
                  LIMIT 1";
$program_stmt = $conn->prepare($program_query);
$program_stmt->bindParam(':user_id', $user_id);
$program_stmt->execute();
$student_program = $program_stmt->fetch(PDO::FETCH_ASSOC);

// Get available sections for next term
$sections_query = "SELECT s.*, p.program_code, p.program_name,
                   (s.max_capacity - s.current_enrolled) as available_slots
                   FROM sections s
                   JOIN programs p ON s.program_id = p.id
                   WHERE s.year_level = :next_year_level
                   AND s.semester = :next_semester
                   AND s.program_id = :program_id
                   AND s.status = 'active'
                   AND s.current_enrolled < s.max_capacity
                   ORDER BY s.section_type, s.section_name";

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$pending_request) {
    // Lock targets to computed values to avoid missing/invalid POST keys
    $target_year = $current_level['academic_year'] ?? 'AY 2024-2025';
    $target_semester = $next_semester; // e.g., Second Semester if current is First
    $selected_section = $_POST['selected_section'] ?? null;
    $preferred_schedule = $_POST['preferred_schedule'] ?? '';
    
    if (empty($selected_section)) {
        $_SESSION['message'] = 'Please select a section.';
    } else {
        try {
            $conn->beginTransaction();
            
            // Create enrollment request with selected section
            $insert_request = "INSERT INTO next_semester_enrollments 
                              (user_id, target_academic_year, target_semester, current_year_level, 
                               selected_section_id, preferred_schedule, request_status)
                              VALUES (:user_id, :target_year, :target_semester, :current_level, 
                                      :section_id, :preferred_schedule, 'pending')";
            $insert_stmt = $conn->prepare($insert_request);
            $insert_stmt->bindParam(':user_id', $user_id);
            $insert_stmt->bindParam(':target_year', $target_year);
            $insert_stmt->bindParam(':target_semester', $target_semester);
            $insert_stmt->bindParam(':current_level', $current_level['year_level']);
            $insert_stmt->bindParam(':section_id', $selected_section);
            $insert_stmt->bindParam(':preferred_schedule', $preferred_schedule);
            $insert_stmt->execute();
            
            $conn->commit();
            $_SESSION['message'] = 'Next semester enrollment request submitted successfully! Please wait for admin approval.';
            redirect('student/dashboard.php');
            
        } catch (Exception $e) {
            $conn->rollBack();
            $_SESSION['message'] = 'Error submitting request: ' . $e->getMessage();
        }
    }
}

// (next term already computed above)

// Get sections for next term
$sections_stmt = $conn->prepare($sections_query);
$sections_stmt->bindParam(':next_year_level', $next_year_level);
$sections_stmt->bindParam(':next_semester', $next_semester);
$sections_stmt->bindParam(':program_id', $student_program['program_id']);
$sections_stmt->execute();
$available_sections = $sections_stmt->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Enroll for Next Semester - Student Portal</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        body {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            padding: 20px 0;
        }
        .card {
            border-radius: 15px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.2);
        }
        .section-card {
            border: 2px solid #e0e0e0;
            transition: all 0.3s;
            cursor: pointer;
        }
        .section-card:hover {
            border-color: #667eea;
            box-shadow: 0 5px 15px rgba(102, 126, 234, 0.3);
        }
        .section-card input[type="radio"]:checked ~ label {
            color: #667eea;
            font-weight: 500;
        }
        .form-check-input[type="radio"] {
            margin-top: 0.5em;
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="row mb-3">
            <div class="col">
                <a href="dashboard.php" class="btn btn-light">
                    <i class="fas fa-arrow-left me-2"></i>Back to Dashboard
                </a>
            </div>
        </div>

        <?php if ($pending_request): ?>
            <div class="card">
                <div class="card-header bg-warning text-dark">
                    <h4 class="mb-0"><i class="fas fa-clock me-2"></i>Pending Enrollment Request</h4>
                </div>
                <div class="card-body">
                    <div class="alert alert-info">
                        <i class="fas fa-info-circle me-2"></i>
                        You have a pending enrollment request for <strong><?php echo htmlspecialchars($pending_request['target_academic_year'] . ' - ' . $pending_request['target_semester']); ?></strong>.
                        <br><br>
                        <strong>Status:</strong> <?php echo strtoupper($pending_request['request_status']); ?><br>
                        <strong>Submitted:</strong> <?php echo date('F j, Y', strtotime($pending_request['created_at'])); ?><br>
                        <br>
                        Please wait for the admin to review and approve your request. You will be notified once your enrollment is processed.
                    </div>
                </div>
            </div>
        <?php else: ?>
            <div class="card">
                <div class="card-header bg-primary text-white">
                    <h4 class="mb-0"><i class="fas fa-calendar-plus me-2"></i>Enroll for Next Semester</h4>
                </div>
                <div class="card-body">
                    <?php if (isset($_SESSION['message'])): ?>
                        <div class="alert alert-warning alert-dismissible fade show">
                            <?php echo htmlspecialchars($_SESSION['message']); unset($_SESSION['message']); ?>
                            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                        </div>
                    <?php endif; ?>

                    <div class="alert alert-info">
                        <h5><i class="fas fa-info-circle me-2"></i>Enrollment Information</h5>
                        <p class="mb-2"><strong>Current Level:</strong> <?php echo htmlspecialchars($current_level['year_level'] ?? 'N/A'); ?></p>
                        <p class="mb-2"><strong>Current Semester:</strong> <?php echo htmlspecialchars($current_level['semester'] ?? 'N/A'); ?></p>
                        <p class="mb-0"><strong>Enrolling for:</strong> <?php echo htmlspecialchars($next_year_level . ' - ' . $next_semester); ?></p>
                    </div>

                    <form method="POST">
                        <div class="row mb-4">
                            <div class="col-md-6">
                                <label class="form-label"><strong>Academic Year</strong></label>
                                <select class="form-select" disabled>
                                    <option value="<?php echo htmlspecialchars($current_level['academic_year'] ?? 'AY 2024-2025'); ?>">
                                        <?php echo htmlspecialchars($current_level['academic_year'] ?? 'AY 2024-2025'); ?>
                                    </option>
                                </select>
                                <input type="hidden" name="target_academic_year" value="<?php echo htmlspecialchars($current_level['academic_year'] ?? 'AY 2024-2025'); ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label"><strong>Preferred Schedule</strong></label>
                                <select name="preferred_schedule" class="form-select">
                                    <option value="">Any</option>
                                    <option value="Morning">Morning</option>
                                    <option value="Afternoon">Afternoon</option>
                                    <option value="Evening">Evening</option>
                                </select>
                            </div>
                        </div>

                        <h5 class="mb-3">Select Section</h5>
                        <p class="text-muted">Choose a section for <?php echo htmlspecialchars($next_year_level . ' - ' . $next_semester); ?>. Courses will be enrolled automatically upon approval.</p>

                        <?php if (empty($available_sections)): ?>
                            <div class="alert alert-warning">
                                <i class="fas fa-exclamation-triangle me-2"></i>
                                No sections available for <?php echo htmlspecialchars($next_year_level . ' - ' . $next_semester); ?>. Please contact the registrar's office.
                            </div>
                        <?php else: ?>
                            <div class="row">
                                <?php foreach ($available_sections as $section): 
                                    $percentage = ($section['current_enrolled'] / $section['max_capacity']) * 100;
                                    $badge_class = $percentage >= 90 ? 'bg-danger' : ($percentage >= 70 ? 'bg-warning' : 'bg-success');
                                ?>
                                    <div class="col-md-12 mb-3">
                                        <div class="card section-card">
                                            <div class="card-body">
                                                <div class="form-check">
                                                    <input class="form-check-input" type="radio" 
                                                           name="selected_section" value="<?php echo $section['id']; ?>"
                                                           id="section_<?php echo $section['id']; ?>"
                                                           required>
                                                    <label class="form-check-label w-100" for="section_<?php echo $section['id']; ?>">
                                                        <div class="d-flex justify-content-between align-items-center">
                                                            <div>
                                                                <strong style="font-size: 1.1em;"><?php echo htmlspecialchars($section['section_name']); ?></strong>
                                                                <span class="badge <?php echo $section['section_type'] == 'Morning' ? 'bg-info' : ($section['section_type'] == 'Afternoon' ? 'bg-warning' : 'bg-dark'); ?> ms-2">
                                                                    <?php echo htmlspecialchars($section['section_type']); ?>
                                                                </span>
                                                                <br>
                                                                <small class="text-muted">
                                                                    <?php echo htmlspecialchars($section['program_code']); ?> • 
                                                                    <?php echo htmlspecialchars($section['year_level']); ?> • 
                                                                    <?php echo htmlspecialchars($section['semester']); ?>
                                                                </small>
                                                            </div>
                                                            <div class="text-end">
                                                                <div class="mb-2">
                                                                    <span class="badge <?php echo $badge_class; ?>">
                                                                        <?php echo $section['available_slots']; ?> slots available
                                                                    </span>
                                                                </div>
                                                                <small class="text-muted">
                                                                    <?php echo $section['current_enrolled']; ?> / <?php echo $section['max_capacity']; ?> enrolled
                                                                </small>
                                                            </div>
                                                        </div>
                                                    </label>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>

                            <div class="mt-4">
                                <button type="submit" class="btn btn-primary btn-lg">
                                    <i class="fas fa-paper-plane me-2"></i>Submit Enrollment Request
                                </button>
                            </div>
                        <?php endif; ?>
                    </form>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>

