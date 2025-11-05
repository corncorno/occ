<?php
require_once '../config/database.php';
require_once '../config/session_helper.php';
require_once '../classes/Admin.php';
require_once '../classes/User.php';
require_once '../classes/Curriculum.php';
require_once '../classes/Section.php';
require_once '../classes/Chatbot.php';

// Check if user is logged in and is an admin
if (!isLoggedIn() || !isAdmin()) {
    redirect('public/login.php');
}

$admin = new Admin();
$user = new User();
$curriculum = new Curriculum();
$section = new Section();
$chatbot = new Chatbot();

// Validate session against admins table to prevent session confusion
$current_admin_info = $admin->getAdminById($_SESSION['user_id']);
if (!$current_admin_info) {
    // Admin not found in database, logout
    session_destroy();
    redirect('public/login.php');
}

// Update session role if it somehow got corrupted
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    $_SESSION['role'] = 'admin';
}

// Update session to ensure admin flag is set
if (!isset($_SESSION['is_admin']) || $_SESSION['is_admin'] !== true) {
    $_SESSION['is_admin'] = true;
}

$all_users = $user->getAllUsers();
$all_programs = $curriculum->getAllPrograms();
$all_sections = $section->getAllSections();

// Get all student document checklists
$db = new Database();
$conn = $db->getConnection();
$checklist_query = "SELECT dc.*, u.student_id, u.first_name, u.last_name, u.enrollment_status 
                    FROM users u 
                    LEFT JOIN document_checklists dc ON u.id = dc.user_id 
                    WHERE u.role = 'student' 
                    ORDER BY u.last_name, u.first_name";
$stmt = $conn->prepare($checklist_query);
$stmt->execute();
$all_checklists = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get enrolled students with their details and program information from assigned sections
$enrolled_query = "SELECT es.*, u.first_name, u.last_name, u.email, u.phone, u.status, u.created_at,
                   GROUP_CONCAT(DISTINCT p.program_code ORDER BY p.program_code SEPARATOR ', ') as program_codes,
                   GROUP_CONCAT(DISTINCT p.program_name ORDER BY p.program_code SEPARATOR ', ') as program_names,
                   GROUP_CONCAT(DISTINCT s.year_level ORDER BY s.year_level SEPARATOR ', ') as section_year_levels,
                   GROUP_CONCAT(DISTINCT s.semester ORDER BY s.semester SEPARATOR ', ') as section_semesters,
                   GROUP_CONCAT(DISTINCT s.academic_year ORDER BY s.academic_year SEPARATOR ', ') as section_academic_years,
                   GROUP_CONCAT(DISTINCT CONCAT(s.section_name, ' (', s.year_level, ' - ', s.semester, ')') ORDER BY s.section_name SEPARATOR ', ') as assigned_sections
                   FROM enrolled_students es
                   JOIN users u ON es.user_id = u.id
                   LEFT JOIN section_enrollments se ON u.id = se.user_id AND se.status = 'active'
                   LEFT JOIN sections s ON se.section_id = s.id
                   LEFT JOIN programs p ON s.program_id = p.id
                   GROUP BY es.user_id, es.id, u.first_name, u.last_name, u.email, u.phone, u.status, u.created_at,
                            es.course, es.year_level, es.student_type, es.academic_year, es.semester, es.enrolled_date
                   ORDER BY es.enrolled_date DESC";
$enrolled_stmt = $conn->prepare($enrolled_query);
$enrolled_stmt->execute();
$all_enrolled_students = $enrolled_stmt->fetchAll(PDO::FETCH_ASSOC);

// Get section assignments for all students
$section_assignments_query = "SELECT se.user_id, se.section_id, se.enrolled_date,
                               s.section_name, s.year_level, s.semester, s.academic_year,
                               p.program_code, p.program_name
                               FROM section_enrollments se
                               JOIN sections s ON se.section_id = s.id
                               JOIN programs p ON s.program_id = p.id
                               WHERE se.status = 'active'";
$section_assignments_stmt = $conn->prepare($section_assignments_query);
$section_assignments_stmt->execute();
$section_assignments_raw = $section_assignments_stmt->fetchAll(PDO::FETCH_ASSOC);

// Group section assignments by user_id
$section_assignments = [];
foreach ($section_assignments_raw as $assignment) {
    $user_id = $assignment['user_id'];
    if (!isset($section_assignments[$user_id])) {
        $section_assignments[$user_id] = [];
    }
    $section_assignments[$user_id][] = $assignment;
}

$message = '';
if (isset($_SESSION['message'])) {
    $message = $_SESSION['message'];
    unset($_SESSION['message']);
}

// Count statistics
$total_students = count(array_filter($all_users, function($u) { return $u['role'] == 'student'; }));
$active_students = count(array_filter($all_users, function($u) { return $u['role'] == 'student' && $u['status'] == 'active'; }));
$pending_students = count(array_filter($all_users, function($u) { return $u['role'] == 'student' && ($u['enrollment_status'] ?? 'pending') == 'pending'; }));
$enrolled_students = count($all_enrolled_students);

// Get total courses from curriculum
$curriculum_courses_query = "SELECT COUNT(DISTINCT course_code) as total FROM curriculum";
$curriculum_courses_stmt = $conn->prepare($curriculum_courses_query);
$curriculum_courses_stmt->execute();
$total_courses = $curriculum_courses_stmt->fetch(PDO::FETCH_ASSOC)['total'];

// Course enrollments = enrolled students count
$total_enrollments = $enrolled_students;

// Get latest enrollments from enrolled_students
$latest_enrollments_query = "SELECT es.*, u.first_name, u.last_name, u.student_id, u.email
                             FROM enrolled_students es
                             JOIN users u ON es.user_id = u.id
                             ORDER BY es.enrolled_date DESC
                             LIMIT 5";
$latest_enrollments_stmt = $conn->prepare($latest_enrollments_query);
$latest_enrollments_stmt->execute();
$latest_enrollments = $latest_enrollments_stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard - <?php echo SITE_NAME; ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        .sidebar {
            background: linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%);
            min-height: 100vh;
            color: white;
        }
        .nav-link {
            color: rgba(255,255,255,0.8);
            border-radius: 10px;
            margin: 5px 0;
        }
        .nav-link:hover, .nav-link.active {
            background: rgba(255,255,255,0.2);
            color: white;
        }
        .card {
            border: none;
            box-shadow: 0 5px 15px rgba(0,0,0,0.1);
            border-radius: 15px;
        }
        .card-header {
            background: linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%);
            color: white;
            border-radius: 15px 15px 0 0 !important;
        }
        .stat-card {
            background: linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%);
            color: white;
            border-radius: 15px;
        }
        .btn-action {
            border-radius: 20px;
            padding: 5px 15px;
            margin: 2px;
        }
        
        /* Filter Section Styles */
        .filter-card {
            border: 1px solid #dee2e6;
            border-radius: 8px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
        }
        
        .filter-card .card-header {
            background: linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%);
            color: white;
            border-radius: 8px 8px 0 0;
            transition: background-color 0.3s ease;
        }
        
        .filter-card .card-header:hover {
            background: linear-gradient(135deg, #5a67d8 0%, #6b46c1 100%);
        }
        
        #filter-toggle-icon {
            transition: transform 0.3s ease;
        }
        
        .form-label {
            font-weight: 600;
            color: #495057;
            font-size: 0.9rem;
        }
        
        .form-select:focus, .form-control:focus {
            border-color: #667eea;
            box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.25);
        }
        
        .input-group-text {
            background-color: #f8f9fa;
            border-color: #ced4da;
        }
        
        /* Sortable Column Headers */
        th[data-sort] {
            position: relative;
            user-select: none;
        }
        
        th[data-sort]:hover {
            background-color: rgba(255,255,255,0.1);
        }
        
        th[data-sort] i {
            opacity: 0.5;
            margin-left: 5px;
        }
        
        th[data-sort]:hover i {
            opacity: 0.8;
        }
        
        /* No Results Styling */
        #no-results {
            background-color: #f8f9fa;
            border-radius: 8px;
            border: 2px dashed #dee2e6;
        }
        
        /* Responsive Filter Layout */
        @media (max-width: 768px) {
            .filter-card .row .col-md-2 {
                margin-bottom: 1rem;
            }
        }
        
        /* Filter Summary */
        .filter-summary {
            background-color: #e9ecef;
            border-radius: 4px;
            padding: 8px 12px;
            font-size: 0.875rem;
        }
        
        /* Clickable Row Styles */
        .clickable-row:hover {
            background-color: #f8f9fa !important;
        }
        
        .clickable-row .expand-icon {
            transition: transform 0.3s ease;
        }
        
        .action-row {
            border-top: 2px solid #dee2e6;
        }
        
        .action-row td {
            padding: 0 !important;
        }
    </style>
</head>
<body>
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar -->
            <div class="col-md-3 col-lg-2 sidebar p-3">
                <div class="text-center mb-4">
                    <i class="fas fa-cog fa-3x mb-2"></i>
                    <h5>Admin Panel</h5>
                </div>
                
                <div class="mb-4">
                    <h6 class="text-white-50">Welcome,</h6>
                    <h5><?php echo $_SESSION['first_name'] . ' ' . $_SESSION['last_name']; ?></h5>
                    <small class="text-white-50">ID: <?php echo $_SESSION['admin_id'] ?? 'N/A'; ?></small><br>
                    <small class="text-white-50">Registrar/Admin</small>
                </div>
                
                <nav class="nav flex-column">
                    <a href="#" class="nav-link active" onclick="showSection('dashboard')">
                        <i class="fas fa-tachometer-alt me-2"></i>Dashboard
                    </a>
                    <a href="#" class="nav-link" onclick="showSection('pending-students')">
                        <i class="fas fa-user-clock me-2"></i>Pending Students
                    </a>
                    <a href="#" class="nav-link" onclick="showSection('enrolled-students')">
                        <i class="fas fa-user-graduate me-2"></i>Enrolled Students
                    </a>
                    
                    <a href="#" class="nav-link" onclick="showSection('sections')">
                        <i class="fas fa-users-class me-2"></i>Sections
                    </a>
                    <a href="#" class="nav-link" onclick="showSection('documents')">
                        <i class="fas fa-file-alt me-2"></i>Document Checklists
                    </a>
                    <a href="#" class="nav-link" onclick="showSection('curriculum')">
                        <i class="fas fa-graduation-cap me-2"></i>Curriculum
                    </a>
                    <a href="student_grading.php" class="nav-link">
                        <i class="fas fa-clipboard-list me-2"></i>Student Grading
                    </a>
                    <a href="#" class="nav-link" onclick="showSection('next-semester')">
                        <i class="fas fa-calendar-alt me-2"></i>Next Semester Enrollments
                    </a>
                    <a href="#" class="nav-link" onclick="showSection('chatbot')">
                        <i class="fas fa-robot me-2"></i>Chatbot FAQs
                    </a>
                    <a href="bulk_import.php" class="nav-link">
                        <i class="fas fa-file-import me-2"></i>Bulk Import
                    </a>
                    <a href="../student/logout.php" class="nav-link">
                        <i class="fas fa-sign-out-alt me-2"></i>Logout
                    </a>
                </nav>
            </div>
            
            <!-- Main Content -->
            <div class="col-md-9 col-lg-10 p-4">
                <?php if ($message): ?>
                    <div class="alert alert-info alert-dismissible fade show" role="alert">
                        <?php echo $message; ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>
                
                <!-- Dashboard Section -->
                <div id="dashboard" class="content-section">
                    <h2 class="mb-4">Admin Dashboard</h2>
                    
                    <div class="row mb-4">
                        <div class="col-md-3 mb-3">
                            <div class="card stat-card text-center">
                                <div class="card-body">
                                    <i class="fas fa-user-clock fa-3x mb-3"></i>
                                    <h3><?php echo $pending_students; ?></h3>
                                    <p class="mb-0">Pending Students</p>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3 mb-3">
                            <div class="card stat-card text-center">
                                <div class="card-body">
                                    <i class="fas fa-user-graduate fa-3x mb-3"></i>
                                    <h3><?php echo $enrolled_students; ?></h3>
                                    <p class="mb-0">Enrolled Students</p>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3 mb-3">
                            <div class="card stat-card text-center">
                                <div class="card-body">
                                    <i class="fas fa-book fa-3x mb-3"></i>
                                    <h3><?php echo $total_courses; ?></h3>
                                    <p class="mb-0">Total Courses</p>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3 mb-3">
                            <div class="card stat-card text-center">
                                <div class="card-body">
                                    <i class="fas fa-clipboard-list fa-3x mb-3"></i>
                                    <h3><?php echo $total_enrollments; ?></h3>
                                    <p class="mb-0">Course Enrollments</p>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <div class="row">
                        <div class="col-md-6">
                            <div class="card">
                                <div class="card-header">
                                    <h5 class="mb-0"><i class="fas fa-user-clock me-2"></i>Pending Approvals</h5>
                                </div>
                                <div class="card-body">
                                    <?php if ($pending_students > 0): ?>
                                        <p class="mb-2">You have <strong><?php echo $pending_students; ?></strong> student(s) waiting for approval.</p>
                        <button class="btn btn-warning btn-sm" onclick="showSection('pending-students')">
                                            <i class="fas fa-eye me-1"></i>Review Students
                                        </button>
                                    <?php else: ?>
                                        <p class="text-muted mb-0">No pending approvals at this time.</p>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="card">
                                <div class="card-header">
                                    <h5 class="mb-0"><i class="fas fa-chart-bar me-2"></i>Recent Activity</h5>
                                </div>
                                <div class="card-body">
                                    <p class="mb-1"><strong>Latest Enrollments:</strong></p>
                                    <?php if (empty($latest_enrollments)): ?>
                                        <p class="text-muted mb-0">No recent enrollment activity.</p>
                                    <?php else: ?>
                                        <?php foreach (array_slice($latest_enrollments, 0, 5) as $recent): ?>
                                            <small class="d-block mb-2">
                                                <i class="fas fa-user-graduate text-primary me-1"></i>
                                                <strong><?php echo htmlspecialchars($recent['student_id']); ?></strong> - 
                                                <?php echo htmlspecialchars($recent['first_name'] . ' ' . $recent['last_name']); ?>
                                                <br>
                                                <span class="text-muted ms-3">
                                                    <?php echo !empty($recent['course']) ? htmlspecialchars($recent['course']) : 'Program enrollment'; ?> - 
                                                    <?php echo date('M j, Y', strtotime($recent['enrolled_date'])); ?>
                                                </span>
                                            </small>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                
                <!-- Users Management Section (Hidden - Content moved to Pending Students) -->
                <div id="users" class="content-section" style="display: none;">
                    <script>
                        // Redirect to pending students section
                        window.location.hash = 'pending-students';
                        showSection('pending-students');
                    </script>
                </div>
                
        <!-- Sections Management Section -->
        <div id="sections" class="content-section" style="display: none;">
            <div class="d-flex justify-content-between align-items-center mb-4">
                <h2>Class Sections</h2>
                <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addSectionModal">
                    <i class="fas fa-plus me-2"></i>Add New Section
                </button>
            </div>
            
            <!-- Filters Section -->
            <div class="card mb-4">
                <div class="card-header" style="cursor: pointer;" onclick="toggleFilters()">
                    <h5 class="mb-0">
                        <i class="fas fa-filter me-2"></i>Filter Sections
                        <i class="fas fa-chevron-down float-end" id="filter-toggle-icon"></i>
                    </h5>
                </div>
                <div class="card-body" id="filter-body" style="display: none;">
                    <div class="row g-3">
                        <!-- Program Filter -->
                        <div class="col-md-2">
                            <label for="filter_program" class="form-label">Program</label>
                            <select class="form-select" id="filter_program" onchange="filterSections()">
                                <option value="">All Programs</option>
                                <?php foreach ($all_programs as $program): ?>
                                    <option value="<?php echo htmlspecialchars($program['program_code']); ?>">
                                        <?php echo htmlspecialchars($program['program_code']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <!-- Year Level Filter -->
                        <div class="col-md-2">
                            <label for="filter_year" class="form-label">Year Level</label>
                            <select class="form-select" id="filter_year" onchange="filterSections()">
                                <option value="">All Years</option>
                                <option value="1st Year">1st Year</option>
                                <option value="2nd Year">2nd Year</option>
                                <option value="3rd Year">3rd Year</option>
                                <option value="4th Year">4th Year</option>
                                <option value="5th Year">5th Year</option>
                            </select>
                        </div>
                        
                        <!-- Semester Filter -->
                        <div class="col-md-2">
                            <label for="filter_semester" class="form-label">Semester</label>
                            <select class="form-select" id="filter_semester" onchange="filterSections()">
                                <option value="">All Semesters</option>
                                <option value="First Semester">First Semester</option>
                                <option value="Second Semester">Second Semester</option>
                                <option value="Summer">Summer</option>
                            </select>
                        </div>
                        
                        <!-- Section Type Filter -->
                        <div class="col-md-2">
                            <label for="filter_type" class="form-label">Section Type</label>
                            <select class="form-select" id="filter_type" onchange="filterSections()">
                                <option value="">All Types</option>
                                <option value="Morning">Morning</option>
                                <option value="Afternoon">Afternoon</option>
                                <option value="Evening">Evening</option>
                            </select>
                        </div>
                        
                        <!-- Status Filter -->
                        <div class="col-md-2">
                            <label for="filter_status" class="form-label">Status</label>
                            <select class="form-select" id="filter_status" onchange="filterSections()">
                                <option value="">All Status</option>
                                <option value="active">Active</option>
                                <option value="inactive">Inactive</option>
                            </select>
                        </div>
                        
                        <!-- Capacity Filter -->
                        <div class="col-md-2">
                            <label for="filter_capacity" class="form-label">Capacity</label>
                            <select class="form-select" id="filter_capacity" onchange="filterSections()">
                                <option value="">All Capacities</option>
                                <option value="available">Has Space</option>
                                <option value="full">Full</option>
                                <option value="almost-full">Almost Full (90%+)</option>
                            </select>
                        </div>
                    </div>
                    
                    <!-- Search and Sort Row -->
                    <div class="row g-3 mt-2">
                        <!-- Search -->
                        <div class="col-md-6">
                            <label for="search_sections" class="form-label">Search Sections</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-search"></i></span>
                                <input type="text" class="form-control" id="search_sections" 
                                       placeholder="Search by section name, program, or room..." 
                                       onkeyup="filterSections()">
                            </div>
                        </div>
                        
                        <!-- Sort Options -->
                        <div class="col-md-3">
                            <label for="sort_sections" class="form-label">Sort By</label>
                            <select class="form-select" id="sort_sections" onchange="filterSections()">
                                <option value="program">Program</option>
                                <option value="year">Year Level</option>
                                <option value="semester">Semester</option>
                                <option value="type">Section Type</option>
                                <option value="capacity">Capacity</option>
                                <option value="enrolled">Enrollment</option>
                                <option value="status">Status</option>
                            </select>
                        </div>
                        
                        <!-- Sort Direction -->
                        <div class="col-md-2">
                            <label for="sort_direction" class="form-label">Direction</label>
                            <select class="form-select" id="sort_direction" onchange="filterSections()">
                                <option value="asc">Ascending</option>
                                <option value="desc">Descending</option>
                            </select>
                        </div>
                        
                        <!-- Clear Filters -->
                        <div class="col-md-1">
                            <label class="form-label">&nbsp;</label>
                            <button type="button" class="btn btn-outline-secondary w-100" onclick="clearFilters()" 
                                    title="Clear all filters">
                                <i class="fas fa-times"></i>
                            </button>
                        </div>
                    </div>
                    
                    <!-- Filter Results Summary -->
                    <div class="mt-3">
                        <small class="text-muted">
                            Showing <span id="filtered-count"><?php echo count($all_sections); ?></span> of 
                            <span id="total-count"><?php echo count($all_sections); ?></span> sections
                        </small>
                    </div>
                </div>
            </div>
                    
                    <div class="table-responsive">
                        <table class="table table-hover" id="sections-table">
                            <thead class="table-dark">
                                <tr>
                                    <th data-sort="program">Program <i class="fas fa-sort"></i></th>
                                    <th data-sort="year">Year Level <i class="fas fa-sort"></i></th>
                                    <th data-sort="semester">Semester <i class="fas fa-sort"></i></th>
                                    <th data-sort="section">Section Name <i class="fas fa-sort"></i></th>
                                    <th data-sort="type">Type <i class="fas fa-sort"></i></th>
                                    <th data-sort="capacity">Capacity <i class="fas fa-sort"></i></th>
                                    <th data-sort="enrolled">Enrolled <i class="fas fa-sort"></i></th>
                                    <th data-sort="available">Available <i class="fas fa-sort"></i></th>
                                    <th data-sort="status">Status <i class="fas fa-sort"></i></th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody id="sections-table-body">
                                <?php foreach ($all_sections as $sec): ?>
                                    <?php 
                                    $available = $sec['max_capacity'] - $sec['current_enrolled'];
                                    $percentage = ($sec['current_enrolled'] / $sec['max_capacity']) * 100;
                                    $status_class = $percentage >= 90 ? 'bg-danger' : ($percentage >= 70 ? 'bg-warning' : 'bg-success');
                                    ?>
                                    <tr class="section-row" 
                                        data-id="<?php echo $sec['id']; ?>"
                                        data-program="<?php echo htmlspecialchars($sec['program_code']); ?>"
                                        data-year="<?php echo htmlspecialchars($sec['year_level']); ?>"
                                        data-semester="<?php echo htmlspecialchars($sec['semester']); ?>"
                                        data-section="<?php echo htmlspecialchars($sec['section_name']); ?>"
                                        data-type="<?php echo htmlspecialchars($sec['section_type']); ?>"
                                        data-capacity="<?php echo $sec['max_capacity']; ?>"
                                        data-enrolled="<?php echo $sec['current_enrolled']; ?>"
                                        data-available="<?php echo $available; ?>"
                                        data-status="<?php echo $sec['status']; ?>"
                                        data-percentage="<?php echo $percentage; ?>"
                                        data-search-text="<?php echo htmlspecialchars(strtolower($sec['program_code'] . ' ' . $sec['year_level'] . ' ' . $sec['semester'] . ' ' . $sec['section_name'] . ' ' . $sec['section_type'])); ?>">
                                        <td><strong><?php echo htmlspecialchars($sec['program_code']); ?></strong></td>
                                        <td><?php echo htmlspecialchars($sec['year_level']); ?></td>
                                        <td><?php echo htmlspecialchars($sec['semester']); ?></td>
                                        <td><?php echo htmlspecialchars($sec['section_name']); ?></td>
                                        <td>
                                            <span class="badge <?php echo $sec['section_type'] == 'Morning' ? 'bg-info' : ($sec['section_type'] == 'Afternoon' ? 'bg-warning' : 'bg-dark'); ?>">
                                                <?php echo htmlspecialchars($sec['section_type']); ?>
                                            </span>
                                        </td>
                                        <td id="capacity-<?php echo $sec['id']; ?>"><?php echo $sec['max_capacity']; ?></td>
                                        <td id="enrolled-<?php echo $sec['id']; ?>"><?php echo $sec['current_enrolled']; ?></td>
                                        <td><span class="badge <?php echo $status_class; ?>" id="available-<?php echo $sec['id']; ?>"><?php echo $available; ?></span></td>
                                        <td>
                                            <span class="badge <?php echo $sec['status'] == 'active' ? 'bg-success' : 'bg-secondary'; ?>">
                                                <?php echo ucfirst($sec['status']); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <button class="btn btn-sm btn-success btn-action" onclick="manageSchedule(<?php echo $sec['id']; ?>, '<?php echo htmlspecialchars($sec['section_name']); ?>', <?php echo $sec['program_id']; ?>, '<?php echo $sec['year_level']; ?>', '<?php echo $sec['semester']; ?>')">
                                                <i class="fas fa-calendar-alt"></i> Schedule
                                            </button>
                                            <button class="btn btn-sm btn-primary btn-action" onclick="editSection(<?php echo $sec['id']; ?>, '<?php echo htmlspecialchars($sec['section_name']); ?>', <?php echo $sec['max_capacity']; ?>, '<?php echo $sec['status']; ?>')">
                                                <i class="fas fa-edit"></i> Edit
                                            </button>
                                            <button class="btn btn-sm btn-info btn-action" onclick="viewSectionStudents(<?php echo $sec['id']; ?>, '<?php echo htmlspecialchars($sec['section_name']); ?>')">
                                                <i class="fas fa-users"></i> Students
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    
                    <!-- No Results Message -->
                    <div id="no-results" class="text-center py-4" style="display: none;">
                        <i class="fas fa-search fa-3x text-muted mb-3"></i>
                        <h5 class="text-muted">No sections found</h5>
                        <p class="text-muted">Try adjusting your filters or search terms.</p>
                        <button class="btn btn-outline-primary" onclick="clearFilters()">
                            <i class="fas fa-refresh me-2"></i>Clear Filters
                        </button>
                    </div>
                </div>
                
                <!-- Document Checklists Section -->
                <div id="documents" class="content-section" style="display: none;">
                    <h2 class="mb-4">Student Document Checklists</h2>
                    
                    <div class="table-responsive">
                        <table class="table table-hover">
                            <thead class="table-dark">
                                <tr>
                                    <th>Student ID</th>
                                    <th>Name</th>
                                    <th>Enrollment Status</th>
                                    <th>Birth Cert.</th>
                                    <th>Report Card</th>
                                    <th>Good Moral</th>
                                    <th>ID Photo</th>
                                    <th>COE</th>
                                    <th>Medical</th>
                                    <th>TOR</th>
                                    <th>Progress</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($all_checklists as $check): ?>
                                    <?php
                                    $docs = ['birth_certificate', 'report_card', 'good_moral', 'id_photo', 
                                             'certificate_of_enrollment', 'medical_certificate', 'transcript_of_records'];
                                    $completed = 0;
                                    foreach ($docs as $doc) {
                                        if (isset($check[$doc]) && $check[$doc]) $completed++;
                                    }
                                    $progress = round(($completed / count($docs)) * 100);
                                    ?>
                                    <tr>
                                        <td><strong><?php echo htmlspecialchars($check['student_id']); ?></strong></td>
                                        <td><?php echo htmlspecialchars($check['first_name'] . ' ' . $check['last_name']); ?></td>
                                        <td>
                                            <form method="POST" action="update_enrollment_status.php" style="display: inline;">
                                                <input type="hidden" name="user_id" value="<?php echo $check['user_id']; ?>">
                                                <select name="enrollment_status" class="form-select form-select-sm" onchange="this.form.submit()">
                                                    <option value="pending" <?php echo ($check['enrollment_status'] ?? 'pending') == 'pending' ? 'selected' : ''; ?>>Pending</option>
                                                    <option value="enrolled" <?php echo ($check['enrollment_status'] ?? 'pending') == 'enrolled' ? 'selected' : ''; ?>>Enrolled</option>
                                                </select>
                                            </form>
                                        </td>
                                        <td class="text-center">
                                            <?php echo isset($check['birth_certificate']) && $check['birth_certificate'] ? '<i class="fas fa-check-circle text-success"></i>' : '<i class="fas fa-times-circle text-danger"></i>'; ?>
                                        </td>
                                        <td class="text-center">
                                            <?php echo isset($check['report_card']) && $check['report_card'] ? '<i class="fas fa-check-circle text-success"></i>' : '<i class="fas fa-times-circle text-danger"></i>'; ?>
                                        </td>
                                        <td class="text-center">
                                            <?php echo isset($check['good_moral']) && $check['good_moral'] ? '<i class="fas fa-check-circle text-success"></i>' : '<i class="fas fa-times-circle text-danger"></i>'; ?>
                                        </td>
                                        <td class="text-center">
                                            <?php echo isset($check['id_photo']) && $check['id_photo'] ? '<i class="fas fa-check-circle text-success"></i>' : '<i class="fas fa-times-circle text-danger"></i>'; ?>
                                        </td>
                                        <td class="text-center">
                                            <?php echo isset($check['certificate_of_enrollment']) && $check['certificate_of_enrollment'] ? '<i class="fas fa-check-circle text-success"></i>' : '<i class="fas fa-times-circle text-danger"></i>'; ?>
                                        </td>
                                        <td class="text-center">
                                            <?php echo isset($check['medical_certificate']) && $check['medical_certificate'] ? '<i class="fas fa-check-circle text-success"></i>' : '<i class="fas fa-times-circle text-danger"></i>'; ?>
                                        </td>
                                        <td class="text-center">
                                            <?php echo isset($check['transcript_of_records']) && $check['transcript_of_records'] ? '<i class="fas fa-check-circle text-success"></i>' : '<i class="fas fa-times-circle text-danger"></i>'; ?>
                                        </td>
                                        <td>
                                            <div class="progress" style="height: 20px;">
                                                <div class="progress-bar <?php echo $progress == 100 ? 'bg-success' : ($progress >= 50 ? 'bg-warning' : 'bg-danger'); ?>" 
                                                     role="progressbar" 
                                                     style="width: <?php echo $progress; ?>%">
                                                    <?php echo $progress; ?>%
                                                </div>
                                            </div>
                                            </td>
                                        <td>
                                            <button class="btn btn-primary btn-action btn-sm" 
                                                    onclick="editDocuments(<?php echo $check['user_id']; ?>, '<?php echo htmlspecialchars($check['first_name'] . ' ' . $check['last_name']); ?>')">
                                                <i class="fas fa-edit"></i> Edit
                                                        </button>
                                            </td>
                                        </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                
                <!-- Curriculum Management Section -->
                <div id="curriculum" class="content-section" style="display: none;">
                    <h2 class="mb-4">Curriculum Management</h2>
                    
                    <!-- Program Selector -->
                    <div class="card mb-4">
                        <div class="card-header">
                            <h5 class="mb-0"><i class="fas fa-book-open me-2"></i>Select Program</h5>
                        </div>
                        <div class="card-body">
                            <div class="row">
                                <?php foreach ($all_programs as $program): ?>
                                    <div class="col-md-4 mb-3">
                                        <div class="card h-100" style="cursor: pointer;" onclick="viewCurriculum(<?php echo $program['id']; ?>, '<?php echo htmlspecialchars($program['program_code']); ?>')">
                                            <div class="card-body text-center">
                                                <i class="fas fa-graduation-cap fa-3x text-primary mb-3"></i>
                                                <h5><?php echo htmlspecialchars($program['program_code']); ?></h5>
                                                <p class="small text-muted"><?php echo htmlspecialchars($program['program_name']); ?></p>
                                                <div class="mt-2">
                                                    <span class="badge bg-info"><?php echo $program['total_units']; ?> units</span>
                                                    <span class="badge bg-secondary"><?php echo $program['years_to_complete']; ?> years</span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Curriculum Display Area -->
                    <div id="curriculum-display" style="display: none;">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h3 id="curriculum-title">Program Curriculum</h3>
                            <button class="btn btn-primary" onclick="showAddCurriculumModal()">
                                <i class="fas fa-plus me-2"></i>Add Course to Curriculum
                            </button>
                        </div>
                        <div id="curriculum-content"></div>
                    </div>
                </div>
                
                <!-- Chatbot FAQs Management Section -->
                <!-- Next Semester Enrollments Section -->
                <div id="next-semester" class="content-section" style="display: none;">
                    <h2 class="mb-4"><i class="fas fa-calendar-alt me-2"></i>Next Semester Enrollment Requests</h2>
                    
                    <?php
                    // Get all next semester enrollment requests
                    $next_sem_query = "SELECT nse.*, u.student_id, u.first_name, u.last_name, u.email,
                                       COUNT(nsss.id) as subject_count
                                       FROM next_semester_enrollments nse
                                       JOIN users u ON nse.user_id = u.id
                                       LEFT JOIN next_semester_subject_selections nsss ON nse.id = nsss.enrollment_request_id
                                       GROUP BY nse.id
                                       ORDER BY nse.created_at DESC";
                    $next_sem_stmt = $conn->prepare($next_sem_query);
                    $next_sem_stmt->execute();
                    $next_sem_requests = $next_sem_stmt->fetchAll(PDO::FETCH_ASSOC);
                    ?>
                    
                    <div class="card">
                        <div class="card-body">
                            <div class="table-responsive">
                                <table class="table table-hover">
                                    <thead class="table-dark">
                                        <tr>
                                            <th>Student ID</th>
                                            <th>Name</th>
                                            <th>Current Level</th>
                                            <th>Target Term</th>
                                            <th>Subjects</th>
                                            <th>Status</th>
                                            <th>Submitted</th>
                                            <th>Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (empty($next_sem_requests)): ?>
                                            <tr>
                                                <td colspan="8" class="text-center py-4">
                                                    <i class="fas fa-inbox fa-3x text-muted mb-3"></i>
                                                    <p class="text-muted">No enrollment requests yet.</p>
                                                </td>
                                            </tr>
                                        <?php else: ?>
                                            <?php foreach ($next_sem_requests as $request): ?>
                                                <tr>
                                                    <td><strong><?php echo htmlspecialchars($request['student_id']); ?></strong></td>
                                                    <td><?php echo htmlspecialchars($request['first_name'] . ' ' . $request['last_name']); ?></td>
                                                    <td><?php echo htmlspecialchars($request['current_year_level']); ?></td>
                                                    <td>
                                                        <?php echo htmlspecialchars($request['target_academic_year']); ?><br>
                                                        <small class="text-muted"><?php echo htmlspecialchars($request['target_semester']); ?></small>
                                                    </td>
                                                    <td>
                                                        <span class="badge bg-info"><?php echo $request['subject_count']; ?> subjects</span>
                                                    </td>
                                                    <td>
                                                        <?php
                                                        $status_colors = [
                                                            'pending' => 'warning',
                                                            'under_review' => 'info',
                                                            'approved' => 'success',
                                                            'rejected' => 'danger'
                                                        ];
                                                        $color = $status_colors[$request['request_status']] ?? 'secondary';
                                                        ?>
                                                        <span class="badge bg-<?php echo $color; ?>">
                                                            <?php echo strtoupper($request['request_status']); ?>
                                                        </span>
                                                    </td>
                                                    <td><?php echo date('M j, Y', strtotime($request['created_at'])); ?></td>
                                                    <td>
                                                        <?php if ($request['request_status'] == 'pending' || $request['request_status'] == 'under_review'): ?>
                                                            <button class="btn btn-primary btn-sm" 
                                                                    onclick="reviewNextSemesterEnrollment(<?php echo $request['id']; ?>, '<?php echo htmlspecialchars($request['first_name'] . ' ' . $request['last_name']); ?>')">
                                                                <i class="fas fa-clipboard-check"></i> Review
                                                            </button>
                                                        <?php else: ?>
                                                            <button class="btn btn-secondary btn-sm" disabled>
                                                                <?php echo $request['request_status'] == 'approved' ? 'Approved' : 'Rejected'; ?>
                                                            </button>
                                                        <?php endif; ?>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
                
                <div id="chatbot" class="content-section" style="display: none;">
                    <h2 class="mb-4"><i class="fas fa-robot me-2"></i>Chatbot FAQs Management</h2>
                    
                    <!-- Statistics Cards -->
                    <div class="row mb-4">
                        <div class="col-md-3">
                            <div class="card text-center bg-primary text-white">
                                <div class="card-body">
                                    <i class="fas fa-question-circle fa-2x mb-2"></i>
                                    <h3 id="totalFAQs">0</h3>
                                    <p class="mb-0">Total FAQs</p>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card text-center bg-success text-white">
                                <div class="card-body">
                                    <i class="fas fa-comments fa-2x mb-2"></i>
                                    <h3 id="totalInquiries">0</h3>
                                    <p class="mb-0">Student Inquiries</p>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card text-center bg-info text-white">
                                <div class="card-body">
                                    <i class="fas fa-eye fa-2x mb-2"></i>
                                    <h3 id="mostViewedCount">0</h3>
                                    <p class="mb-0">Most Viewed</p>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card text-center bg-warning text-white">
                                <div class="card-body">
                                    <i class="fas fa-layer-group fa-2x mb-2"></i>
                                    <h3 id="categoriesCount">0</h3>
                                    <p class="mb-0">Categories</p>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <!-- FAQs Management -->
                    <div class="card">
                        <div class="card-header d-flex justify-content-between align-items-center">
                            <h5 class="mb-0"><i class="fas fa-list me-2"></i>All FAQs</h5>
                            <button class="btn btn-primary" onclick="showAddFAQModal()">
                                <i class="fas fa-plus me-2"></i>Add New FAQ
                        </button>
                        </div>
                        <div class="card-body">
                            <div class="table-responsive">
                                <table class="table table-hover">
                                    <thead class="table-light">
                                        <tr>
                                            <th style="width: 25%;">Question</th>
                                            <th style="width: 30%;">Answer</th>
                                            <th style="width: 10%;">Category</th>
                                            <th style="width: 10%;">Keywords</th>
                                            <th style="width: 5%;" class="text-center">Views</th>
                                            <th style="width: 8%;" class="text-center">Status</th>
                                            <th style="width: 12%;" class="text-end">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody id="faqsTableBody">
                                        <tr>
                                            <td colspan="7" class="text-center">Loading FAQs...</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Recent Inquiries -->
                    <div class="card mt-4">
                        <div class="card-header">
                            <h5 class="mb-0"><i class="fas fa-history me-2"></i>Recent Student Inquiries</h5>
                        </div>
                        <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-hover">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Student</th>
                                            <th>Question</th>
                                            <th>Answer</th>
                                            <th>Date</th>
                                </tr>
                            </thead>
                                    <tbody id="inquiriesTableBody">
                                        <tr>
                                            <td colspan="4" class="text-center">Loading inquiries...</td>
                                    </tr>
                            </tbody>
                        </table>
                            </div>
                        </div>
                    </div>
                </div>
                
                <!-- Pending Students Section -->
                <div id="pending-students" class="content-section" style="display: none;">
                    <div class="d-flex justify-content-between align-items-center mb-4">
                        <h2>Pending Students</h2>
                        <span class="text-muted">Students awaiting enrollment approval</span>
                    </div>
                    
                    <div class="table-responsive">
                        <table class="table table-hover">
                            <thead class="table-dark">
                                <tr>
                                    <th>Student ID</th>
                                    <th>Name</th>
                                    <th>Email</th>
                                    <th>Phone</th>
                                    <th>Account Status</th>
                                    <th>Assigned Sections</th>
                                    <th>Registered</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php 
                                $has_pending = false;
                                foreach ($all_users as $student): 
                                    if ($student['role'] == 'student' && ($student['enrollment_status'] ?? 'pending') == 'pending'):
                                        $has_pending = true;
                                        $student_sections = $section_assignments[$student['id']] ?? [];
                                ?>
                                        <tr class="clickable-row" data-student-id="<?php echo $student['id']; ?>" style="cursor: pointer;">
                                            <td><strong><?php echo htmlspecialchars($student['student_id']); ?></strong></td>
                                            <td><?php echo htmlspecialchars($student['first_name'] . ' ' . $student['last_name']); ?></td>
                                            <td><?php echo htmlspecialchars($student['email']); ?></td>
                                            <td><?php echo htmlspecialchars($student['phone']); ?></td>
                                            <td>
                                                <span class="badge <?php echo $student['status'] == 'active' ? 'bg-success' : ($student['status'] == 'pending' ? 'bg-warning' : 'bg-secondary'); ?>">
                                                    <?php echo ucfirst($student['status']); ?>
                                                </span>
                                            </td>
                                            <td>
                                                <?php if (empty($student_sections)): ?>
                                                    <span class="text-muted small">No section assigned</span>
                                                <?php else: ?>
                                                    <?php foreach ($student_sections as $section_info): ?>
                                                        <div class="badge bg-primary mb-1" style="display: block; text-align: left;">
                                                            <strong><?php echo htmlspecialchars($section_info['section_name']); ?></strong><br>
                                                            <small><?php echo htmlspecialchars($section_info['year_level'] . ' - ' . $section_info['semester']); ?></small>
                                                        </div>
                                                    <?php endforeach; ?>
                                                <?php endif; ?>
                                            </td>
                                            <td><?php echo date('M j, Y', strtotime($student['created_at'])); ?></td>
                                            <td>
                                                <i class="fas fa-chevron-down expand-icon"></i>
                                            </td>
                                        </tr>
                                        <tr class="action-row" id="actions-<?php echo $student['id']; ?>" style="display: none;">
                                            <td colspan="8" class="bg-light">
                                                <div class="p-3">
                                                    <h6 class="mb-3">Actions for <?php echo htmlspecialchars($student['first_name'] . ' ' . $student['last_name']); ?></h6>
                                                    <div class="row">
                                                        <div class="col-md-6">
                                                            <button class="btn btn-success btn-action btn-sm mb-2 me-2" onclick="openScheduleModal(<?php echo $student['id']; ?>, '<?php echo htmlspecialchars($student['first_name'] . ' ' . $student['last_name']); ?>')">
                                                                <i class="fas fa-calendar-check"></i> Schedule Enrollment
                                                            </button>
                                                            
                                                            <button class="btn btn-primary btn-action btn-sm mb-2 me-2" onclick="openCompleteEnrollment(<?php echo $student['id']; ?>, '<?php echo htmlspecialchars($student['first_name'] . ' ' . $student['last_name']); ?>')">
                                                                <i class="fas fa-tasks"></i> Complete Enrollment
                                                            </button>
                                                        </div>
                                                        <div class="col-md-6">
                                                            <?php if ($student['status'] == 'pending'): ?>
                                                                <form method="POST" action="update_user.php" style="display: inline;">
                                                                    <input type="hidden" name="user_id" value="<?php echo $student['id']; ?>">
                                                                    <input type="hidden" name="status" value="active">
                                                                    <button type="submit" class="btn btn-success btn-action btn-sm mb-2 me-2">
                                                                        <i class="fas fa-check"></i> Approve
                                                                    </button>
                                                                </form>
                                                            <?php endif; ?>
                                                            
                                                            <?php if ($student['status'] == 'active'): ?>
                                                                <form method="POST" action="update_user.php" style="display: inline;">
                                                                    <input type="hidden" name="user_id" value="<?php echo $student['id']; ?>">
                                                                    <input type="hidden" name="status" value="inactive">
                                                                    <button type="submit" class="btn btn-warning btn-action btn-sm mb-2 me-2">
                                                                        <i class="fas fa-pause"></i> Suspend
                                                                    </button>
                                                                </form>
                                                            <?php endif; ?>
                                                            
                                                            <?php if ($student['status'] == 'inactive'): ?>
                                                                <form method="POST" action="update_user.php" style="display: inline;">
                                                                    <input type="hidden" name="user_id" value="<?php echo $student['id']; ?>">
                                                                    <input type="hidden" name="status" value="active">
                                                                    <button type="submit" class="btn btn-success btn-action btn-sm mb-2 me-2">
                                                                        <i class="fas fa-play"></i> Activate
                                                                    </button>
                                                                </form>
                                                            <?php endif; ?>
                                                            
                                                            <form method="POST" action="update_enrollment_status.php" style="display: inline;">
                                                                <input type="hidden" name="user_id" value="<?php echo $student['id']; ?>">
                                                                <select name="enrollment_status" class="form-select form-select-sm d-inline-block mb-2" style="width: auto;" onchange="this.form.submit()">
                                                                    <option value="pending" selected>Pending</option>
                                                                    <option value="enrolled">Enroll Student</option>
                                                                </select>
                                                            </form>
                                                        </div>
                                                    </div>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                                <?php if (!$has_pending): ?>
                                    <tr>
                                        <td colspan="8" class="text-center py-4">
                                            <i class="fas fa-check-circle fa-3x text-success mb-3"></i>
                                            <p class="text-muted">No pending students. All students are either enrolled or inactive.</p>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                
                <!-- Enrolled Students Section -->
                <div id="enrolled-students" class="content-section" style="display: none;">
                    <div class="d-flex justify-content-between align-items-center mb-4">
                        <h2>Enrolled Students</h2>
                        <span class="text-muted">Students officially enrolled in the institution</span>
                    </div>
                    
                    <div class="table-responsive">
                        <table class="table table-hover">
                            <thead class="table-dark">
                                <tr>
                                    <th>Student ID</th>
                                    <th>Name</th>
                                    <th>Email</th>
                                    <th>Course/Program</th>
                                    <th>Year Level</th>
                                    <th>Student Type</th>
                                    <th>Academic Year</th>
                                    <th>Semester</th>
                                    <th>Assigned Sections</th>
                                    <th>Enrolled Date</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($all_enrolled_students)): ?>
                                    <tr>
                                        <td colspan="11" class="text-center py-4">
                                            <i class="fas fa-user-graduate fa-3x text-muted mb-3"></i>
                                            <p class="text-muted">No enrolled students yet. Go to Pending Students to enroll students.</p>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                <?php foreach ($all_enrolled_students as $enrolled): ?>
                                    <tr>
                                        <td><strong><?php echo htmlspecialchars($enrolled['student_id']); ?></strong></td>
                                        <td><?php echo htmlspecialchars($enrolled['first_name'] . ' ' . $enrolled['last_name']); ?></td>
                                        <td><?php echo htmlspecialchars($enrolled['email']); ?></td>
                                        <td><?php 
                                            // Display course from enrolled_students, fallback to sections if not set
                                            if (!empty($enrolled['course'])) {
                                                echo htmlspecialchars($enrolled['course']);
                                            } elseif (!empty($enrolled['program_codes'])) {
                                                echo htmlspecialchars($enrolled['program_codes']);
                                            } else {
                                                echo '-';
                                            }
                                        ?></td>
                                        <td><?php 
                                            // Display year level from enrolled_students table (primary source of truth)
                                            echo htmlspecialchars($enrolled['year_level'] ?? '1st Year');
                                        ?></td>
                                        <td>
                                            <span class="badge <?php echo ($enrolled['student_type'] ?? 'Regular') == 'Regular' ? 'bg-success' : 'bg-warning'; ?>">
                                                <?php echo htmlspecialchars($enrolled['student_type'] ?? 'Regular'); ?>
                                            </span>
                                        </td>
                                        <td><?php 
                                            // Display academic year from enrolled_students table (primary source of truth)
                                            echo htmlspecialchars($enrolled['academic_year'] ?? 'AY 2024-2025');
                                        ?></td>
                                        <td><?php 
                                            // Display semester from enrolled_students table (primary source of truth)
                                            echo htmlspecialchars($enrolled['semester'] ?? 'First Semester');
                                        ?></td>
                                        <td><?php 
                                            // Display assigned sections
                                            if (!empty($enrolled['assigned_sections'])) {
                                                echo '<span class="badge bg-primary">' . htmlspecialchars($enrolled['assigned_sections']) . '</span>';
                                            } else {
                                                echo '<span class="text-muted">No sections assigned</span>';
                                            }
                                        ?></td>
                                        <td><?php echo date('M j, Y', strtotime($enrolled['enrolled_date'])); ?></td>
                                        <td>
                                            <button class="btn btn-primary btn-action btn-sm" onclick="editEnrolledStudent(<?php echo $enrolled['user_id']; ?>, '<?php echo htmlspecialchars($enrolled['first_name'] . ' ' . $enrolled['last_name']); ?>')">
                                                <i class="fas fa-edit"></i> Edit
                                            </button>
                                            
                                            <form method="POST" action="update_enrollment_status.php" style="display: inline;">
                                                <input type="hidden" name="user_id" value="<?php echo $enrolled['user_id']; ?>">
                                                <input type="hidden" name="enrollment_status" value="pending">
                                                <button type="submit" class="btn btn-warning btn-action btn-sm" onclick="return confirm('Are you sure you want to revert this student to pending status?')">
                                                    <i class="fas fa-undo"></i> Revert
                                                </button>
                                            </form>
                                            
                                            <button class="btn btn-info btn-action btn-sm" onclick="viewStudentDocuments(<?php echo $enrolled['user_id']; ?>, '<?php echo htmlspecialchars($enrolled['first_name'] . ' ' . $enrolled['last_name']); ?>')">
                                                <i class="fas fa-file-alt"></i> Docs
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Enrollment Verification Modal -->
    <div class="modal fade" id="enrollmentVerificationModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title"><i class="fas fa-clipboard-check me-2"></i>Enrollment Verification Checklist</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="verify_and_enroll_student.php" id="enrollmentVerificationForm">
                    <div class="modal-body">
                        <input type="hidden" name="user_id" id="verify_user_id">
                        <div class="mb-3">
                            <h6>Student: <span id="verify_student_name" class="text-primary"></span></h6>
                            <div class="progress mb-2" style="height: 8px;">
                                <div class="progress-bar" id="verification_progress_bar" role="progressbar" style="width: 0%"></div>
                            </div>
                            <small class="text-muted" id="progress_text">0 of 8 steps completed</small>
                        </div>
                        
                        <div class="alert alert-info">
                            <i class="fas fa-info-circle me-2"></i>
                            <strong>Before enrolling this student, please verify all enrollment procedures have been completed:</strong>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6">
                                <h6 class="mb-3">Enrollment Procedures Verification</h6>
                                
                                <div class="form-check mb-3">
                                    <input class="form-check-input" type="checkbox" name="pre_registration_completed" id="pre_registration_completed" required>
                                    <label class="form-check-label" for="pre_registration_completed">
                                        <strong>1. Online Pre-Registration Form</strong>
                                        <br><small class="text-muted">Student has completed the online registration form</small>
                                    </label>
                                </div>
                                
                                <div class="form-check mb-3">
                                    <input class="form-check-input" type="checkbox" name="admissions_visit_completed" id="admissions_visit_completed" required>
                                    <label class="form-check-label" for="admissions_visit_completed">
                                        <strong>2. Admissions Office Visit</strong>
                                        <br><small class="text-muted">Student visited on scheduled enrollment date</small>
                                    </label>
                                </div>
                                
                                <div class="form-check mb-3">
                                    <input class="form-check-input" type="checkbox" name="interview_completed" id="interview_completed" required>
                                    <label class="form-check-label" for="interview_completed">
                                        <strong>3. Interview and Assessment</strong>
                                        <br><small class="text-muted">Student completed interview and assessment process</small>
                                    </label>
                                </div>
                            </div>
                            
                            <div class="col-md-6">
                                <h6 class="mb-3">Documentary Requirements Verification</h6>
                                
                                <div class="form-check mb-3">
                                    <input class="form-check-input" type="checkbox" name="academic_requirements_verified" id="academic_requirements_verified" required>
                                    <label class="form-check-label" for="academic_requirements_verified">
                                        <strong>✓ Academic Requirements</strong>
                                        <br><small class="text-muted">All academic documents verified and accepted</small>
                                    </label>
                                </div>
                                
                                <div class="form-check mb-3">
                                    <input class="form-check-input" type="checkbox" name="library_requirement_verified" id="library_requirement_verified" required>
                                    <label class="form-check-label" for="library_requirement_verified">
                                        <strong>✓ Library Requirement</strong>
                                        <br><small class="text-muted">Library requirements completed</small>
                                    </label>
                                </div>
                                
                                <div class="form-check mb-3">
                                    <input class="form-check-input" type="checkbox" name="medical_assessment_verified" id="medical_assessment_verified" required>
                                    <label class="form-check-label" for="medical_assessment_verified">
                                        <strong>✓ Medical Assessment</strong>
                                        <br><small class="text-muted">Medical assessment completed and cleared</small>
                                    </label>
                                </div>
                                
                                <div class="form-check mb-3">
                                    <input class="form-check-input" type="checkbox" name="section_assigned" id="section_assigned" required>
                                    <label class="form-check-label" for="section_assigned">
                                        <strong>5. Section Assignment</strong>
                                        <br><small class="text-muted">Student has been assigned to appropriate sections</small>
                                    </label>
                                </div>
                                
                                <div class="form-check mb-3">
                                    <input class="form-check-input" type="checkbox" name="cor_ready" id="cor_ready" required>
                                    <label class="form-check-label" for="cor_ready">
                                        <strong>6. Certificate of Registration (COR)</strong>
                                        <br><small class="text-muted">COR is ready for student to claim</small>
                                    </label>
                                </div>
                            </div>
                        </div>
                        
                            <div class="alert alert-warning">
                                <i class="fas fa-exclamation-triangle me-2"></i>
                                <strong>Important:</strong> All checkboxes must be completed before the student can be enrolled. This ensures all enrollment procedures have been properly verified.
                            </div>
                            
                            <div class="alert alert-info" id="sectionAssignmentAlert" style="display: none;">
                                <i class="fas fa-info-circle me-2"></i>
                                <strong>Section Assignment Required:</strong> This student must have active section assignments before enrollment. Use the "Assign Section" button to assign sections first.
                            </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-success" id="enrollButton" disabled>
                            <i class="fas fa-graduation-cap me-1"></i>Enroll Student
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <!-- Complete Enrollment Modal (Combined: Documents, Assign Section, Verify & Enroll) -->
    <div class="modal fade" id="completeEnrollmentModal" tabindex="-1">
        <div class="modal-dialog modal-xl">
            <div class="modal-content">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title"><i class="fas fa-tasks me-2"></i>Complete Enrollment: <span id="complete_student_name"></span></h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="complete_user_id">
                    
                    <!-- Tab Navigation -->
                    <ul class="nav nav-tabs mb-3" id="enrollmentTabs" role="tablist" style="border-bottom: 2px solid #dee2e6;">
                        <li class="nav-item" role="presentation">
                            <button class="nav-link active" id="documents-tab" data-bs-toggle="tab" data-bs-target="#documents-pane" type="button" role="tab" aria-controls="documents-pane" aria-selected="true" style="color: #495057; background-color: transparent; border: none; border-bottom: 2px solid transparent;">
                                <i class="fas fa-file-alt me-1"></i>Documents
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="section-tab" data-bs-toggle="tab" data-bs-target="#section-pane" type="button" role="tab" aria-controls="section-pane" aria-selected="false" style="color: #495057; background-color: transparent; border: none; border-bottom: 2px solid transparent;">
                                <i class="fas fa-users me-1"></i>Assign Section
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="verify-tab" data-bs-toggle="tab" data-bs-target="#verify-pane" type="button" role="tab" aria-controls="verify-pane" aria-selected="false" style="color: #495057; background-color: transparent; border: none; border-bottom: 2px solid transparent;">
                                <i class="fas fa-graduation-cap me-1"></i>Verify & Enroll
                            </button>
                        </li>
                    </ul>
                    
                    <script>
                        // Refresh section assignment checkbox when Verify & Enroll tab is shown
                        document.addEventListener('DOMContentLoaded', function() {
                            const verifyTab = document.getElementById('verify-tab');
                            if (verifyTab) {
                                verifyTab.addEventListener('shown.bs.tab', function() {
                                    const userId = document.getElementById('complete_user_id')?.value;
                                    if (userId) {
                                        console.log('Verify tab shown, refreshing section assignment status...');
                                        loadCompleteVerificationProgress(userId);
                                    }
                                });
                            }
                        });
                    </script>
                    
                    <style>
                        #enrollmentTabs .nav-link {
                            color: #495057 !important;
                            cursor: pointer;
                            padding: 0.5rem 1rem;
                            margin-bottom: -2px;
                        }
                        #enrollmentTabs .nav-link:hover {
                            color: #0d6efd !important;
                            border-bottom-color: #0d6efd !important;
                        }
                        #enrollmentTabs .nav-link.active {
                            color: #0d6efd !important;
                            background-color: transparent !important;
                            border-bottom: 2px solid #0d6efd !important;
                            font-weight: 500;
                        }
                    </style>
                    
                    <!-- Tab Content -->
                    <div class="tab-content" id="enrollmentTabContent">
                        <!-- Documents Tab -->
                        <div class="tab-pane fade show active" id="documents-pane" role="tabpanel">
                            <div id="complete_documents_content">
                                <div class="text-center py-4">
                                    <div class="spinner-border text-primary" role="status">
                                        <span class="visually-hidden">Loading...</span>
                                    </div>
                                    <p class="mt-2">Loading documents...</p>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Assign Section Tab -->
                        <div class="tab-pane fade" id="section-pane" role="tabpanel">
                            <div id="complete_section_content">
                                <div class="text-center py-4">
                                    <div class="spinner-border text-primary" role="status">
                                        <span class="visually-hidden">Loading...</span>
                                    </div>
                                    <p class="mt-2">Loading sections...</p>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Verify & Enroll Tab -->
                        <div class="tab-pane fade" id="verify-pane" role="tabpanel">
                            <form method="POST" action="verify_and_enroll_student.php" id="completeEnrollmentForm">
                                <input type="hidden" name="user_id" id="complete_verify_user_id">
                                <div class="mb-3">
                                    <div class="progress mb-2" style="height: 8px;">
                                        <div class="progress-bar" id="complete_verification_progress_bar" role="progressbar" style="width: 0%"></div>
                                    </div>
                                    <small class="text-muted" id="complete_progress_text">0 of 8 steps completed</small>
                                </div>
                                
                                <div class="alert alert-info">
                                    <i class="fas fa-info-circle me-2"></i>
                                    <strong>Before enrolling this student, please verify all enrollment procedures have been completed:</strong>
                                </div>
                                
                                <div class="row">
                                    <div class="col-md-6">
                                        <h6 class="mb-3">Enrollment Procedures Verification</h6>
                                        
                                        <div class="form-check mb-3">
                                            <input class="form-check-input" type="checkbox" name="pre_registration_completed" id="complete_pre_registration_completed" required>
                                            <label class="form-check-label" for="complete_pre_registration_completed">
                                                <strong>1. Online Pre-Registration Form</strong>
                                                <br><small class="text-muted">Student has completed the online registration form</small>
                                            </label>
                                        </div>
                                        
                                        <div class="form-check mb-3">
                                            <input class="form-check-input" type="checkbox" name="admissions_visit_completed" id="complete_admissions_visit_completed" required>
                                            <label class="form-check-label" for="complete_admissions_visit_completed">
                                                <strong>2. Admissions Office Visit</strong>
                                                <br><small class="text-muted">Student visited on scheduled enrollment date</small>
                                            </label>
                                        </div>
                                        
                                        <div class="form-check mb-3">
                                            <input class="form-check-input" type="checkbox" name="interview_completed" id="complete_interview_completed" required>
                                            <label class="form-check-label" for="complete_interview_completed">
                                                <strong>3. Interview and Assessment</strong>
                                                <br><small class="text-muted">Student completed interview and assessment process</small>
                                            </label>
                                        </div>
                                    </div>
                                    
                                    <div class="col-md-6">
                                        <h6 class="mb-3">Documentary Requirements Verification</h6>
                                        
                                        <div class="form-check mb-3">
                                            <input class="form-check-input" type="checkbox" name="academic_requirements_verified" id="complete_academic_requirements_verified" required>
                                            <label class="form-check-label" for="complete_academic_requirements_verified">
                                                <strong>✓ Academic Requirements</strong>
                                                <br><small class="text-muted">All academic documents verified and accepted</small>
                                            </label>
                                        </div>
                                        
                                        <div class="form-check mb-3">
                                            <input class="form-check-input" type="checkbox" name="library_requirement_verified" id="complete_library_requirement_verified" required>
                                            <label class="form-check-label" for="complete_library_requirement_verified">
                                                <strong>✓ Library Requirement</strong>
                                                <br><small class="text-muted">Library requirements completed</small>
                                            </label>
                                        </div>
                                        
                                        <div class="form-check mb-3">
                                            <input class="form-check-input" type="checkbox" name="medical_assessment_verified" id="complete_medical_assessment_verified" required>
                                            <label class="form-check-label" for="complete_medical_assessment_verified">
                                                <strong>✓ Medical Assessment</strong>
                                                <br><small class="text-muted">Medical assessment completed and cleared</small>
                                            </label>
                                        </div>
                                        
                                        <div class="form-check mb-3">
                                            <input class="form-check-input" type="checkbox" name="section_assigned" id="complete_section_assigned" required disabled>
                                            <label class="form-check-label" for="complete_section_assigned">
                                                <strong>5. Section Assignment</strong>
                                                <br><small class="text-muted">Student has been assigned to appropriate sections (automatically checked when sections are assigned)</small>
                                            </label>
                                        </div>
                                        
                                        <div class="form-check mb-3">
                                            <input class="form-check-input" type="checkbox" name="cor_ready" id="complete_cor_ready" required>
                                            <label class="form-check-label" for="complete_cor_ready">
                                                <strong>6. Certificate of Registration (COR)</strong>
                                                <br><small class="text-muted">COR is ready for student to claim</small>
                                            </label>
                                        </div>
                                    </div>
                                </div>
                                
                                <div class="alert alert-warning">
                                    <i class="fas fa-exclamation-triangle me-2"></i>
                                    <strong>Important:</strong> All checkboxes must be completed before the student can be enrolled.
                                </div>
                                
                                <div class="alert alert-info" id="complete_sectionAssignmentAlert" style="display: none;">
                                    <i class="fas fa-info-circle me-2"></i>
                                    <strong>Section Assignment Required:</strong> This student must have active section assignments before enrollment.
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="button" class="btn btn-success" id="completeEnrollButton" style="display: none;" onclick="submitCompleteEnrollment()">
                        <i class="fas fa-graduation-cap me-1"></i>Enroll Student
                    </button>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Schedule Enrollment Modal -->
    <div class="modal fade" id="scheduleEnrollmentModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Schedule Enrollment Date</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="update_enrollment_date.php" id="scheduleEnrollmentForm">
                    <div class="modal-body">
                        <input type="hidden" name="user_id" id="schedule_user_id">
                        <div class="mb-3">
                            <label class="form-label">Student</label>
                            <input type="text" class="form-control" id="schedule_student_name" readonly>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Enrollment Date</label>
                            <input type="date" class="form-control" name="enrollment_date" id="schedule_enrollment_date" required>
                        </div>
                        <div class="alert alert-info">
                            <i class="fas fa-info-circle me-1"></i> The student will see this date on their dashboard with procedures.
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-save me-1"></i>Save Date
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Edit Documents Modal -->
    <div class="modal fade" id="editDocumentsModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Edit Document Checklist</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="update_documents.php" id="documentForm">
                    <div class="modal-body">
                        <input type="hidden" name="user_id" id="edit_user_id">
                        <h6 id="student_name" class="mb-3"></h6>
                        
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="birth_certificate" id="birth_certificate" value="1">
                            <label class="form-check-label" for="birth_certificate">Birth Certificate</label>
                        </div>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="report_card" id="report_card" value="1">
                            <label class="form-check-label" for="report_card">Report Card (Form 138)</label>
                        </div>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="good_moral" id="good_moral" value="1">
                            <label class="form-check-label" for="good_moral">Good Moral Certificate</label>
                        </div>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="id_photo" id="id_photo" value="1">
                            <label class="form-check-label" for="id_photo">ID Photo (2x2)</label>
                        </div>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="certificate_of_enrollment" id="certificate_of_enrollment" value="1">
                            <label class="form-check-label" for="certificate_of_enrollment">Certificate of Enrollment</label>
                        </div>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="medical_certificate" id="medical_certificate" value="1">
                            <label class="form-check-label" for="medical_certificate">Medical Certificate</label>
                        </div>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="transcript_of_records" id="transcript_of_records" value="1">
                            <label class="form-check-label" for="transcript_of_records">Transcript of Records</label>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Save Changes</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <!-- Add Section Modal -->
    <div class="modal fade" id="addSectionModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Add New Section</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="add_section.php">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="section_program_id" class="form-label">Program *</label>
                            <select class="form-select" name="program_id" id="section_program_id" required>
                                <option value="">Select Program</option>
                                <?php foreach ($all_programs as $prog): ?>
                                    <option value="<?php echo $prog['id']; ?>"><?php echo htmlspecialchars($prog['program_code'] . ' - ' . $prog['program_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="section_year_level" class="form-label">Year Level *</label>
                                <select class="form-select" name="year_level" id="section_year_level" required>
                                    <option value="1st Year">1st Year</option>
                                    <option value="2nd Year">2nd Year</option>
                                    <option value="3rd Year">3rd Year</option>
                                    <option value="4th Year">4th Year</option>
                                    <option value="5th Year">5th Year</option>
                                </select>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="section_semester" class="form-label">Semester *</label>
                                <select class="form-select" name="semester" id="section_semester" required>
                                    <option value="First Semester">First Semester</option>
                                    <option value="Second Semester">Second Semester</option>
                                    <option value="Summer">Summer</option>
                                </select>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label for="section_name" class="form-label">Section Name *</label>
                            <input type="text" class="form-control" name="section_name" id="section_name" required placeholder="e.g., BSE 1A - Morning">
                        </div>
                        
                        <div class="mb-3">
                            <label for="section_type" class="form-label">Section Type *</label>
                            <select class="form-select" name="section_type" id="section_type" required>
                                <option value="Morning">Morning Section</option>
                                <option value="Afternoon">Afternoon Section</option>
                                <option value="Evening">Evening Section</option>
                            </select>
                        </div>
                        
                        <div class="mb-3">
                            <label for="section_max_capacity" class="form-label">Max Capacity *</label>
                            <input type="number" class="form-control" name="max_capacity" id="section_max_capacity" value="50" min="1" max="100" required>
                        </div>
                        
                        <div class="mb-3">
                            <label for="section_academic_year" class="form-label">Academic Year *</label>
                            <input type="text" class="form-control" name="academic_year" id="section_academic_year" value="AY 2024-2025" required>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Add Section</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <!-- Edit Section Modal -->
    <div class="modal fade" id="editSectionModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Edit Section</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="update_section.php">
                    <div class="modal-body">
                        <input type="hidden" name="section_id" id="edit_section_id">
                        
                        <div class="mb-3">
                            <label for="edit_section_name" class="form-label">Section Name *</label>
                            <input type="text" class="form-control" name="section_name" id="edit_section_name" required>
                        </div>
                        
                        <div class="mb-3">
                            <label for="edit_max_capacity" class="form-label">Max Capacity *</label>
                            <input type="number" class="form-control" name="max_capacity" id="edit_max_capacity" min="1" max="100" required>
                        </div>
                        
                        <div class="mb-3">
                            <label for="edit_status" class="form-label">Status</label>
                            <select class="form-select" name="status" id="edit_status">
                                <option value="active">Active</option>
                                <option value="inactive">Inactive</option>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Save Changes</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <!-- Edit Schedule Details Modal -->
    <div class="modal fade" id="editScheduleDetailsModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title">Edit Schedule Details</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <form id="editScheduleDetailsForm">
                    <div class="modal-body">
                        <input type="hidden" id="edit_schedule_section_id">
                        <input type="hidden" id="edit_schedule_curriculum_id">
                        <input type="hidden" id="edit_schedule_id">
                        
                        <div class="alert alert-info">
                            <strong>Course:</strong> <span id="edit_course_code"></span>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">Schedule Days</label>
                            <div class="row">
                                <div class="col-md-auto">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" id="edit_schedule_monday">
                                        <label class="form-check-label" for="edit_schedule_monday">Monday</label>
                                    </div>
                                </div>
                                <div class="col-md-auto">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" id="edit_schedule_tuesday">
                                        <label class="form-check-label" for="edit_schedule_tuesday">Tuesday</label>
                                    </div>
                                </div>
                                <div class="col-md-auto">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" id="edit_schedule_wednesday">
                                        <label class="form-check-label" for="edit_schedule_wednesday">Wednesday</label>
                                    </div>
                                </div>
                                <div class="col-md-auto">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" id="edit_schedule_thursday">
                                        <label class="form-check-label" for="edit_schedule_thursday">Thursday</label>
                                    </div>
                                </div>
                                <div class="col-md-auto">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" id="edit_schedule_friday">
                                        <label class="form-check-label" for="edit_schedule_friday">Friday</label>
                                    </div>
                                </div>
                                <div class="col-md-auto">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" id="edit_schedule_saturday">
                                        <label class="form-check-label" for="edit_schedule_saturday">Saturday</label>
                                    </div>
                                </div>
                                <div class="col-md-auto">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" id="edit_schedule_sunday">
                                        <label class="form-check-label" for="edit_schedule_sunday">Sunday</label>
                                    </div>
                                </div>
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="edit_time_start" class="form-label">Time Start</label>
                                <input type="time" class="form-control" id="edit_time_start">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="edit_time_end" class="form-label">Time End</label>
                                <input type="time" class="form-control" id="edit_time_end">
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label for="edit_room" class="form-label">Room</label>
                            <input type="text" class="form-control" id="edit_room" placeholder="e.g., Room 101">
                        </div>
                        
                        <div class="mb-3">
                            <label for="edit_professor_initial" class="form-label">Professor's Initial</label>
                            <input type="text" class="form-control" id="edit_professor_initial" placeholder="e.g., JAB">
                        </div>
                        
                        <div class="mb-3">
                            <label for="edit_professor_name" class="form-label">Professor's Full Name</label>
                            <input type="text" class="form-control" id="edit_professor_name" placeholder="e.g., Dr. John A. Brown">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-success">
                            <i class="fas fa-save me-1"></i>Save Schedule Details
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <!-- Manage Schedule Modal -->
    <div class="modal fade" id="manageScheduleModal" tabindex="-1">
        <div class="modal-dialog modal-xl">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="schedule_modal_title">Manage Section Schedule</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <h6 id="schedule_section_info"></h6>
                        <p class="text-muted small">
                            <i class="fas fa-info-circle me-1"></i>
                            Courses are automatically loaded from the curriculum. Click "Edit" to set schedule details (days, time, room, professor).
                        </p>
                    </div>
                    
                    <!-- Schedule Table -->
                    <div id="schedule-table-container">
                        <div class="table-responsive">
                            <table class="table table-bordered table-hover" id="schedule-table">
                                <thead class="table-dark">
                                    <tr>
                                        <th>Code</th>
                                        <th>Subject Title</th>
                                        <th>Units/Hrs.</th>
                                        <th>M</th>
                                        <th>T</th>
                                        <th>W</th>
                                        <th>Th</th>
                                        <th>F</th>
                                        <th>Sat</th>
                                        <th>Sun</th>
                                        <th>Time</th>
                                        <th>Rm</th>
                                        <th>Professor</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody id="schedule-table-body">
                                    <tr>
                                        <td colspan="14" class="text-center">Loading schedule...</td>
                                    </tr>
                                </tbody>
                                <tfoot class="table-secondary">
                                    <tr>
                                        <td colspan="2" class="text-end"><strong>TOTAL UNITS/HRS.</strong></td>
                                        <td id="total-units"><strong>0</strong></td>
                                        <td colspan="11"></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    
    
    <!-- Add/Edit FAQ Modal -->
    <div class="modal fade" id="faqModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title" id="faqModalTitle">Add New FAQ</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <form id="faqForm">
                    <div class="modal-body">
                        <input type="hidden" id="faq_id" name="id">
                        
                        <div class="mb-3">
                            <label for="faq_question" class="form-label">Question *</label>
                            <input type="text" class="form-control" id="faq_question" name="question" required maxlength="500">
                        </div>
                        
                        <div class="mb-3">
                            <label for="faq_answer" class="form-label">Answer *</label>
                            <textarea class="form-control" id="faq_answer" name="answer" required rows="5"></textarea>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="faq_category" class="form-label">Category</label>
                                <select class="form-select" id="faq_category" name="category">
                                    <option value="General">General</option>
                                    <option value="Enrollment">Enrollment</option>
                                    <option value="Requirements">Requirements</option>
                                    <option value="Schedule">Schedule</option>
                                    <option value="Sections">Sections</option>
                                    <option value="Account">Account</option>
                                    <option value="Documents">Documents</option>
                                </select>
                            </div>
                            
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Status</label>
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="faq_is_active" name="is_active" checked>
                                    <label class="form-check-label" for="faq_is_active">Active</label>
                                </div>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label for="faq_keywords" class="form-label">Keywords</label>
                            <input type="text" class="form-control" id="faq_keywords" name="keywords" 
                                   placeholder="Enter comma-separated keywords (e.g., enroll, enrollment, register)">
                            <small class="text-muted">Keywords help students find this FAQ when searching</small>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Save FAQ</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <!-- Add Curriculum Course Modal -->
    <div class="modal fade" id="addCurriculumModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Add Course to Curriculum</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="add_curriculum_course.php">
                    <div class="modal-body">
                        <input type="hidden" name="program_id" id="add_program_id">
                        
                        <div class="mb-3">
                            <label for="add_course_code" class="form-label">Course Code *</label>
                            <input type="text" class="form-control" name="course_code" id="add_course_code" required placeholder="e.g., BSE-C101">
                        </div>
                        
                        <div class="mb-3">
                            <label for="add_course_name" class="form-label">Course Name *</label>
                            <input type="text" class="form-control" name="course_name" id="add_course_name" required placeholder="e.g., Entrepreneurship Behavior">
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="add_units" class="form-label">Units *</label>
                                <input type="number" class="form-control" name="units" id="add_units" value="3" min="1" max="10" required>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Required Course?</label>
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="is_required" id="add_is_required" value="1" checked>
                                    <label class="form-check-label" for="add_is_required">This course is required</label>
                                </div>
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="add_year_level" class="form-label">Year Level *</label>
                                <select class="form-select" name="year_level" id="add_year_level" required>
                                    <option value="1st Year">1st Year</option>
                                    <option value="2nd Year">2nd Year</option>
                                    <option value="3rd Year">3rd Year</option>
                                    <option value="4th Year">4th Year</option>
                                    <option value="5th Year">5th Year</option>
                                </select>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="add_semester" class="form-label">Semester *</label>
                                <select class="form-select" name="semester" id="add_semester" required>
                                    <option value="First Semester">First Semester</option>
                                    <option value="Second Semester">Second Semester</option>
                                    <option value="Summer">Summer</option>
                                </select>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label for="add_pre_requisites" class="form-label">Pre-requisites</label>
                            <input type="text" class="form-control" name="pre_requisites" id="add_pre_requisites" placeholder="e.g., BSE-C100, GE-100">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Add Course</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <!-- Edit Enrolled Student Modal -->
    <div class="modal fade" id="editEnrolledStudentModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Edit Enrolled Student - Manage Sections</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                    <div class="modal-body">
                    <input type="hidden" id="enrolled_user_id">
                        <h6 id="enrolled_student_name" class="mb-3"></h6>
                        
                    <!-- Current Sections -->
                    <div class="mb-4">
                        <h6 class="text-primary"><i class="fas fa-users me-2"></i>Current Section Assignments</h6>
                        <div id="edit_current_sections_list" class="mb-3">
                            <p class="text-muted">Loading...</p>
                        </div>
                        </div>
                        
                    <hr>
                    
                    <!-- Section Details Display -->
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <div class="card bg-light">
                                <div class="card-body">
                                    <h6 class="card-title"><i class="fas fa-graduation-cap me-2"></i>Current Details</h6>
                                    <p class="mb-1"><strong>Course/Program:</strong> <span id="display_course">-</span></p>
                                    <p class="mb-1"><strong>Year Level:</strong> <span id="display_year_level">-</span></p>
                                    <p class="mb-1"><strong>Semester:</strong> <span id="display_semester">-</span></p>
                                    <p class="mb-0"><strong>Academic Year:</strong> <span id="display_academic_year">-</span></p>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="card">
                                <div class="card-body">
                                    <h6 class="card-title">Student Type</h6>
                                    <form method="POST" action="update_enrolled_student.php" id="studentTypeForm">
                                        <input type="hidden" name="user_id" id="student_type_user_id">
                                        <select class="form-select" name="student_type" id="student_type">
                                            <option value="Regular">Regular Student</option>
                                            <option value="Irregular">Irregular Student</option>
                                        </select>
                                        <button type="submit" class="btn btn-sm btn-primary mt-2">
                                            <i class="fas fa-save"></i> Update Type
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <hr>
                    
                    <!-- Change/Add Section -->
                        <div class="mb-3">
                        <h6 class="text-success"><i class="fas fa-exchange-alt me-2"></i>Change or Add Section</h6>
                        <p class="text-muted small">Select criteria to find and assign a different section</p>
                        
                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label for="edit_filter_program" class="form-label small">Program:</label>
                                <select class="form-select form-select-sm" id="edit_filter_program" onchange="filterEditSections()">
                                    <option value="">Select Program</option>
                                    <?php foreach ($all_programs as $program): ?>
                                        <option value="<?php echo $program['id']; ?>"><?php echo htmlspecialchars($program['program_code'] . ' - ' . $program['program_name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label for="edit_filter_year" class="form-label small">Year Level:</label>
                                <select class="form-select form-select-sm" id="edit_filter_year" onchange="filterEditSections()">
                                    <option value="">Select Year Level</option>
                                <option value="1st Year">1st Year</option>
                                <option value="2nd Year">2nd Year</option>
                                <option value="3rd Year">3rd Year</option>
                                <option value="4th Year">4th Year</option>
                                <option value="5th Year">5th Year</option>
                            </select>
                            </div>
                        </div>
                        
                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label for="edit_filter_semester" class="form-label small">Semester:</label>
                                <select class="form-select form-select-sm" id="edit_filter_semester" onchange="filterEditSections()">
                                    <option value="">Select Semester</option>
                                    <option value="First Semester">First Semester</option>
                                    <option value="Second Semester">Second Semester</option>
                                    <option value="Summer">Summer</option>
                            </select>
                            </div>
                            <div class="col-md-6">
                                <label for="edit_filter_type" class="form-label small">Section Type:</label>
                                <select class="form-select form-select-sm" id="edit_filter_type" onchange="filterEditSections()">
                                    <option value="">Any Type</option>
                                    <option value="Morning">Morning</option>
                                    <option value="Afternoon">Afternoon</option>
                                    <option value="Evening">Evening</option>
                                </select>
                            </div>
                        </div>
                        
                        <!-- Available Sections List -->
                        <div id="edit_sections_container" style="display: none;">
                            <label class="form-label small">Available Sections:</label>
                            <div id="edit_sections_list" style="max-height: 300px; overflow-y: auto; border: 1px solid #dee2e6; border-radius: 4px; padding: 10px;">
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
                        </div>
                        
    <!-- View Section Students Modal -->
    <div class="modal fade" id="viewSectionStudentsModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title" id="section_students_title">Section Students</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div id="section_info" class="mb-3"></div>
                    
                    <div class="table-responsive" id="section_students_table_container">
                        <table class="table table-hover">
                            <thead class="table-dark">
                                <tr>
                                    <th>#</th>
                                    <th>Student ID</th>
                                    <th>Name</th>
                                    <th>Email</th>
                                    <th>Enrolled Date</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody id="section_students_list">
                                <tr>
                                    <td colspan="6" class="text-center">
                                        <div class="spinner-border text-primary" role="status">
                                            <span class="visually-hidden">Loading...</span>
                                        </div>
                                        <p class="mt-2">Loading students...</p>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    
                    <div id="no_students_message" style="display: none;" class="text-center py-4">
                        <i class="fas fa-users fa-3x text-muted mb-3"></i>
                        <p class="text-muted">No students enrolled in this section yet.</p>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Assign Section Modal -->
    <div class="modal fade" id="assignSectionModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Assign Section to Student</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="assign_student_id">
                    <h6 id="assign_student_name" class="mb-3 text-primary"></h6>
                    
                    <!-- Current Sections -->
                    <div id="current_sections_container" class="mb-4" style="display: none;">
                        <h6 class="text-success"><i class="fas fa-check-circle me-2"></i>Currently Assigned Sections:</h6>
                        <div id="current_sections_list" class="mb-3"></div>
                    </div>
                    
                    <!-- Section Selection -->
                        <div class="mb-3">
                        <label class="form-label"><strong>Select Section to Assign:</strong></label>
                        
                        <!-- Filters Card -->
                        <div class="card mb-3">
                            <div class="card-header bg-light">
                                <h6 class="mb-0"><i class="fas fa-filter me-2"></i>Filter Sections</h6>
                            </div>
                            <div class="card-body">
                                <!-- First Row of Filters -->
                                <div class="row mb-3">
                                    <div class="col-md-3">
                                        <label class="form-label small">Program:</label>
                                        <select class="form-select form-select-sm" id="assign_filter_program" onchange="filterAssignSections()">
                                            <option value="">All Programs</option>
                                            <?php foreach ($all_programs as $program): ?>
                                                <option value="<?php echo $program['id']; ?>"><?php echo htmlspecialchars($program['program_code']); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label small">Year Level:</label>
                                        <select class="form-select form-select-sm" id="assign_filter_year" onchange="filterAssignSections()">
                                            <option value="">All Years</option>
                                            <option value="1st Year">1st Year</option>
                                            <option value="2nd Year">2nd Year</option>
                                            <option value="3rd Year">3rd Year</option>
                                            <option value="4th Year">4th Year</option>
                                            <option value="5th Year">5th Year</option>
                                        </select>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label small">Semester:</label>
                                        <select class="form-select form-select-sm" id="assign_filter_semester" onchange="filterAssignSections()">
                                            <option value="">All Semesters</option>
                                            <option value="First Semester">First Semester</option>
                                            <option value="Second Semester">Second Semester</option>
                                            <option value="Summer">Summer</option>
                                        </select>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label small">Section Type:</label>
                                        <select class="form-select form-select-sm" id="assign_filter_type" onchange="filterAssignSections()">
                                            <option value="">All Types</option>
                                            <option value="Morning">Morning</option>
                                            <option value="Afternoon">Afternoon</option>
                                            <option value="Evening">Evening</option>
                                        </select>
                                    </div>
                                </div>
                                
                                <!-- Second Row: Search and Clear -->
                                <div class="row">
                                    <div class="col-md-9">
                                        <label class="form-label small">Search:</label>
                                        <div class="input-group input-group-sm">
                                            <span class="input-group-text"><i class="fas fa-search"></i></span>
                                            <input type="text" class="form-control" id="assign_search" 
                                                   placeholder="Search by section name..." 
                                                   onkeyup="filterAssignSections()">
                                        </div>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label small">&nbsp;</label>
                                        <button class="btn btn-sm btn-outline-secondary w-100" onclick="clearAssignFilters()">
                                            <i class="fas fa-times-circle me-1"></i>Clear Filters
                                        </button>
                                    </div>
                                </div>
                                
                                <!-- Filter Summary -->
                                <div class="mt-2">
                                    <small class="text-muted">
                                        <i class="fas fa-info-circle me-1"></i>
                                        Showing <strong id="assign_sections_count">0</strong> section(s)
                                    </small>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Sections List -->
                        <div id="sections_list" style="max-height: 400px; overflow-y: auto; border: 1px solid #dee2e6; border-radius: 4px; padding: 10px;">
                            <p class="text-muted text-center">Loading sections...</p>
                        </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    </div>
            </div>
        </div>
    </div>
    
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function openScheduleModal(userId, fullName) {
            document.getElementById('schedule_user_id').value = userId;
            document.getElementById('schedule_student_name').value = fullName;
            // default to tomorrow
            const tomorrow = new Date();
            tomorrow.setDate(tomorrow.getDate() + 1);
            document.getElementById('schedule_enrollment_date').value = tomorrow.toISOString().split('T')[0];
            const modal = new bootstrap.Modal(document.getElementById('scheduleEnrollmentModal'));
            modal.show();
        }

        function openEnrollmentVerification(userId, fullName) {
            document.getElementById('verify_user_id').value = userId;
            document.getElementById('verify_student_name').textContent = fullName;
            
            // Reset all checkboxes first
            document.querySelectorAll('#enrollmentVerificationForm input[type="checkbox"]').forEach(checkbox => {
                checkbox.checked = false;
            });
            document.getElementById('enrollButton').disabled = true;
            
            // Check for section assignments
            checkSectionAssignments(userId);
            
            // Load existing progress
            loadVerificationProgress(userId);
            
            const modal = new bootstrap.Modal(document.getElementById('enrollmentVerificationModal'));
            modal.show();
        }
        
        function checkSectionAssignments(userId) {
            fetch(`get_student_section.php?user_id=${userId}`)
                .then(response => response.json())
                .then(data => {
                    const alert = document.getElementById('sectionAssignmentAlert');
                    if (data.success && data.sections && data.sections.length > 0) {
                        alert.style.display = 'none';
                    } else {
                        alert.style.display = 'block';
                    }
                })
                .catch(error => {
                    console.error('Error checking section assignments:', error);
                    document.getElementById('sectionAssignmentAlert').style.display = 'block';
                });
        }

        function loadVerificationProgress(userId) {
            fetch(`get_verification_progress.php?user_id=${userId}`)
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        const progress = data.progress;
                        
                        // Debug: Log the progress data
                        console.log('Verification progress:', progress);
                        
                        // Set checkbox states based on saved progress
                        document.getElementById('pre_registration_completed').checked = Boolean(progress.pre_registration_completed);
                        document.getElementById('admissions_visit_completed').checked = Boolean(progress.admissions_visit_completed);
                        document.getElementById('interview_completed').checked = Boolean(progress.interview_completed);
                        document.getElementById('academic_requirements_verified').checked = Boolean(progress.academic_requirements_verified);
                        document.getElementById('library_requirement_verified').checked = Boolean(progress.library_requirement_verified);
                        document.getElementById('medical_assessment_verified').checked = Boolean(progress.medical_assessment_verified);
                        document.getElementById('section_assigned').checked = Boolean(progress.section_assigned);
                        document.getElementById('cor_ready').checked = Boolean(progress.cor_ready);
                        
                        // Check if all steps are completed
                        checkAllCompleted();
                    } else {
                        console.error('Failed to load verification progress:', data.message);
                        // Reset all checkboxes if loading fails
                        document.querySelectorAll('#enrollmentVerificationForm input[type="checkbox"]').forEach(checkbox => {
                            checkbox.checked = false;
                        });
                        document.getElementById('enrollButton').disabled = true;
                    }
                })
                .catch(error => {
                    console.error('Error loading verification progress:', error);
                    // Reset all checkboxes if loading fails
                    document.querySelectorAll('#enrollmentVerificationForm input[type="checkbox"]').forEach(checkbox => {
                        checkbox.checked = false;
                    });
                    document.getElementById('enrollButton').disabled = true;
                });
        }

        function saveVerificationProgress(userId, step, completed) {
            const formData = new FormData();
            formData.append('user_id', userId);
            formData.append('step', step);
            formData.append('completed', completed ? '1' : '0');
            
            fetch('save_verification_progress.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (!data.success) {
                    console.error('Error saving progress:', data.message);
                }
            })
            .catch(error => {
                console.error('Error saving verification progress:', error);
            });
        }

        function checkAllCompleted() {
            const checkboxes = document.querySelectorAll('#enrollmentVerificationForm input[type="checkbox"]');
            const enrollButton = document.getElementById('enrollButton');
            const allChecked = Array.from(checkboxes).every(checkbox => checkbox.checked);
            const completedCount = Array.from(checkboxes).filter(checkbox => checkbox.checked).length;
            const totalCount = checkboxes.length;
            
            // Update progress bar
            const progressBar = document.getElementById('verification_progress_bar');
            const progressText = document.getElementById('progress_text');
            const percentage = (completedCount / totalCount) * 100;
            
            if (progressBar && progressText) {
                progressBar.style.width = percentage + '%';
                progressText.textContent = `${completedCount} of ${totalCount} steps completed`;
                
                // Change color based on progress
                progressBar.className = 'progress-bar';
                if (percentage === 100) {
                    progressBar.classList.add('bg-success');
                } else if (percentage >= 50) {
                    progressBar.classList.add('bg-warning');
                } else {
                    progressBar.classList.add('bg-info');
                }
            }
            
            enrollButton.disabled = !allChecked;
        }

        // Complete Enrollment Modal Functions
        function openCompleteEnrollment(userId, fullName) {
            document.getElementById('complete_user_id').value = userId;
            document.getElementById('complete_verify_user_id').value = userId;
            document.getElementById('complete_student_name').textContent = fullName;
            
            // Reset tabs to first tab
            const firstTab = document.querySelector('#documents-tab');
            if (firstTab) {
                firstTab.click();
            }
            
            // Load documents content
            loadCompleteDocuments(userId);
            
            // Load section assignment content
            loadCompleteSectionAssignment(userId);
            
            // Reset verification form
            document.querySelectorAll('#completeEnrollmentForm input[type="checkbox"]').forEach(checkbox => {
                checkbox.checked = false;
            });
            document.getElementById('completeEnrollButton').style.display = 'none';
            
            // Load verification progress
            loadCompleteVerificationProgress(userId);
            
            // Show modal
            const modal = new bootstrap.Modal(document.getElementById('completeEnrollmentModal'));
            modal.show();
        }

        function loadCompleteDocuments(userId) {
            fetch(`get_documents.php?user_id=${userId}`)
                .then(response => {
                    if (!response.ok) {
                        throw new Error('Network response was not ok');
                    }
                    return response.json();
                })
                .then(data => {
                    // Check if response has error
                    if (data.error) {
                        throw new Error(data.error);
                    }
                    
                    // get_documents.php returns the checklist directly, not wrapped
                    const docs = data || {};
                    
                    let html = '<div class="card"><div class="card-body">';
                    html += '<h6 class="mb-3">Document Checklist</h6>';
                    html += '<div class="row">';
                    
                    const documentFields = [
                        { key: 'birth_certificate', label: 'Birth Certificate' },
                        { key: 'report_card', label: 'Report Card' },
                        { key: 'good_moral', label: 'Good Moral Certificate' },
                        { key: 'id_photo', label: 'ID Photo' },
                        { key: 'certificate_of_enrollment', label: 'Certificate of Enrollment' },
                        { key: 'medical_certificate', label: 'Medical Certificate' },
                        { key: 'transcript_of_records', label: 'Transcript of Records' }
                    ];
                    
                    documentFields.forEach((doc, index) => {
                        // Properly check if document is marked (value is 1, not just truthy)
                        const isChecked = docs[doc.key] == 1 || docs[doc.key] === true || docs[doc.key] === '1';
                        html += `<div class="col-md-6 mb-3">
                            <div class="form-check">
                                <input class="form-check-input complete-doc-checkbox" type="checkbox" 
                                       id="complete_doc_${doc.key}" 
                                       data-doc-key="${doc.key}"
                                       ${isChecked ? 'checked' : ''}>
                                <label class="form-check-label ${isChecked ? 'text-success' : 'text-muted'}" for="complete_doc_${doc.key}">
                                    <i class="fas ${isChecked ? 'fa-check-circle' : 'fa-times-circle'} me-1"></i>
                                    ${doc.label}
                                </label>
                            </div>
                        </div>`;
                    });
                    
                    html += '</div></div></div>';
                    html += '<div class="mt-3"><small class="text-muted"><i class="fas fa-info-circle me-1"></i>Check documents as they are verified. Changes are saved automatically.</small></div>';
                    
                    document.getElementById('complete_documents_content').innerHTML = html;
                    
                    // Add event listeners for checkboxes
                    document.querySelectorAll('.complete-doc-checkbox').forEach(checkbox => {
                        checkbox.addEventListener('change', function() {
                            const docKey = this.getAttribute('data-doc-key');
                            const isChecked = this.checked;
                            const label = this.closest('.form-check').querySelector('label');
                            const icon = label.querySelector('i');
                            
                            // Update visual feedback
                            if (isChecked) {
                                label.classList.remove('text-muted');
                                label.classList.add('text-success');
                                icon.classList.remove('fa-times-circle');
                                icon.classList.add('fa-check-circle');
                            } else {
                                label.classList.remove('text-success');
                                label.classList.add('text-muted');
                                icon.classList.remove('fa-check-circle');
                                icon.classList.add('fa-times-circle');
                            }
                            
                            // Save document
                            saveCompleteDocument(userId, docKey, isChecked);
                        });
                    });
                })
                .catch(error => {
                    console.error('Error loading documents:', error);
                    document.getElementById('complete_documents_content').innerHTML = 
                        '<div class="alert alert-danger">Error loading documents: ' + (error.message || 'Please try again') + '</div>';
                });
        }

        function loadCompleteSectionAssignment(userId) {
            // Use sections data from PHP (same as assignSection function)
            const allSections = <?php echo json_encode($all_sections); ?>;
            
            let html = '<div class="mb-3"><h6>Assign Section to Student</h6></div>';
            html += '<div class="mb-3"><label class="form-label">Select Section</label>';
            html += '<select class="form-select" id="complete_section_select">';
            html += '<option value="">-- Select Section --</option>';
            
            if (allSections && allSections.length > 0) {
                allSections.forEach(section => {
                    const available = (section.max_capacity || 0) - (section.current_enrolled || 0);
                    html += `<option value="${section.id}" data-capacity="${available}">
                        ${section.program_code} - ${section.section_name} (${section.year_level} - ${section.semester})
                        ${available > 0 ? `- ${available} available` : '- FULL'}
                    </option>`;
                });
            }
            
            html += '</select></div>';
            html += '<button class="btn btn-primary" onclick="assignCompleteSection()">';
            html += '<i class="fas fa-user-plus me-1"></i>Assign Section</button>';
            
            // Show current assignments
            html += '<div class="mt-4"><h6>Current Section Assignments</h6>';
            html += '<div id="complete_current_sections">Loading...</div></div>';
            
            document.getElementById('complete_section_content').innerHTML = html;
            
            // Load current sections
            loadCompleteCurrentSections(userId);
        }

        function loadCompleteCurrentSections(userId) {
            fetch(`get_student_section.php?user_id=${userId}`)
                .then(response => response.json())
                .then(data => {
                    if (data.success && data.sections && data.sections.length > 0) {
                        let html = '<div class="list-group">';
                        data.sections.forEach(section => {
                            html += `<div class="list-group-item">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <strong>${section.section_name}</strong><br>
                                        <small class="text-muted">${section.program_code} - ${section.year_level} - ${section.semester}</small>
                                    </div>
                                    <button class="btn btn-sm btn-danger" onclick="removeCompleteSection(${section.section_id}, ${userId})">
                                        <i class="fas fa-times"></i> Remove
                                    </button>
                                </div>
                            </div>`;
                        });
                        html += '</div>';
                        document.getElementById('complete_current_sections').innerHTML = html;
                    } else {
                        document.getElementById('complete_current_sections').innerHTML = 
                            '<p class="text-muted">No sections assigned yet.</p>';
                    }
                })
                .catch(error => {
                    console.error('Error loading current sections:', error);
                    document.getElementById('complete_current_sections').innerHTML = 
                        '<div class="alert alert-danger">Error loading current sections.</div>';
                });
        }

        function assignCompleteSection() {
            const userId = document.getElementById('complete_user_id').value;
            const sectionId = document.getElementById('complete_section_select').value;
            
            if (!sectionId) {
                alert('Please select a section');
                return;
            }
            
            const formData = new FormData();
            formData.append('user_id', userId);
            formData.append('section_id', sectionId);
            
            fetch('assign_section.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert('Section assigned successfully!');
                    // Reload current sections list
                    loadCompleteCurrentSections(userId);
                    // Refresh verification progress to update section_assigned checkbox
                    // Add a small delay to ensure database is updated
                    setTimeout(() => {
                        loadCompleteVerificationProgress(userId);
                        checkCompleteAllCompleted(); // Update progress bar
                    }, 500);
                    document.getElementById('complete_section_select').value = '';
                } else {
                    alert('Error: ' + data.message);
                }
            })
            .catch(error => {
                console.error('Error:', error);
                alert('Error assigning section. Please try again.');
            });
        }

        function removeCompleteSection(sectionId, userId) {
            if (!confirm('Are you sure you want to remove this section assignment?')) {
                return;
            }
            
            const formData = new FormData();
            formData.append('user_id', userId);
            formData.append('section_id', sectionId);
            
            fetch('remove_section.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert('Section removed successfully!');
                    // Reload current sections list
                    loadCompleteCurrentSections(userId);
                    // Refresh verification progress to update section_assigned checkbox
                    // Add a small delay to ensure database is updated
                    setTimeout(() => {
                        loadCompleteVerificationProgress(userId);
                        checkCompleteAllCompleted(); // Update progress bar
                    }, 500);
                } else {
                    alert('Error: ' + data.message);
                }
            })
            .catch(error => {
                console.error('Error:', error);
                alert('Error removing section. Please try again.');
            });
        }

        function loadCompleteVerificationProgress(userId) {
            // Check for section assignments first (this controls the section_assigned checkbox)
            // Use the correct endpoint: get_student_section.php (singular)
            fetch(`get_student_section.php?user_id=${userId}`)
                .then(response => {
                    if (!response.ok) {
                        throw new Error('Network response was not ok');
                    }
                    return response.json();
                })
                .then(data => {
                    const alert = document.getElementById('complete_sectionAssignmentAlert');
                    const sectionCheckbox = document.getElementById('complete_section_assigned');
                    
                    if (!sectionCheckbox) {
                        console.error('Section checkbox not found');
                        return;
                    }
                    
                    // Check if student has active section assignments
                    if (data.success && data.sections && Array.isArray(data.sections) && data.sections.length > 0) {
                        // Student has sections assigned
                        alert.style.display = 'none';
                        sectionCheckbox.checked = true;
                        sectionCheckbox.disabled = true; // Keep it disabled
                        console.log('Section assignment checkbox checked - student has', data.sections.length, 'section(s)');
                    } else {
                        // No sections assigned
                        alert.style.display = 'block';
                        sectionCheckbox.checked = false;
                        sectionCheckbox.disabled = true; // Keep it disabled
                        console.log('Section assignment checkbox unchecked - no sections found');
                    }
                    
                    // After setting section checkbox, load other verification progress
                    loadOtherVerificationProgress(userId);
                })
                .catch(error => {
                    console.error('Error checking section assignments:', error);
                    const alert = document.getElementById('complete_sectionAssignmentAlert');
                    const sectionCheckbox = document.getElementById('complete_section_assigned');
                    if (alert) alert.style.display = 'block';
                    if (sectionCheckbox) {
                        sectionCheckbox.checked = false;
                        sectionCheckbox.disabled = true;
                    }
                    // Still load other progress
                    loadOtherVerificationProgress(userId);
                });
        }

        function loadOtherVerificationProgress(userId) {
            // Load verification progress for other checkboxes (excluding section_assigned)
            fetch(`get_verification_progress.php?user_id=${userId}`)
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        const progress = data.progress;
                        
                        document.getElementById('complete_pre_registration_completed').checked = Boolean(progress.pre_registration_completed);
                        document.getElementById('complete_admissions_visit_completed').checked = Boolean(progress.admissions_visit_completed);
                        document.getElementById('complete_interview_completed').checked = Boolean(progress.interview_completed);
                        document.getElementById('complete_academic_requirements_verified').checked = Boolean(progress.academic_requirements_verified);
                        document.getElementById('complete_library_requirement_verified').checked = Boolean(progress.library_requirement_verified);
                        document.getElementById('complete_medical_assessment_verified').checked = Boolean(progress.medical_assessment_verified);
                        // Note: section_assigned is handled by loadCompleteVerificationProgress based on actual sections
                        document.getElementById('complete_cor_ready').checked = Boolean(progress.cor_ready);
                        
                        checkCompleteAllCompleted();
                    }
                })
                .catch(error => {
                    console.error('Error loading verification progress:', error);
                });
        }

        function checkCompleteAllCompleted() {
            const checkboxes = document.querySelectorAll('#completeEnrollmentForm input[type="checkbox"]');
            const enrollButton = document.getElementById('completeEnrollButton');
            const allChecked = Array.from(checkboxes).every(checkbox => checkbox.checked);
            const completedCount = Array.from(checkboxes).filter(checkbox => checkbox.checked).length;
            const totalCount = checkboxes.length;
            
            // Update progress bar
            const progressBar = document.getElementById('complete_verification_progress_bar');
            const progressText = document.getElementById('complete_progress_text');
            const percentage = (completedCount / totalCount) * 100;
            
            if (progressBar && progressText) {
                progressBar.style.width = percentage + '%';
                progressText.textContent = `${completedCount} of ${totalCount} steps completed`;
                
                progressBar.className = 'progress-bar';
                if (percentage === 100) {
                    progressBar.classList.add('bg-success');
                    enrollButton.style.display = 'inline-block';
                } else if (percentage >= 50) {
                    progressBar.classList.add('bg-warning');
                    enrollButton.style.display = 'none';
                } else {
                    progressBar.classList.add('bg-info');
                    enrollButton.style.display = 'none';
                }
            }
        }

        function submitCompleteEnrollment() {
            const form = document.getElementById('completeEnrollmentForm');
            
            // Ensure section_assigned checkbox value is included in form submission
            // (disabled checkboxes don't submit their values)
            const sectionCheckbox = document.getElementById('complete_section_assigned');
            if (sectionCheckbox.disabled && sectionCheckbox.checked) {
                // Create a hidden input with the value
                const hiddenInput = document.createElement('input');
                hiddenInput.type = 'hidden';
                hiddenInput.name = 'section_assigned';
                hiddenInput.value = '1';
                form.appendChild(hiddenInput);
            }
            
            if (form.checkValidity()) {
                form.submit();
            } else {
                form.reportValidity();
            }
        }

        // Add event listeners for complete enrollment checkboxes
        document.addEventListener('DOMContentLoaded', function() {
            // Handle complete enrollment verification checkboxes
            const completeCheckboxes = document.querySelectorAll('#completeEnrollmentForm input[type="checkbox"]');
            completeCheckboxes.forEach(checkbox => {
                checkbox.addEventListener('change', function() {
                    // Skip if checkbox is disabled (like section_assigned which is auto-managed)
                    if (this.disabled) {
                        checkCompleteAllCompleted();
                        return;
                    }
                    
                    const userId = document.getElementById('complete_user_id').value;
                    const step = this.id.replace('complete_', '');
                    const completed = this.checked;
                    
                    // Save progress (only for manually checkable items)
                    saveCompleteVerificationProgress(userId, step, completed);
                    
                    // Check if all completed
                    checkCompleteAllCompleted();
                });
            });
        });

        function saveCompleteVerificationProgress(userId, step, completed) {
            const formData = new FormData();
            formData.append('user_id', userId);
            formData.append('step', step);
            formData.append('completed', completed ? '1' : '0');
            
            fetch('save_verification_progress.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (!data.success) {
                    console.error('Error saving progress:', data.message);
                }
            })
            .catch(error => {
                console.error('Error saving verification progress:', error);
            });
        }

        function saveCompleteDocument(userId, docKey, isChecked) {
            const formData = new FormData();
            formData.append('user_id', userId);
            formData.append('ajax_request', '1'); // Flag for AJAX request
            formData.append(docKey, isChecked ? '1' : '0');
            
            // Get all current document values
            const allCheckboxes = document.querySelectorAll('.complete-doc-checkbox');
            allCheckboxes.forEach(checkbox => {
                const key = checkbox.getAttribute('data-doc-key');
                formData.append(key, checkbox.checked ? '1' : '0');
            });
            
            fetch('update_documents.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    // Success - show brief visual feedback
                    const checkbox = document.querySelector(`#complete_doc_${docKey}`);
                    if (checkbox) {
                        checkbox.style.opacity = '0.5';
                        setTimeout(() => {
                            checkbox.style.opacity = '1';
                        }, 300);
                    }
                } else {
                    throw new Error(data.message || 'Failed to save document');
                }
            })
            .catch(error => {
                console.error('Error saving document:', error);
                // Revert checkbox state on error
                const checkbox = document.querySelector(`#complete_doc_${docKey}`);
                if (checkbox) {
                    checkbox.checked = !isChecked;
                    // Also revert visual feedback
                    const label = checkbox.closest('.form-check').querySelector('label');
                    const icon = label.querySelector('i');
                    if (isChecked) {
                        label.classList.remove('text-success');
                        label.classList.add('text-muted');
                        icon.classList.remove('fa-check-circle');
                        icon.classList.add('fa-times-circle');
                    } else {
                        label.classList.remove('text-muted');
                        label.classList.add('text-success');
                        icon.classList.remove('fa-times-circle');
                        icon.classList.add('fa-check-circle');
                    }
                    alert('Error saving document: ' + (error.message || 'Please try again'));
                }
            });
        }

        // Handle clickable rows for pending students
        document.addEventListener('DOMContentLoaded', function() {
            // Handle enrollment verification checkboxes
            const verificationForm = document.getElementById('enrollmentVerificationForm');
            if (verificationForm) {
                const checkboxes = verificationForm.querySelectorAll('input[type="checkbox"]');
                
                checkboxes.forEach(checkbox => {
                    checkbox.addEventListener('change', function() {
                        checkAllCompleted();
                        
                        // Save progress automatically
                        const userId = document.getElementById('verify_user_id').value;
                        if (userId) {
                            saveVerificationProgress(userId, this.name, this.checked);
                        }
                    });
                });
            }
            
            const clickableRows = document.querySelectorAll('.clickable-row');
            
            clickableRows.forEach(row => {
                row.addEventListener('click', function(e) {
                    // Don't trigger if clicking on a button or form element
                    if (e.target.tagName === 'BUTTON' || e.target.tagName === 'SELECT' || e.target.closest('button') || e.target.closest('form')) {
                        return;
                    }
                    
                    const studentId = this.getAttribute('data-student-id');
                    const actionRow = document.getElementById('actions-' + studentId);
                    const expandIcon = this.querySelector('.expand-icon');
                    
                    if (actionRow.style.display === 'none') {
                        // Close all other open rows
                        document.querySelectorAll('.action-row').forEach(ar => {
                            ar.style.display = 'none';
                        });
                        document.querySelectorAll('.expand-icon').forEach(icon => {
                            icon.classList.remove('fa-chevron-up');
                            icon.classList.add('fa-chevron-down');
                        });
                        
                        // Open this row
                        actionRow.style.display = 'table-row';
                        expandIcon.classList.remove('fa-chevron-down');
                        expandIcon.classList.add('fa-chevron-up');
                    } else {
                        // Close this row
                        actionRow.style.display = 'none';
                        expandIcon.classList.remove('fa-chevron-up');
                        expandIcon.classList.add('fa-chevron-down');
                    }
                });
            });
        });
        function showSection(sectionId) {
            // Hide all sections
            document.querySelectorAll('.content-section').forEach(section => {
                section.style.display = 'none';
            });
            
            // Remove active class from all nav links
            document.querySelectorAll('.nav-link').forEach(link => {
                link.classList.remove('active');
            });
            
            // Show selected section
            document.getElementById(sectionId).style.display = 'block';
            
            // Add active class to corresponding nav link
            document.querySelectorAll('.nav-link').forEach(link => {
                if (link.getAttribute('onclick') && link.getAttribute('onclick').includes(sectionId)) {
                    link.classList.add('active');
                }
            });
        }
        
        // Handle hash navigation on page load
        window.addEventListener('DOMContentLoaded', function() {
            if (window.location.hash) {
                var sectionId = window.location.hash.substring(1);
                if (document.getElementById(sectionId)) {
                    showSection(sectionId);
                }
            }
        });
        
        function editDocuments(userId, studentName) {
            // Set user ID and name
            document.getElementById('edit_user_id').value = userId;
            document.getElementById('student_name').textContent = 'Student: ' + studentName;
            
            // Fetch current document status
            fetch('get_documents.php?user_id=' + userId)
                .then(response => response.json())
                .then(data => {
                    // Update checkboxes
                    document.getElementById('birth_certificate').checked = data.birth_certificate == 1;
                    document.getElementById('report_card').checked = data.report_card == 1;
                    document.getElementById('good_moral').checked = data.good_moral == 1;
                    document.getElementById('id_photo').checked = data.id_photo == 1;
                    document.getElementById('certificate_of_enrollment').checked = data.certificate_of_enrollment == 1;
                    document.getElementById('medical_certificate').checked = data.medical_certificate == 1;
                    document.getElementById('transcript_of_records').checked = data.transcript_of_records == 1;
                    
                    // Show modal
                    var modal = new bootstrap.Modal(document.getElementById('editDocumentsModal'));
                    modal.show();
                })
                .catch(error => {
                    alert('Error loading document data: ' + error);
                });
        }
        
        function viewStudentDocuments(userId, studentName) {
            editDocuments(userId, studentName);
        }
        
        let currentProgramId = null;
        let currentProgramCode = null;
        
        function viewCurriculum(programId, programCode) {
            currentProgramId = programId;
            currentProgramCode = programCode;
            
            document.getElementById('curriculum-title').textContent = programCode + ' Curriculum';
            document.getElementById('curriculum-display').style.display = 'block';
            
            // Fetch curriculum data
            fetch('get_curriculum.php?program_id=' + programId)
                .then(response => response.json())
                .then(data => {
                    let html = '';
                    let currentYear = '';
                    let currentSemester = '';
                    let semesterUnits = 0;
                    
                    data.courses.forEach(function(course, index) {
                        // Check if we need a new year heading
                        if (course.year_level !== currentYear) {
                            if (currentYear !== '') {
                                html += '</tbody></table></div>';
                            }
                            currentYear = course.year_level;
                            currentSemester = '';
                            html += '<h4 class="mt-4 mb-3 text-primary"><i class="fas fa-calendar-alt me-2"></i>' + currentYear + '</h4>';
                        }
                        
                        // Check if we need a new semester table
                        if (course.semester !== currentSemester) {
                            if (currentSemester !== '') {
                                html += '<tr class="table-dark"><td colspan="2" class="text-end"><strong>Semester Total:</strong></td><td><strong>' + semesterUnits + ' units</strong></td><td></td></tr>';
                                html += '</tbody></table></div>';
                            }
                            currentSemester = course.semester;
                            semesterUnits = 0;
                            
                            html += '<div class="card mb-3">';
                            html += '<div class="card-header bg-success text-white">';
                            html += '<h5 class="mb-0">' + currentSemester + '</h5>';
                            html += '</div>';
                            html += '<div class="card-body p-0">';
                            html += '<table class="table table-hover mb-0">';
                            html += '<thead><tr><th>Course Code</th><th>Course Name</th><th>Units</th><th>Actions</th></tr></thead>';
                            html += '<tbody>';
                        }
                        
                        semesterUnits += parseInt(course.units);
                        
                        html += '<tr>';
                        html += '<td><strong>' + course.course_code + '</strong></td>';
                        html += '<td>' + course.course_name + '</td>';
                        html += '<td>' + course.units + '</td>';
                        html += '<td>';
                        html += '<button class="btn btn-sm btn-warning" onclick="editCurriculumCourse(' + course.id + ')"><i class="fas fa-edit"></i></button> ';
                        html += '<button class="btn btn-sm btn-danger" onclick="deleteCurriculumCourse(' + course.id + ', \'' + programCode + '\')"><i class="fas fa-trash"></i></button>';
                        html += '</td>';
                        html += '</tr>';
                    });
                    
                    // Close last semester
                    if (currentSemester !== '') {
                        html += '<tr class="table-dark"><td colspan="2" class="text-end"><strong>Semester Total:</strong></td><td><strong>' + semesterUnits + ' units</strong></td><td></td></tr>';
                        html += '</tbody></table></div></div>';
                    }
                    
                    // Add grand total
                    html += '<div class="alert alert-info mt-4">';
                    html += '<h5><i class="fas fa-calculator me-2"></i>Program Total: ' + data.program.total_units + ' units</h5>';
                    html += '</div>';
                    
                    document.getElementById('curriculum-content').innerHTML = html;
                })
                .catch(error => {
                    alert('Error loading curriculum: ' + error);
                });
        }
        
        function showAddCurriculumModal() {
            if (!currentProgramId) {
                alert('Please select a program first');
                return;
            }
            
            // Set program ID in the form
            document.getElementById('add_program_id').value = currentProgramId;
            
            // Show modal
            var modal = new bootstrap.Modal(document.getElementById('addCurriculumModal'));
            modal.show();
        }
        
        function editCurriculumCourse(courseId) {
            alert('Edit curriculum course ID: ' + courseId);
        }
        
        function deleteCurriculumCourse(courseId, programCode) {
            if (confirm('Are you sure you want to delete this course from the curriculum?')) {
                fetch('delete_curriculum_course.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded',
                    },
                    body: 'course_id=' + courseId + '&session_id=<?php echo CURRENT_SESSION_ID; ?>'
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        alert(data.message);
                        // Reload the page to show updated curriculum
                        location.reload();
                    } else {
                        alert('Error: ' + data.message);
                    }
                })
                .catch(error => {
                    alert('Error deleting course: ' + error);
                });
            }
        }
        
        function editSection(sectionId, sectionName, maxCapacity, status) {
            document.getElementById('edit_section_id').value = sectionId;
            document.getElementById('edit_section_name').value = sectionName;
            document.getElementById('edit_max_capacity').value = maxCapacity;
            document.getElementById('edit_status').value = status;
            
            var modal = new bootstrap.Modal(document.getElementById('editSectionModal'));
            modal.show();
        }
        
        function viewSectionStudents(sectionId, sectionName) {
            // Store current section info for removal functionality
            currentViewingSectionId = sectionId;
            currentViewingSectionName = sectionName;
            
            // Set modal title
            document.getElementById('section_students_title').textContent = 'Students in ' + sectionName;
            
            // Reset loading state
            document.getElementById('section_students_list').innerHTML = `
                <tr>
                    <td colspan="6" class="text-center">
                        <div class="spinner-border text-primary" role="status">
                            <span class="visually-hidden">Loading...</span>
                        </div>
                        <p class="mt-2">Loading students...</p>
                    </td>
                </tr>
            `;
            document.getElementById('section_students_table_container').style.display = 'block';
            document.getElementById('no_students_message').style.display = 'none';
            
            // Show modal
            var modal = new bootstrap.Modal(document.getElementById('viewSectionStudentsModal'));
            modal.show();
            
            // Fetch students
            fetch('get_section_students.php?section_id=' + sectionId)
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        displaySectionInfo(data.section);
                        displaySectionStudents(data.students);
                    } else {
                        alert('Error: ' + data.message);
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    document.getElementById('section_students_list').innerHTML = `
                        <tr>
                            <td colspan="6" class="text-center text-danger">
                                <i class="fas fa-exclamation-triangle"></i> Error loading students
                            </td>
                        </tr>
                    `;
                });
        }
        
        function displaySectionInfo(section) {
            const infoHtml = `
                <div class="card bg-light">
                    <div class="card-body">
                        <div class="row">
                            <div class="col-md-6">
                                <p class="mb-1"><strong>Program:</strong> ${section.program_code} - ${section.program_name}</p>
                                <p class="mb-1"><strong>Year Level:</strong> ${section.year_level}</p>
                                <p class="mb-1"><strong>Semester:</strong> ${section.semester}</p>
                            </div>
                            <div class="col-md-6">
                                <p class="mb-1"><strong>Section Type:</strong> <span class="badge bg-info">${section.section_type}</span></p>
                                <p class="mb-1"><strong>Academic Year:</strong> ${section.academic_year}</p>
                                <p class="mb-1"><strong>Capacity:</strong> <span class="${section.current_enrolled >= section.max_capacity ? 'text-danger' : 'text-success'}">${section.current_enrolled}/${section.max_capacity}</span></p>
                            </div>
                        </div>
                    </div>
                </div>
            `;
            document.getElementById('section_info').innerHTML = infoHtml;
        }
        
        function displaySectionStudents(students) {
            if (students.length === 0) {
                document.getElementById('section_students_table_container').style.display = 'none';
                document.getElementById('no_students_message').style.display = 'block';
                return;
            }
            
            let html = '';
            students.forEach((student, index) => {
                const enrolledDate = new Date(student.enrolled_date).toLocaleDateString('en-US', {
                    year: 'numeric',
                    month: 'short',
                    day: 'numeric'
                });
                
                html += `
                    <tr>
                        <td>${index + 1}</td>
                        <td><strong>${student.student_id}</strong></td>
                        <td>${student.first_name} ${student.last_name}</td>
                        <td>${student.email}</td>
                        <td>${enrolledDate}</td>
                        <td>
                            <button class="btn btn-sm btn-danger" onclick="removeStudentFromSectionView(${student.id}, '${student.first_name} ${student.last_name}')" 
                                    title="Remove from section">
                                <i class="fas fa-user-minus"></i> Remove
                            </button>
                        </td>
                    </tr>
                `;
            });
            
            document.getElementById('section_students_list').innerHTML = html;
        }
        
        function removeStudentFromSectionView(userId, studentName) {
            if (!confirm('Remove ' + studentName + ' from this section?')) {
                return;
            }
            
            // Get current section ID from the modal (we'll need to store it)
            const sectionId = currentViewingSectionId;
            
            const formData = new FormData();
            formData.append('user_id', userId);
            formData.append('section_id', sectionId);
            
            fetch('remove_section.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert('Student removed from section successfully!');
                    // Reload the student list
                    viewSectionStudents(sectionId, currentViewingSectionName);
                } else {
                    alert('Error: ' + data.message);
                }
            })
            .catch(error => {
                alert('Error removing student: ' + error);
            });
        }
        
        // Store current viewing section for removal
        let currentViewingSectionId = null;
        let currentViewingSectionName = null;
        
        
        let currentSectionId = null;
        let currentSectionProgramId = null;
        let currentSectionYearLevel = null;
        let currentSectionSemester = null;
        
        function manageSchedule(sectionId, sectionName, programId, yearLevel, semester) {
            currentSectionId = sectionId;
            currentSectionProgramId = programId;
            currentSectionYearLevel = yearLevel;
            currentSectionSemester = semester;
            
            document.getElementById('schedule_modal_title').textContent = 'Manage Schedule';
            document.getElementById('schedule_section_info').textContent = 'Section: ' + sectionName + ' (' + yearLevel + ' - ' + semester + ')';
            
            // Load all curriculum courses for this section (both scheduled and unscheduled)
            loadSectionSchedule(sectionId);
            
            // Show modal
            var modal = new bootstrap.Modal(document.getElementById('manageScheduleModal'));
            modal.show();
        }
        
        function loadCurriculumCourses(programId, yearLevel, semester) {
            fetch('get_curriculum_courses.php?program_id=' + programId + '&year_level=' + encodeURIComponent(yearLevel) + '&semester=' + encodeURIComponent(semester) + '&session_id=<?php echo CURRENT_SESSION_ID; ?>')
                .then(response => response.json())
                .then(data => {
                    let select = document.getElementById('schedule_curriculum_id');
                    select.innerHTML = '<option value="">-- Select Course --</option>';
                    
                    data.courses.forEach(function(course) {
                        let option = document.createElement('option');
                        option.value = course.id;
                        option.setAttribute('data-code', course.course_code);
                        option.setAttribute('data-name', course.course_name);
                        option.setAttribute('data-units', course.units);
                        option.textContent = course.course_code + ' - ' + course.course_name + ' (' + course.units + ' units)';
                        select.appendChild(option);
                    });
                })
                .catch(error => {
                    console.error('Error loading curriculum courses:', error);
                });
        }
        
        function loadCourseInfo(select) {
            if (select.value) {
                let selectedOption = select.options[select.selectedIndex];
                document.getElementById('display_course_code').value = selectedOption.getAttribute('data-code');
                document.getElementById('schedule_course_code').value = selectedOption.getAttribute('data-code');
                document.getElementById('display_course_name').value = selectedOption.getAttribute('data-name');
                document.getElementById('schedule_course_name').value = selectedOption.getAttribute('data-name');
                document.getElementById('display_units').value = selectedOption.getAttribute('data-units');
                document.getElementById('schedule_units').value = selectedOption.getAttribute('data-units');
            }
        }
        
        function loadSectionSchedule(sectionId) {
            fetch('get_section_schedule.php?section_id=' + sectionId + '&session_id=<?php echo CURRENT_SESSION_ID; ?>')
                .then(response => response.json())
                .then(data => {
                    let tbody = document.getElementById('schedule-table-body');
                    let html = '';
                    let totalUnits = 0;
                    
                    if (data.schedule.length === 0) {
                        html = '<tr><td colspan="14" class="text-center text-muted">No courses found in curriculum for this section\'s year level and semester.</td></tr>';
                    } else {
                        data.schedule.forEach(function(item) {
                            totalUnits += parseInt(item.units);
                            
                            // Check if schedule details are filled (schedule_id > 0 means it exists in section_schedules)
                            let hasSchedule = item.schedule_id > 0;
                            let scheduleClass = hasSchedule ? '' : 'table-warning';
                            let time_display = item.time_start && item.time_end ? item.time_start + '-' + item.time_end : '-';
                            let room_display = item.room || '-';
                            let prof_display = item.professor_initial || '-';
                            
                            html += '<tr class="' + scheduleClass + '">';
                            html += '<td><strong>' + item.course_code + '</strong></td>';
                            html += '<td>' + item.course_name + '</td>';
                            html += '<td class="text-center">' + item.units + '</td>';
                            html += '<td class="text-center">' + (item.schedule_monday ? '✓' : '') + '</td>';
                            html += '<td class="text-center">' + (item.schedule_tuesday ? '✓' : '') + '</td>';
                            html += '<td class="text-center">' + (item.schedule_wednesday ? '✓' : '') + '</td>';
                            html += '<td class="text-center">' + (item.schedule_thursday ? '✓' : '') + '</td>';
                            html += '<td class="text-center">' + (item.schedule_friday ? '✓' : '') + '</td>';
                            html += '<td class="text-center">' + (item.schedule_saturday ? '✓' : '') + '</td>';
                            html += '<td class="text-center">' + (item.schedule_sunday ? '✓' : '') + '</td>';
                            html += '<td>' + time_display + '</td>';
                            html += '<td>' + room_display + '</td>';
                            html += '<td>' + prof_display + '</td>';
                            html += '<td>';
                            html += '<button class="btn btn-sm btn-primary" onclick="editScheduleDetails(' + sectionId + ', ' + item.curriculum_id + ', ' + item.schedule_id + ', \'' + escapeHtml(item.course_code) + '\')"><i class="fas fa-edit"></i> Edit</button>';
                            html += '</td>';
                            html += '</tr>';
                        });
                    }
                    
                    tbody.innerHTML = html;
                    document.getElementById('total-units').innerHTML = '<strong>' + totalUnits + '</strong>';
                })
                .catch(error => {
                    console.error('Error loading schedule:', error);
                });
        }
        
        function escapeHtml(text) {
            var map = {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;'
            };
            return text.replace(/[&<>"']/g, function(m) { return map[m]; });
        }
        
        function editScheduleDetails(sectionId, curriculumId, scheduleId, courseCode) {
            // Store IDs
            document.getElementById('edit_schedule_section_id').value = sectionId;
            document.getElementById('edit_schedule_curriculum_id').value = curriculumId;
            document.getElementById('edit_schedule_id').value = scheduleId;
            document.getElementById('edit_course_code').textContent = courseCode;
            
            // If scheduleId > 0, fetch existing schedule details
            if (scheduleId > 0) {
                fetch('get_section_schedule.php?section_id=' + sectionId + '&session_id=<?php echo CURRENT_SESSION_ID; ?>')
                    .then(response => response.json())
                    .then(data => {
                        // Find this specific course
                        let course = data.schedule.find(c => c.curriculum_id == curriculumId);
                        if (course) {
                            // Populate form with existing data
                            document.getElementById('edit_schedule_monday').checked = course.schedule_monday == 1;
                            document.getElementById('edit_schedule_tuesday').checked = course.schedule_tuesday == 1;
                            document.getElementById('edit_schedule_wednesday').checked = course.schedule_wednesday == 1;
                            document.getElementById('edit_schedule_thursday').checked = course.schedule_thursday == 1;
                            document.getElementById('edit_schedule_friday').checked = course.schedule_friday == 1;
                            document.getElementById('edit_schedule_saturday').checked = course.schedule_saturday == 1;
                            document.getElementById('edit_schedule_sunday').checked = course.schedule_sunday == 1;
                            document.getElementById('edit_time_start').value = course.time_start || '';
                            document.getElementById('edit_time_end').value = course.time_end || '';
                            document.getElementById('edit_room').value = course.room || '';
                            document.getElementById('edit_professor_initial').value = course.professor_initial || '';
                            document.getElementById('edit_professor_name').value = course.professor_name || '';
                        }
                    });
            } else {
                // Clear form for new schedule
                document.getElementById('edit_schedule_monday').checked = false;
                document.getElementById('edit_schedule_tuesday').checked = false;
                document.getElementById('edit_schedule_wednesday').checked = false;
                document.getElementById('edit_schedule_thursday').checked = false;
                document.getElementById('edit_schedule_friday').checked = false;
                document.getElementById('edit_schedule_saturday').checked = false;
                document.getElementById('edit_schedule_sunday').checked = false;
                document.getElementById('edit_time_start').value = '';
                document.getElementById('edit_time_end').value = '';
                document.getElementById('edit_room').value = '';
                document.getElementById('edit_professor_initial').value = '';
                document.getElementById('edit_professor_name').value = '';
            }
            
            // Show modal
            var editModal = new bootstrap.Modal(document.getElementById('editScheduleDetailsModal'));
            editModal.show();
        }
        
        // Handle edit schedule details form submission
        document.addEventListener('DOMContentLoaded', function() {
            document.getElementById('editScheduleDetailsForm').addEventListener('submit', function(e) {
                e.preventDefault();
                
                let sectionId = document.getElementById('edit_schedule_section_id').value;
                let curriculumId = document.getElementById('edit_schedule_curriculum_id').value;
                let scheduleId = document.getElementById('edit_schedule_id').value;
                
                let formData = new FormData();
                formData.append('section_id', sectionId);
                formData.append('curriculum_id', curriculumId);
                formData.append('schedule_id', scheduleId);
                formData.append('schedule_monday', document.getElementById('edit_schedule_monday').checked ? 1 : 0);
                formData.append('schedule_tuesday', document.getElementById('edit_schedule_tuesday').checked ? 1 : 0);
                formData.append('schedule_wednesday', document.getElementById('edit_schedule_wednesday').checked ? 1 : 0);
                formData.append('schedule_thursday', document.getElementById('edit_schedule_thursday').checked ? 1 : 0);
                formData.append('schedule_friday', document.getElementById('edit_schedule_friday').checked ? 1 : 0);
                formData.append('schedule_saturday', document.getElementById('edit_schedule_saturday').checked ? 1 : 0);
                formData.append('schedule_sunday', document.getElementById('edit_schedule_sunday').checked ? 1 : 0);
                formData.append('time_start', document.getElementById('edit_time_start').value);
                formData.append('time_end', document.getElementById('edit_time_end').value);
                formData.append('room', document.getElementById('edit_room').value);
                formData.append('professor_initial', document.getElementById('edit_professor_initial').value);
                formData.append('professor_name', document.getElementById('edit_professor_name').value);
                
                // Use same endpoint for both new and existing schedules
                let endpoint = 'update_schedule_details.php';
                
                // If creating new schedule (scheduleId == 0), we need additional course info
                if (scheduleId == 0) {
                    // Fetch course info from the schedule data
                    fetch('get_section_schedule.php?section_id=' + sectionId + '&session_id=<?php echo CURRENT_SESSION_ID; ?>')
                        .then(response => response.json())
                        .then(data => {
                            let course = data.schedule.find(c => c.curriculum_id == curriculumId);
                            if (course) {
                                formData.append('course_code', course.course_code);
                                formData.append('course_name', course.course_name);
                                formData.append('units', course.units);
                                
                                saveScheduleData(endpoint, formData, sectionId);
                            }
                        });
                } else {
                    saveScheduleData(endpoint, formData, sectionId);
                }
            });
        });
        
        function saveScheduleData(endpoint, formData, sectionId) {
            fetch(endpoint, {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert('Schedule details saved successfully!');
                    // Close edit modal
                    bootstrap.Modal.getInstance(document.getElementById('editScheduleDetailsModal')).hide();
                    // Reload schedule table
                    loadSectionSchedule(sectionId);
                } else {
                    alert('Error: ' + (data.message || 'Failed to save schedule details'));
                }
            })
            .catch(error => {
                alert('Error saving schedule details: ' + error);
            });
        }
        
        function showAddScheduleForm() {
            document.getElementById('add-schedule-form').style.display = 'block';
        }
        
        function hideAddScheduleForm() {
            document.getElementById('add-schedule-form').style.display = 'none';
            document.getElementById('addScheduleForm').reset();
        }
        
        function deleteScheduleEntry(scheduleId) {
            if (confirm('Are you sure you want to remove this course from the schedule?')) {
                fetch('delete_schedule.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded',
                    },
                    body: 'schedule_id=' + scheduleId + '&session_id=<?php echo CURRENT_SESSION_ID; ?>'
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        loadSectionSchedule(currentSectionId);
                        alert('Course removed from schedule');
                    } else {
                        alert('Error: ' + data.message);
                    }
                })
                .catch(error => {
                    alert('Error deleting schedule entry: ' + error);
                });
            }
        }
        
        // ===== SECTION FILTERING AND SORTING =====
        
        // Real-time update: refresh enrolled/available counts periodically
        document.addEventListener('DOMContentLoaded', function() {
            function refreshSectionCounts() {
                fetch('get_section_enrollment_counts.php?session_id=<?php echo CURRENT_SESSION_ID; ?>')
                    .then(response => response.json())
                    .then(payload => {
                        if (!payload.success) return;
                        const rows = payload.data || [];
                        rows.forEach(row => {
                            const sectionId = row.section_id;
                            const enrolledCell = document.getElementById('enrolled-' + sectionId);
                            const capacityCell = document.getElementById('capacity-' + sectionId);
                            const availableBadge = document.getElementById('available-' + sectionId);
                            if (enrolledCell && capacityCell && availableBadge) {
                                const capacity = parseInt(capacityCell.textContent, 10) || row.max_capacity || 0;
                                const enrolled = parseInt(row.current_enrolled, 10) || 0;
                                const available = Math.max(capacity - enrolled, 0);
                                enrolledCell.textContent = enrolled;
                                availableBadge.textContent = available;
                                const pct = capacity > 0 ? (enrolled / capacity) * 100 : 0;
                                availableBadge.classList.remove('bg-danger','bg-warning','bg-success');
                                availableBadge.classList.add(pct >= 90 ? 'bg-danger' : (pct >= 70 ? 'bg-warning' : 'bg-success'));
                                // update data attributes for filtering/sorting
                                const rowEl = enrolledCell.closest('tr.section-row');
                                if (rowEl) {
                                    rowEl.dataset.enrolled = enrolled;
                                    rowEl.dataset.available = available;
                                    rowEl.dataset.percentage = pct;
                                }
                            }
                        });
                    })
                    .catch(() => {});
            }
            // initial and periodic refresh every 10 seconds
            refreshSectionCounts();
            setInterval(refreshSectionCounts, 10000);
        });

        function filterSections() {
            const program = document.getElementById('filter_program').value;
            const year = document.getElementById('filter_year').value;
            const semester = document.getElementById('filter_semester').value;
            const type = document.getElementById('filter_type').value;
            const status = document.getElementById('filter_status').value;
            const capacity = document.getElementById('filter_capacity').value;
            const search = document.getElementById('search_sections').value.toLowerCase();
            const sortBy = document.getElementById('sort_sections').value;
            const sortDirection = document.getElementById('sort_direction').value;
            
            const rows = document.querySelectorAll('.section-row');
            let visibleRows = [];
            
            // Filter rows
            rows.forEach(row => {
                let show = true;
                
                // Program filter
                if (program && row.dataset.program !== program) {
                    show = false;
                }
                
                // Year filter
                if (year && row.dataset.year !== year) {
                    show = false;
                }
                
                // Semester filter
                if (semester && row.dataset.semester !== semester) {
                    show = false;
                }
                
                // Type filter
                if (type && row.dataset.type !== type) {
                    show = false;
                }
                
                // Status filter
                if (status && row.dataset.status !== status) {
                    show = false;
                }
                
                // Capacity filter
                if (capacity) {
                    const percentage = parseFloat(row.dataset.percentage);
                    if (capacity === 'available' && percentage >= 100) {
                        show = false;
                    } else if (capacity === 'full' && percentage < 100) {
                        show = false;
                    } else if (capacity === 'almost-full' && percentage < 90) {
                        show = false;
                    }
                }
                
                // Search filter
                if (search && !row.dataset.searchText.includes(search)) {
                    show = false;
                }
                
                if (show) {
                    visibleRows.push(row);
                    row.style.display = '';
                } else {
                    row.style.display = 'none';
                }
            });
            
            // Sort visible rows
            visibleRows.sort((a, b) => {
                let aVal, bVal;
                
                switch (sortBy) {
                    case 'program':
                        aVal = a.dataset.program;
                        bVal = b.dataset.program;
                        break;
                    case 'year':
                        aVal = a.dataset.year;
                        bVal = b.dataset.year;
                        break;
                    case 'semester':
                        aVal = a.dataset.semester;
                        bVal = b.dataset.semester;
                        break;
                    case 'section':
                        aVal = a.dataset.section;
                        bVal = b.dataset.section;
                        break;
                    case 'type':
                        aVal = a.dataset.type;
                        bVal = b.dataset.type;
                        break;
                    case 'capacity':
                        aVal = parseInt(a.dataset.capacity);
                        bVal = parseInt(b.dataset.capacity);
                        break;
                    case 'enrolled':
                        aVal = parseInt(a.dataset.enrolled);
                        bVal = parseInt(b.dataset.enrolled);
                        break;
                    case 'available':
                        aVal = parseInt(a.dataset.available);
                        bVal = parseInt(b.dataset.available);
                        break;
                    case 'status':
                        aVal = a.dataset.status;
                        bVal = b.dataset.status;
                        break;
                    default:
                        aVal = a.dataset.program;
                        bVal = b.dataset.program;
                }
                
                if (typeof aVal === 'string') {
                    return sortDirection === 'asc' ? 
                        aVal.localeCompare(bVal) : bVal.localeCompare(aVal);
                } else {
                    return sortDirection === 'asc' ? aVal - bVal : bVal - aVal;
                }
            });
            
            // Reorder rows in table
            const tbody = document.getElementById('sections-table-body');
            visibleRows.forEach(row => {
                tbody.appendChild(row);
            });
            
            // Update counts
            document.getElementById('filtered-count').textContent = visibleRows.length;
            
            // Show/hide no results message
            const noResults = document.getElementById('no-results');
            if (visibleRows.length === 0) {
                noResults.style.display = 'block';
            } else {
                noResults.style.display = 'none';
            }
            
            // Update sort indicators
            updateSortIndicators(sortBy, sortDirection);
        }
        
        function clearFilters() {
            document.getElementById('filter_program').value = '';
            document.getElementById('filter_year').value = '';
            document.getElementById('filter_semester').value = '';
            document.getElementById('filter_type').value = '';
            document.getElementById('filter_status').value = '';
            document.getElementById('filter_capacity').value = '';
            document.getElementById('search_sections').value = '';
            document.getElementById('sort_sections').value = 'program';
            document.getElementById('sort_direction').value = 'asc';
            
            filterSections();
        }
        
        function updateSortIndicators(sortBy, direction) {
            // Remove all sort indicators
            document.querySelectorAll('th[data-sort] i').forEach(icon => {
                icon.className = 'fas fa-sort';
            });
            
            // Add indicator to current sort column
            const sortColumn = document.querySelector(`th[data-sort="${sortBy}"] i`);
            if (sortColumn) {
                sortColumn.className = direction === 'asc' ? 'fas fa-sort-up' : 'fas fa-sort-down';
            }
        }
        
        // Toggle filter visibility
        function toggleFilters() {
            const filterBody = document.getElementById('filter-body');
            const toggleIcon = document.getElementById('filter-toggle-icon');
            
            if (filterBody.style.display === 'none') {
                filterBody.style.display = 'block';
                toggleIcon.className = 'fas fa-chevron-up float-end';
            } else {
                filterBody.style.display = 'none';
                toggleIcon.className = 'fas fa-chevron-down float-end';
            }
        }
        
        // Add click handlers to sortable columns
        document.addEventListener('DOMContentLoaded', function() {
            document.querySelectorAll('th[data-sort]').forEach(th => {
                th.style.cursor = 'pointer';
                th.addEventListener('click', function() {
                    const sortBy = this.dataset.sort;
                    const currentSort = document.getElementById('sort_sections').value;
                    const currentDirection = document.getElementById('sort_direction').value;
                    
                    if (currentSort === sortBy) {
                        // Toggle direction if same column
                        document.getElementById('sort_direction').value = 
                            currentDirection === 'asc' ? 'desc' : 'asc';
                    } else {
                        // New column, default to ascending
                        document.getElementById('sort_sections').value = sortBy;
                        document.getElementById('sort_direction').value = 'asc';
                    }
                    
                    filterSections();
                });
            });
        });
        
        let currentEditingUserId = null;
        
        function editEnrolledStudent(userId, studentName) {
            currentEditingUserId = userId;
            
            // Set user ID and name
            document.getElementById('enrolled_user_id').value = userId;
            document.getElementById('student_type_user_id').value = userId;
            document.getElementById('enrolled_student_name').textContent = 'Student: ' + studentName;
            
            // Reset filters
            document.getElementById('edit_filter_program').value = '';
            document.getElementById('edit_filter_year').value = '';
            document.getElementById('edit_filter_semester').value = '';
            document.getElementById('edit_filter_type').value = '';
            document.getElementById('edit_sections_container').style.display = 'none';
            
            // Fetch current enrolled student data
            fetch('get_enrolled_student.php?user_id=' + userId)
                .then(response => response.json())
                .then(data => {
                    // Update display fields
                    document.getElementById('display_course').textContent = data.display_course || data.course || '-';
                    document.getElementById('display_year_level').textContent = data.display_year_level || data.year_level || '1st Year';
                    document.getElementById('display_semester').textContent = data.display_semester || data.semester || 'Fall 2024';
                    document.getElementById('display_academic_year').textContent = data.display_academic_year || data.academic_year || 'AY 2024-2025';
                    document.getElementById('student_type').value = data.student_type || 'Regular';
                    
                    // Load and display current sections
                    loadEditCurrentSections(userId);
                    
                    // Show modal
                    var modal = new bootstrap.Modal(document.getElementById('editEnrolledStudentModal'));
                    modal.show();
                })
                .catch(error => {
                    alert('Error loading enrolled student data: ' + error);
                });
        }
        
        function loadEditCurrentSections(userId) {
            fetch('get_student_section.php?user_id=' + userId)
                .then(response => response.json())
                .then(data => {
                    const container = document.getElementById('edit_current_sections_list');
                    
                    if (data.success && data.sections && data.sections.length > 0) {
                        let html = '';
                        data.sections.forEach(section => {
                            html += '<div class="alert alert-success d-flex justify-content-between align-items-center mb-2">';
                            html += '<div>';
                            html += '<strong>' + section.section_name + '</strong><br>';
                            html += '<small class="text-muted">' + section.program_code + ' | ' + section.year_level + ' | ' + section.semester + ' | ' + section.academic_year + '</small>';
                            html += '</div>';
                            html += '<button class="btn btn-sm btn-danger" onclick="removeEditSection(' + userId + ', ' + section.section_id + ', \'' + section.section_name.replace(/'/g, "\\'") + '\')">';
                            html += '<i class="fas fa-times"></i> Remove</button>';
                            html += '</div>';
                        });
                        container.innerHTML = html;
                    } else {
                        container.innerHTML = '<p class="text-muted">No sections assigned yet.</p>';
                    }
                })
                .catch(error => {
                    console.error('Error loading sections:', error);
                    document.getElementById('edit_current_sections_list').innerHTML = '<p class="text-danger">Error loading sections</p>';
                });
        }
        
        function filterEditSections() {
            const programId = document.getElementById('edit_filter_program').value;
            const yearLevel = document.getElementById('edit_filter_year').value;
            const semester = document.getElementById('edit_filter_semester').value;
            const sectionType = document.getElementById('edit_filter_type').value;
            
            // Need at least program, year, and semester
            if (!programId || !yearLevel || !semester) {
                document.getElementById('edit_sections_container').style.display = 'none';
                return;
            }
            
            // Filter sections
            const matchingSections = allSectionsData.filter(section => {
                if (section.program_id != programId) return false;
                if (section.year_level != yearLevel) return false;
                if (section.semester != semester) return false;
                if (sectionType && section.section_type != sectionType) return false;
                return true;
            });
            
            displayEditSections(matchingSections);
        }
        
        function displayEditSections(sections) {
            const container = document.getElementById('edit_sections_container');
            const list = document.getElementById('edit_sections_list');
            
            if (sections.length === 0) {
                list.innerHTML = '<p class="text-muted small mb-0">No sections found matching these criteria.</p>';
                container.style.display = 'block';
                return;
            }
            
            let html = '';
            sections.forEach(section => {
                const isFull = section.current_enrolled >= section.max_capacity;
                const capacity = section.max_capacity - section.current_enrolled;
                
                html += '<div class="card mb-2 ' + (isFull ? 'border-danger' : '') + '">';
                html += '<div class="card-body p-2">';
                html += '<div class="d-flex justify-content-between align-items-center">';
                html += '<div>';
                html += '<strong>' + section.section_name + '</strong>';
                if (isFull) {
                    html += ' <span class="badge bg-danger ms-1">FULL</span>';
                }
                html += '<br><small class="text-muted">';
                html += '<span class="badge bg-info">' + section.section_type + '</span> ';
                html += section.academic_year + ' | Capacity: ' + section.current_enrolled + '/' + section.max_capacity;
                html += '</small>';
                html += '</div>';
                html += '<div>';
                if (isFull) {
                    html += '<button class="btn btn-sm btn-secondary" disabled>Full</button>';
                } else {
                    html += '<button class="btn btn-sm btn-primary" onclick="assignEditSection(' + section.id + ', \'' + section.section_name.replace(/'/g, "\\'") + '\')">';
                    html += '<i class="fas fa-plus"></i> Assign</button>';
                }
                html += '</div>';
                html += '</div>';
                html += '</div>';
                html += '</div>';
            });
            
            list.innerHTML = html;
            container.style.display = 'block';
        }
        
        function assignEditSection(sectionId, sectionName) {
            if (!currentEditingUserId) {
                alert('Error: No student selected');
                return;
            }
            
            if (!confirm('Assign student to section "' + sectionName + '"?')) {
                return;
            }
            
            const formData = new FormData();
            formData.append('user_id', currentEditingUserId);
            formData.append('section_id', sectionId);
            
            fetch('assign_section.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert('Section assigned successfully!');
                    // Reload current sections
                    loadEditCurrentSections(currentEditingUserId);
                    // Update display
                    fetch('get_enrolled_student.php?user_id=' + currentEditingUserId)
                        .then(r => r.json())
                        .then(d => {
                            document.getElementById('display_course').textContent = d.display_course || d.course || '-';
                            document.getElementById('display_year_level').textContent = d.display_year_level || d.year_level || '1st Year';
                            document.getElementById('display_semester').textContent = d.display_semester || d.semester || 'Fall 2024';
                            document.getElementById('display_academic_year').textContent = d.display_academic_year || d.academic_year || 'AY 2024-2025';
                        });
                    // Reset filters
                    document.getElementById('edit_filter_program').value = '';
                    document.getElementById('edit_filter_year').value = '';
                    document.getElementById('edit_filter_semester').value = '';
                    document.getElementById('edit_filter_type').value = '';
                    document.getElementById('edit_sections_container').style.display = 'none';
                } else {
                    alert('Error: ' + data.message);
                }
            })
            .catch(error => {
                alert('Error assigning section: ' + error);
            });
        }
        
        function removeEditSection(userId, sectionId, sectionName) {
            if (!confirm('Remove student from section "' + sectionName + '"?')) {
                return;
            }
            
            const formData = new FormData();
            formData.append('user_id', userId);
            formData.append('section_id', sectionId);
            
            fetch('remove_section.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert('Section removed successfully!');
                    // Reload current sections
                    loadEditCurrentSections(userId);
                    // Update display
                    fetch('get_enrolled_student.php?user_id=' + userId)
                        .then(r => r.json())
                        .then(d => {
                            document.getElementById('display_course').textContent = d.display_course || d.course || '-';
                            document.getElementById('display_year_level').textContent = d.display_year_level || d.year_level || '1st Year';
                            document.getElementById('display_semester').textContent = d.display_semester || d.semester || 'Fall 2024';
                            document.getElementById('display_academic_year').textContent = d.display_academic_year || d.academic_year || 'AY 2024-2025';
                        });
                } else {
                    alert('Error: ' + data.message);
                }
            })
            .catch(error => {
                alert('Error removing section: ' + error);
            });
        }
        
        // Section Assignment Functions
        let allSectionsData = [];
        let currentStudentId = null;
        
        // Load sections data on page load
        document.addEventListener('DOMContentLoaded', function() {
            allSectionsData = <?php echo json_encode($all_sections); ?>;
        });
        
        function assignSection(userId, studentName) {
            currentStudentId = userId;
            document.getElementById('assign_student_id').value = userId;
            document.getElementById('assign_student_name').textContent = 'Student: ' + studentName;
            
            // Load all sections
            loadAllSections();
            
            // Load current sections for this student
            loadCurrentSections(userId);
            
            // Show modal
            var modal = new bootstrap.Modal(document.getElementById('assignSectionModal'));
            modal.show();
        }
        
        function loadAllSections() {
            allSectionsData = <?php echo json_encode($all_sections); ?>;
            filterAssignSections();
        }
        
        function loadCurrentSections(userId) {
            fetch('get_student_section.php?user_id=' + userId)
                .then(response => response.json())
                .then(data => {
                    if (data.success && data.sections.length > 0) {
                        let html = '';
                        data.sections.forEach(section => {
                            html += '<div class="alert alert-success d-flex justify-content-between align-items-center">';
                            html += '<div>';
                            html += '<strong>' + section.section_name + '</strong><br>';
                            html += '<small>' + section.program_code + ' - ' + section.year_level + ' - ' + section.semester + '</small>';
                            html += '</div>';
                            html += '<button class="btn btn-sm btn-danger" onclick="removeSectionAssignment(' + userId + ', ' + section.section_id + ')">';
                            html += '<i class="fas fa-times"></i> Remove</button>';
                            html += '</div>';
                        });
                        document.getElementById('current_sections_list').innerHTML = html;
                        document.getElementById('current_sections_container').style.display = 'block';
                    } else {
                        document.getElementById('current_sections_container').style.display = 'none';
                    }
                })
                .catch(error => {
                    console.error('Error loading current sections:', error);
                });
        }
        
        function filterAssignSections() {
            const programFilter = document.getElementById('assign_filter_program').value;
            const yearFilter = document.getElementById('assign_filter_year').value;
            const semesterFilter = document.getElementById('assign_filter_semester').value;
            const typeFilter = document.getElementById('assign_filter_type').value;
            const searchText = document.getElementById('assign_search').value.toLowerCase();
            
            let filteredSections = allSectionsData.filter(section => {
                // Program filter
                if (programFilter && section.program_id != programFilter) return false;
                
                // Year level filter
                if (yearFilter && section.year_level != yearFilter) return false;
                
                // Semester filter
                if (semesterFilter && section.semester != semesterFilter) return false;
                
                // Section type filter
                if (typeFilter && section.section_type != typeFilter) return false;
                
                // Search filter
                if (searchText) {
                    const sectionName = section.section_name.toLowerCase();
                    const programCode = section.program_code.toLowerCase();
                    const searchIn = sectionName + ' ' + programCode;
                    if (!searchIn.includes(searchText)) return false;
                }
                
                return true;
            });
            
            displaySectionsList(filteredSections);
        }
        
        function clearAssignFilters() {
            document.getElementById('assign_filter_program').value = '';
            document.getElementById('assign_filter_year').value = '';
            document.getElementById('assign_filter_semester').value = '';
            document.getElementById('assign_filter_type').value = '';
            document.getElementById('assign_search').value = '';
            filterAssignSections();
        }
        
        function displaySectionsList(sections) {
            let html = '';
            
            // Update count display
            document.getElementById('assign_sections_count').textContent = sections.length;
            
            if (sections.length === 0) {
                html = '<div class="text-center py-4">';
                html += '<i class="fas fa-search fa-3x text-muted mb-3"></i>';
                html += '<p class="text-muted mb-0">No sections found matching the filters.</p>';
                html += '<small class="text-muted">Try adjusting your filter criteria.</small>';
                html += '</div>';
            } else {
                sections.forEach(section => {
                    const capacity = section.max_capacity - section.current_enrolled;
                    const isFull = capacity <= 0;
                    const isAlmostFull = !isFull && (section.current_enrolled / section.max_capacity) >= 0.9;
                    
                    html += '<div class="card mb-2 ' + (isFull ? 'border-danger' : (isAlmostFull ? 'border-warning' : '')) + '">';
                    html += '<div class="card-body p-3">';
                    html += '<div class="row align-items-center">';
                    html += '<div class="col-md-7">';
                    html += '<h6 class="mb-1">';
                    html += '<i class="fas fa-users me-2 text-primary"></i>' + section.section_name;
                    if (isFull) {
                        html += ' <span class="badge bg-danger ms-2">FULL</span>';
                    } else if (isAlmostFull) {
                        html += ' <span class="badge bg-warning ms-2">Almost Full</span>';
                    }
                    html += '</h6>';
                    html += '<small class="text-muted">';
                    html += '<strong>' + section.program_code + '</strong> | ';
                    html += section.year_level + ' | ';
                    html += section.semester;
                    html += '</small><br>';
                    html += '<small class="text-muted">';
                    html += '<span class="badge bg-info">' + section.section_type + '</span> ';
                    html += section.academic_year;
                    html += '</small>';
                    html += '</div>';
                    html += '<div class="col-md-3">';
                    html += '<small class="d-block"><strong>Capacity:</strong></small>';
                    html += '<span class="' + (isFull ? 'text-danger' : (isAlmostFull ? 'text-warning' : 'text-success')) + '">';
                    html += '<strong>' + section.current_enrolled + '/' + section.max_capacity + '</strong></span>';
                    if (!isFull) {
                        html += '<br><small class="text-muted">' + capacity + ' slot(s) available</small>';
                    }
                    html += '</div>';
                    html += '<div class="col-md-2 text-end">';
                    
                    if (isFull) {
                        html += '<button class="btn btn-sm btn-secondary" disabled>';
                        html += '<i class="fas fa-ban"></i> Full</button>';
                    } else {
                        html += '<button class="btn btn-sm btn-primary" onclick="performSectionAssignment(' + section.id + ', \'' + section.section_name.replace(/'/g, "\\'") + '\')">';
                        html += '<i class="fas fa-plus"></i> Assign</button>';
                    }
                    
                    html += '</div>';
                    html += '</div>';
                    html += '</div>';
                    html += '</div>';
                });
            }
            
            document.getElementById('sections_list').innerHTML = html;
        }
        
        function performSectionAssignment(sectionId, sectionName) {
            if (!currentStudentId) {
                alert('Error: No student selected');
                return;
            }
            
            if (!confirm('Assign section "' + sectionName + '" to this student?')) {
                return;
            }
            
            const formData = new FormData();
            formData.append('user_id', currentStudentId);
            formData.append('section_id', sectionId);
            
            fetch('assign_section.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert('Section assigned successfully!');
                    location.reload(); // Reload to show updated section assignments
                } else {
                    alert('Error: ' + data.message);
                }
            })
            .catch(error => {
                alert('Error assigning section: ' + error);
            });
        }
        
        function removeSectionAssignment(userId, sectionId) {
            if (!confirm('Remove this section assignment?')) {
                return;
            }
            
            const formData = new FormData();
            formData.append('user_id', userId);
            formData.append('section_id', sectionId);
            
            fetch('remove_section.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert('Section assignment removed successfully!');
                    location.reload(); // Reload to show updated section assignments
                } else {
                    alert('Error: ' + data.message);
                }
            })
            .catch(error => {
                alert('Error removing section: ' + error);
            });
        }
        
        // Chatbot FAQ Management Functions
        function loadChatbotStatistics() {
            fetch('chatbot_manage.php?action=statistics')
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        document.getElementById('totalFAQs').textContent = data.stats.total_faqs || 0;
                        document.getElementById('totalInquiries').textContent = data.stats.total_inquiries || 0;
                        document.getElementById('mostViewedCount').textContent = data.stats.most_viewed ? data.stats.most_viewed.view_count : 0;
                    }
                })
                .catch(error => console.error('Error:', error));
        }
        
        function loadChatbotFAQs() {
            fetch('chatbot_manage.php?action=get_all')
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        displayFAQs(data.faqs);
                        
                        // Count categories
                        const categories = new Set(data.faqs.map(faq => faq.category));
                        document.getElementById('categoriesCount').textContent = categories.size;
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    document.getElementById('faqsTableBody').innerHTML = '<tr><td colspan="6" class="text-center text-danger">Error loading FAQs</td></tr>';
                });
        }
        
        function displayFAQs(faqs) {
            const tbody = document.getElementById('faqsTableBody');
            
            if (faqs.length === 0) {
                tbody.innerHTML = '<tr><td colspan="7" class="text-center">No FAQs found. Click "Add New FAQ" to create one.</td></tr>';
                return;
            }
            
            tbody.innerHTML = '';
            faqs.forEach(faq => {
                const row = document.createElement('tr');
                
                const statusBadge = faq.is_active == 1 ? 
                    '<span class="badge bg-success">Active</span>' : 
                    '<span class="badge bg-secondary">Inactive</span>';
                
                row.innerHTML = `
                    <td><strong>${escapeHtml(faq.question)}</strong></td>
                    <td><small class="text-muted">${escapeHtml(faq.answer.substring(0, 120))}${faq.answer.length > 120 ? '...' : ''}</small></td>
                    <td><span class="badge bg-info">${escapeHtml(faq.category || 'General')}</span></td>
                    <td><small>${escapeHtml((faq.keywords || 'N/A').substring(0, 30))}${faq.keywords && faq.keywords.length > 30 ? '...' : ''}</small></td>
                    <td class="text-center"><span class="badge bg-primary">${faq.view_count || 0}</span></td>
                    <td class="text-center">${statusBadge}</td>
                    <td class="text-end">
                        <button class="btn btn-sm btn-warning" onclick="editFAQ(${faq.id})" title="Edit">
                            <i class="fas fa-edit"></i>
                        </button>
                        <button class="btn btn-sm btn-danger" onclick="deleteFAQ(${faq.id})" title="Delete">
                            <i class="fas fa-trash"></i>
                        </button>
                    </td>
                `;
                tbody.appendChild(row);
            });
        }
        
        function showAddFAQModal() {
            document.getElementById('faqModalTitle').textContent = 'Add New FAQ';
            document.getElementById('faqForm').reset();
            document.getElementById('faq_id').value = '';
            document.getElementById('faq_is_active').checked = true;
            
            const modal = new bootstrap.Modal(document.getElementById('faqModal'));
            modal.show();
        }
        
        function editFAQ(faqId) {
            fetch(`chatbot_manage.php?action=get_one&id=${faqId}`)
                .then(response => response.json())
                .then(data => {
                    if (data.success && data.faq) {
                        document.getElementById('faqModalTitle').textContent = 'Edit FAQ';
                        document.getElementById('faq_id').value = data.faq.id;
                        document.getElementById('faq_question').value = data.faq.question;
                        document.getElementById('faq_answer').value = data.faq.answer;
                        document.getElementById('faq_category').value = data.faq.category || 'General';
                        document.getElementById('faq_keywords').value = data.faq.keywords || '';
                        document.getElementById('faq_is_active').checked = data.faq.is_active == 1;
                        
                        const modal = new bootstrap.Modal(document.getElementById('faqModal'));
                        modal.show();
                    }
                })
                .catch(error => console.error('Error:', error));
        }
        
        function deleteFAQ(faqId) {
            if (!confirm('Are you sure you want to delete this FAQ?')) {
                return;
            }
            
            const formData = new FormData();
            formData.append('action', 'delete');
            formData.append('id', faqId);
            
            fetch('chatbot_manage.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert('FAQ deleted successfully!');
                    loadChatbotFAQs();
                    loadChatbotStatistics();
                } else {
                    alert('Error: ' + data.message);
                }
            })
            .catch(error => {
                console.error('Error:', error);
                alert('Error deleting FAQ');
            });
        }
        
        function loadRecentInquiries() {
            fetch('chatbot_manage.php?action=recent_inquiries')
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        displayInquiries(data.inquiries);
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    document.getElementById('inquiriesTableBody').innerHTML = '<tr><td colspan="4" class="text-center text-danger">Error loading inquiries</td></tr>';
                });
        }
        
        function displayInquiries(inquiries) {
            const tbody = document.getElementById('inquiriesTableBody');
            
            if (inquiries.length === 0) {
                tbody.innerHTML = '<tr><td colspan="4" class="text-center">No student inquiries yet.</td></tr>';
                return;
            }
            
            tbody.innerHTML = '';
            inquiries.forEach(inquiry => {
                const row = document.createElement('tr');
                const createdDate = new Date(inquiry.created_at).toLocaleString();
                
                row.innerHTML = `
                    <td>
                        <strong>${escapeHtml(inquiry.student_id)}</strong>
                        <br><small>${escapeHtml(inquiry.first_name + ' ' + inquiry.last_name)}</small>
                    </td>
                    <td>${escapeHtml(inquiry.question)}</td>
                    <td><small>${escapeHtml((inquiry.answer || 'N/A').substring(0, 100))}${inquiry.answer && inquiry.answer.length > 100 ? '...' : ''}</small></td>
                    <td><small>${createdDate}</small></td>
                `;
                tbody.appendChild(row);
            });
        }
        
        // FAQ Form submission
        document.addEventListener('DOMContentLoaded', function() {
            const faqForm = document.getElementById('faqForm');
            if (faqForm) {
                faqForm.addEventListener('submit', function(e) {
                    e.preventDefault();
                    
                    const formData = new FormData(this);
                    const faqId = document.getElementById('faq_id').value;
                    
                    if (faqId) {
                        formData.append('action', 'update');
                    } else {
                        formData.append('action', 'add');
                    }
                    
                    fetch('chatbot_manage.php', {
                        method: 'POST',
                        body: formData
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            alert(data.message);
                            bootstrap.Modal.getInstance(document.getElementById('faqModal')).hide();
                            loadChatbotFAQs();
                            loadChatbotStatistics();
                        } else {
                            alert('Error: ' + data.message);
                        }
                    })
                    .catch(error => {
                        console.error('Error:', error);
                        alert('Error saving FAQ');
                    });
                });
            }
        });
        
        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }
        
        // Update showSection to load chatbot data
        const originalShowSection = showSection;
        showSection = function(sectionId) {
            originalShowSection(sectionId);
            
            // Load chatbot FAQs if viewing chatbot section
            if (sectionId === 'chatbot') {
                loadChatbotFAQs();
                loadChatbotStatistics();
                loadRecentInquiries();
            }
        };
        
        // Next Semester Enrollment Review Function
        function reviewNextSemesterEnrollment(requestId, studentName) {
            window.location.href = `review_next_semester.php?request_id=${requestId}`;
        }
    </script>
    
    <?php inject_session_js(); ?>
</body>
</html>
