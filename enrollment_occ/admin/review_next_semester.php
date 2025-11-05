<?php
require_once '../config/database.php';
require_once '../config/session_helper.php';

if (!isLoggedIn() || !isAdmin()) {
    redirect('public/login.php');
}

$request_id = $_GET['request_id'] ?? null;

if (!$request_id) {
    $_SESSION['message'] = 'Invalid request ID.';
    redirect('admin/dashboard.php');
}

$conn = (new Database())->getConnection();

// Get request details
$request_query = "SELECT nse.*, u.student_id, u.first_name, u.last_name, u.email
                  FROM next_semester_enrollments nse
                  JOIN users u ON nse.user_id = u.id
                  WHERE nse.id = :request_id";
$request_stmt = $conn->prepare($request_query);
$request_stmt->bindParam(':request_id', $request_id);
$request_stmt->execute();
$request = $request_stmt->fetch(PDO::FETCH_ASSOC);

if (!$request) {
    $_SESSION['message'] = 'Request not found.';
    redirect('admin/dashboard.php');
}

// Get selected section information (if any)
$selected_section = null;
if (!empty($request['selected_section_id'])) {
    $section_query = "SELECT s.*, p.program_code, p.program_name,
                      (s.max_capacity - s.current_enrolled) as available_slots
                      FROM sections s
                      JOIN programs p ON s.program_id = p.id
                      WHERE s.id = :section_id";
    $section_stmt = $conn->prepare($section_query);
    $section_stmt->bindParam(':section_id', $request['selected_section_id']);
    $section_stmt->execute();
    $selected_section = $section_stmt->fetch(PDO::FETCH_ASSOC);
}

// Get selected subjects with prerequisite information (using curriculum) - for legacy requests
$subjects_query = "SELECT nsss.*, c.course_code as subject_code, c.course_name as subject_name, c.units,
                   sp.prerequisite_curriculum_id, sp.minimum_grade,
                   pc.course_code as prereq_code, pc.course_name as prereq_name,
                   sg.grade as student_grade, sg.grade_letter
                   FROM next_semester_subject_selections nsss
                   JOIN curriculum c ON nsss.curriculum_id = c.id
                   LEFT JOIN subject_prerequisites sp ON c.id = sp.curriculum_id
                   LEFT JOIN curriculum pc ON sp.prerequisite_curriculum_id = pc.id
                   LEFT JOIN student_grades sg ON pc.id = sg.curriculum_id AND sg.user_id = :user_id
                   WHERE nsss.enrollment_request_id = :request_id
                   ORDER BY c.course_code";
$subjects_stmt = $conn->prepare($subjects_query);
$subjects_stmt->bindParam(':request_id', $request_id);
$subjects_stmt->bindParam(':user_id', $request['user_id']);
$subjects_stmt->execute();
$selected_subjects = $subjects_stmt->fetchAll(PDO::FETCH_ASSOC);

// Get student's current grades (using curriculum)
$grades_query = "SELECT sg.*, c.course_code as subject_code, c.course_name as subject_name
                 FROM student_grades sg
                 JOIN curriculum c ON sg.curriculum_id = c.id
                 WHERE sg.user_id = :user_id
                 AND sg.status IN ('verified', 'finalized')
                 ORDER BY sg.academic_year DESC, sg.semester DESC";
$grades_stmt = $conn->prepare($grades_query);
$grades_stmt->bindParam(':user_id', $request['user_id']);
$grades_stmt->execute();
$student_grades = $grades_stmt->fetchAll(PDO::FETCH_ASSOC);

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'];
    
    try {
        if ($action === 'approve') {
            $conn->beginTransaction();
            
            // Update request status
            $update_request = "UPDATE next_semester_enrollments 
                              SET request_status = 'approved',
                                  grades_verified = 1,
                                  prerequisites_checked = 1,
                                  processed_by = :admin_id,
                                  processed_at = NOW()
                              WHERE id = :request_id";
            $update_stmt = $conn->prepare($update_request);
            $update_stmt->bindParam(':admin_id', $_SESSION['user_id']);
            $update_stmt->bindParam(':request_id', $request_id);
            $update_stmt->execute();
            
            // Approve all subject selections (if any)
            $approve_subjects = "UPDATE next_semester_subject_selections 
                                SET status = 'approved' 
                                WHERE enrollment_request_id = :request_id";
            $approve_stmt = $conn->prepare($approve_subjects);
            $approve_stmt->bindParam(':request_id', $request_id);
            $approve_stmt->execute();
            
            // If a section was selected, assign student to that section
            if (!empty($request['selected_section_id'])) {
                require_once '../classes/Section.php';
                $section_obj = new Section();
                
                // Check if student is already in this section
                $check_enrollment = $conn->prepare("SELECT id FROM section_enrollments 
                                                    WHERE user_id = :user_id AND section_id = :section_id");
                $check_enrollment->bindParam(':user_id', $request['user_id']);
                $check_enrollment->bindParam(':section_id', $request['selected_section_id']);
                $check_enrollment->execute();
                
                if ($check_enrollment->rowCount() == 0) {
                    // Assign student to the selected section
                    $assignment_result = $section_obj->assignStudentToSection($request['user_id'], $request['selected_section_id']);
                    if (!$assignment_result['success']) {
                        throw new Exception('Failed to assign student to section: ' . ($assignment_result['message'] ?? 'Unknown error'));
                    }
                }
            }

            // Update enrolled_students table based on approved next semester enrollment
            // Get target values from the request
            $target_academic_year = $request['target_academic_year'];
            $target_semester = $request['target_semester'];
            $current_year_level = $request['current_year_level'];
            
            // Determine the new year_level based on target_semester
            // If target is Second Semester: stay in current year (e.g., 1st Year First → 1st Year Second)
            // If target is First Semester: advance to next year (e.g., 1st Year Second → 2nd Year First)
            $new_year_level = $current_year_level;
            $is_first_sem = (stripos($target_semester, 'First') !== false || stripos($target_semester, '1st') !== false);
            
            if ($is_first_sem) {
                // Moving to First Semester means advancing to next year level
                switch ($current_year_level) {
                    case '1st Year': $new_year_level = '2nd Year'; break;
                    case '2nd Year': $new_year_level = '3rd Year'; break;
                    case '3rd Year': $new_year_level = '4th Year'; break;
                    case '4th Year': $new_year_level = '5th Year'; break;
                    default: $new_year_level = $current_year_level; break;
                }
            }
            // else: Second Semester means staying in same year level

            // Get course/program from student's current enrolled_students or active section
            $course_sql = "SELECT COALESCE(
                            (SELECT course FROM enrolled_students WHERE user_id = :user_id LIMIT 1),
                            (SELECT pr.program_code 
                             FROM section_enrollments se
                             JOIN sections s ON se.section_id = s.id
                             JOIN programs pr ON s.program_id = pr.id
                             WHERE se.user_id = :user_id AND se.status = 'active'
                             ORDER BY se.enrolled_date DESC LIMIT 1)
                           ) as course";
            $course_stmt = $conn->prepare($course_sql);
            $course_stmt->bindParam(':user_id', $request['user_id']);
            $course_stmt->execute();
            $course_row = $course_stmt->fetch(PDO::FETCH_ASSOC);
            $program_code = $course_row['course'] ?? 'BSE';

            // Upsert into enrolled_students
            $check_sql = "SELECT id, student_type FROM enrolled_students WHERE user_id = :user_id";
            $check_stmt = $conn->prepare($check_sql);
            $check_stmt->bindParam(':user_id', $request['user_id']);
            $check_stmt->execute();
            $existing = $check_stmt->fetch(PDO::FETCH_ASSOC);

            if ($existing) {
                // Update existing enrolled_students record
                $upd_sql = "UPDATE enrolled_students
                            SET course = :course,
                                year_level = :year_level,
                                academic_year = :academic_year,
                                semester = :semester,
                                updated_at = NOW()
                            WHERE user_id = :user_id";
                $upd_stmt = $conn->prepare($upd_sql);
                $upd_stmt->bindParam(':course', $program_code);
                $upd_stmt->bindParam(':year_level', $new_year_level);
                $upd_stmt->bindParam(':academic_year', $target_academic_year);
                $upd_stmt->bindParam(':semester', $target_semester);
                $upd_stmt->bindParam(':user_id', $request['user_id']);
                $upd_stmt->execute();
            } else {
                // Insert new enrolled_students record
                $user_sql = "SELECT student_id FROM users WHERE id = :user_id";
                $user_stmt2 = $conn->prepare($user_sql);
                $user_stmt2->bindParam(':user_id', $request['user_id']);
                $user_stmt2->execute();
                $urow = $user_stmt2->fetch(PDO::FETCH_ASSOC);
                
                $ins_sql = "INSERT INTO enrolled_students (user_id, student_id, course, year_level, academic_year, semester, created_at, updated_at)
                            VALUES (:user_id, :student_id, :course, :year_level, :academic_year, :semester, NOW(), NOW())";
                $ins_stmt = $conn->prepare($ins_sql);
                $ins_stmt->bindParam(':user_id', $request['user_id']);
                $ins_stmt->bindParam(':student_id', $urow['student_id']);
                $ins_stmt->bindParam(':course', $program_code);
                $ins_stmt->bindParam(':year_level', $new_year_level);
                $ins_stmt->bindParam(':academic_year', $target_academic_year);
                $ins_stmt->bindParam(':semester', $target_semester);
                $ins_stmt->execute();
            }

            // Ensure users.enrollment_status is 'enrolled'
            $uupd = $conn->prepare("UPDATE users SET enrollment_status = 'enrolled' WHERE id = :user_id");
            $uupd->bindParam(':user_id', $request['user_id']);
            $uupd->execute();
            
            $conn->commit();
            $_SESSION['message'] = 'Enrollment request approved successfully!';
            
        } elseif ($action === 'reject') {
            $rejection_reason = $_POST['rejection_reason'];
            
            $update_request = "UPDATE next_semester_enrollments 
                              SET request_status = 'rejected',
                                  rejection_reason = :reason,
                                  processed_by = :admin_id,
                                  processed_at = NOW()
                              WHERE id = :request_id";
            $update_stmt = $conn->prepare($update_request);
            $update_stmt->bindParam(':reason', $rejection_reason);
            $update_stmt->bindParam(':admin_id', $_SESSION['user_id']);
            $update_stmt->bindParam(':request_id', $request_id);
            $update_stmt->execute();
            
            $_SESSION['message'] = 'Enrollment request rejected.';
        }
        
        redirect('admin/dashboard.php');
        
    } catch (Exception $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        $_SESSION['message'] = 'Error processing request: ' . $e->getMessage();
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Review Next Semester Enrollment - Admin</title>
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
            margin-bottom: 20px;
        }
        .prereq-met { background-color: #d4edda; }
        .prereq-not-met { background-color: #f8d7da; }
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

        <div class="card">
            <div class="card-header bg-primary text-white">
                <h4 class="mb-0"><i class="fas fa-clipboard-check me-2"></i>Review Next Semester Enrollment</h4>
            </div>
            <div class="card-body">
                <div class="row mb-4">
                    <div class="col-md-6">
                        <h5>Student Information</h5>
                        <table class="table table-sm">
                            <tr><th>Student ID:</th><td><?php echo htmlspecialchars($request['student_id']); ?></td></tr>
                            <tr><th>Name:</th><td><?php echo htmlspecialchars($request['first_name'] . ' ' . $request['last_name']); ?></td></tr>
                            <tr><th>Email:</th><td><?php echo htmlspecialchars($request['email']); ?></td></tr>
                            <tr><th>Current Level:</th><td><?php echo htmlspecialchars($request['current_year_level']); ?></td></tr>
                        </table>
                    </div>
                    <div class="col-md-6">
                        <h5>Enrollment Details</h5>
                        <table class="table table-sm">
                            <tr><th>Target Academic Year:</th><td><?php echo htmlspecialchars($request['target_academic_year']); ?></td></tr>
                            <tr><th>Target Semester:</th><td><?php echo htmlspecialchars($request['target_semester']); ?></td></tr>
                            <tr><th>Request Status:</th><td><span class="badge bg-warning"><?php echo strtoupper($request['request_status']); ?></span></td></tr>
                            <tr><th>Submitted:</th><td><?php echo date('F j, Y g:i A', strtotime($request['created_at'])); ?></td></tr>
                        </table>
                    </div>
                </div>

                <?php if ($selected_section): ?>
                    <h5 class="mb-3">Selected Section for Next Semester</h5>
                    <div class="card mb-4">
                        <div class="card-body">
                            <div class="row align-items-center">
                                <div class="col-md-8">
                                    <h5 class="mb-2">
                                        <strong><?php echo htmlspecialchars($selected_section['section_name']); ?></strong>
                                        <span class="badge <?php echo $selected_section['section_type'] == 'Morning' ? 'bg-info' : ($selected_section['section_type'] == 'Afternoon' ? 'bg-warning' : 'bg-dark'); ?> ms-2">
                                            <?php echo htmlspecialchars($selected_section['section_type']); ?>
                                        </span>
                                    </h5>
                                    <p class="mb-1">
                                        <strong>Program:</strong> <?php echo htmlspecialchars($selected_section['program_code'] . ' - ' . $selected_section['program_name']); ?>
                                    </p>
                                    <p class="mb-1">
                                        <strong>Year Level:</strong> <?php echo htmlspecialchars($selected_section['year_level']); ?>
                                    </p>
                                    <p class="mb-0">
                                        <strong>Semester:</strong> <?php echo htmlspecialchars($selected_section['semester']); ?>
                                    </p>
                                </div>
                                <div class="col-md-4 text-end">
                                    <div class="mb-2">
                                        <span class="badge <?php 
                                            $pct = ($selected_section['current_enrolled'] / $selected_section['max_capacity']) * 100;
                                            echo $pct >= 90 ? 'bg-danger' : ($pct >= 70 ? 'bg-warning' : 'bg-success');
                                        ?> fs-6">
                                            <?php echo $selected_section['available_slots']; ?> slots available
                                        </span>
                                    </div>
                                    <p class="text-muted mb-0">
                                        <?php echo $selected_section['current_enrolled']; ?> / <?php echo $selected_section['max_capacity']; ?> enrolled
                                    </p>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <h5 class="mb-3">Student's Current Grades</h5>
                <div class="table-responsive mb-4">
                    <table class="table table-bordered table-sm">
                        <thead class="table-light">
                            <tr>
                                <th>Subject Code</th>
                                <th>Subject Name</th>
                                <th>Grade</th>
                                <th>Term</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($student_grades as $grade): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($grade['subject_code']); ?></strong></td>
                                    <td><?php echo htmlspecialchars($grade['subject_name']); ?></td>
                                    <td>
                                        <strong><?php echo $grade['grade_letter']; ?></strong>
                                        <small class="text-muted">(<?php echo $grade['grade']; ?>)</small>
                                    </td>
                                    <td><?php echo htmlspecialchars($grade['academic_year'] . ' - ' . $grade['semester']); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if (!empty($selected_subjects)): ?>
                <h5 class="mb-3">Selected Subjects for Next Semester</h5>
                <div class="table-responsive mb-4">
                    <table class="table table-bordered">
                        <thead class="table-dark">
                            <tr>
                                <th>Subject Code</th>
                                <th>Subject Name</th>
                                <th>Units</th>
                                <th>Prerequisite</th>
                                <th>Student Grade</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php 
                            $total_units = 0;
                            $all_prerequisites_met = true;
                            
                            foreach ($selected_subjects as $subject): 
                                $total_units += $subject['units'];
                                $prereq_met = true;
                                
                                if ($subject['prerequisite_curriculum_id']) {
                                    if (!$subject['student_grade'] || $subject['student_grade'] > $subject['minimum_grade']) {
                                        $prereq_met = false;
                                        $all_prerequisites_met = false;
                                    }
                                }
                            ?>
                                <tr class="<?php echo $prereq_met ? 'prereq-met' : 'prereq-not-met'; ?>">
                                    <td><strong><?php echo htmlspecialchars($subject['subject_code']); ?></strong></td>
                                    <td><?php echo htmlspecialchars($subject['subject_name']); ?></td>
                                    <td><?php echo $subject['units']; ?></td>
                                    <td>
                                        <?php if ($subject['prerequisite_curriculum_id']): ?>
                                            <?php echo htmlspecialchars($subject['prereq_code'] . ' - ' . $subject['prereq_name']); ?>
                                            <br><small class="text-muted">Min Grade: <?php echo $subject['minimum_grade']; ?></small>
                                        <?php else: ?>
                                            <span class="text-muted">None</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($subject['student_grade']): ?>
                                            <strong><?php echo $subject['grade_letter']; ?></strong> (<?php echo $subject['student_grade']; ?>)
                                        <?php else: ?>
                                            <span class="text-danger">Not taken</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($prereq_met): ?>
                                            <span class="badge bg-success"><i class="fas fa-check"></i> Eligible</span>
                                        <?php else: ?>
                                            <span class="badge bg-danger"><i class="fas fa-times"></i> Not Eligible</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot class="table-light">
                            <tr>
                                <td colspan="2"><strong>Total Units:</strong></td>
                                <td colspan="4"><strong><?php echo $total_units; ?></strong></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <?php if (!$all_prerequisites_met): ?>
                    <div class="alert alert-warning">
                        <i class="fas fa-exclamation-triangle me-2"></i>
                        <strong>Warning:</strong> Some subjects have unmet prerequisites. Student may not be eligible for those subjects.
                    </div>
                <?php endif; ?>
                <?php endif; ?>

                <div class="d-flex gap-2 justify-content-end">
                    <form method="POST" onsubmit="return confirm('Reject this enrollment request?')">
                        <input type="hidden" name="action" value="reject">
                        <div class="mb-2">
                            <textarea name="rejection_reason" class="form-control" rows="2" 
                                      placeholder="Reason for rejection (optional)"></textarea>
                        </div>
                        <button type="submit" class="btn btn-danger">
                            <i class="fas fa-times me-2"></i>Reject Request
                        </button>
                    </form>
                    
                    <form method="POST" onsubmit="return confirm('Approve this enrollment request?')">
                        <input type="hidden" name="action" value="approve">
                        <button type="submit" class="btn btn-success btn-lg">
                            <i class="fas fa-check me-2"></i>Approve Enrollment
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>

