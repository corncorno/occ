-- Optimized Grading System Tables for Continuing Students Enrollment
-- Uses existing tables: curriculum (as subjects), users, enrolled_students, sections

-- 1. Student Grades Table (links to existing curriculum table)
CREATE TABLE IF NOT EXISTS `student_grades` (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    curriculum_id INT NOT NULL COMMENT 'References curriculum table for subjects',
    academic_year VARCHAR(20) NOT NULL,
    semester VARCHAR(20) NOT NULL,
    grade DECIMAL(3,2) DEFAULT NULL COMMENT 'Numeric grade (e.g., 1.00, 1.25, 2.50, 5.00)',
    grade_letter VARCHAR(5) DEFAULT NULL COMMENT 'Letter grade (e.g., A, B+, C, INC, F)',
    status ENUM('pending', 'verified', 'finalized') DEFAULT 'pending',
    remarks TEXT DEFAULT NULL,
    verified_by INT DEFAULT NULL COMMENT 'Admin user ID who verified',
    verified_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (curriculum_id) REFERENCES curriculum(id) ON DELETE CASCADE,
    FOREIGN KEY (verified_by) REFERENCES admins(id) ON DELETE SET NULL,
    UNIQUE KEY unique_student_subject_term (user_id, curriculum_id, academic_year, semester)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 2. Subject Prerequisites Table (using curriculum table)
-- Note: curriculum table already has pre_requisites column but as TEXT
-- This table provides structured prerequisite relationships
CREATE TABLE IF NOT EXISTS `subject_prerequisites` (
    id INT AUTO_INCREMENT PRIMARY KEY,
    curriculum_id INT NOT NULL COMMENT 'The subject that requires prerequisites',
    prerequisite_curriculum_id INT NOT NULL COMMENT 'The prerequisite subject',
    minimum_grade DECIMAL(3,2) DEFAULT 3.00 COMMENT 'Minimum passing grade (e.g., 3.00)',
    is_required BOOLEAN DEFAULT TRUE COMMENT 'Whether this prerequisite is mandatory',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (curriculum_id) REFERENCES curriculum(id) ON DELETE CASCADE,
    FOREIGN KEY (prerequisite_curriculum_id) REFERENCES curriculum(id) ON DELETE CASCADE,
    UNIQUE KEY unique_prerequisite (curriculum_id, prerequisite_curriculum_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 3. Next Semester Enrollment Requests Table
CREATE TABLE IF NOT EXISTS `next_semester_enrollments` (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    target_academic_year VARCHAR(20) NOT NULL,
    target_semester VARCHAR(20) NOT NULL,
    current_year_level VARCHAR(20) NOT NULL,
    request_status ENUM('pending', 'under_review', 'approved', 'rejected') DEFAULT 'pending',
    grades_verified BOOLEAN DEFAULT FALSE,
    prerequisites_checked BOOLEAN DEFAULT FALSE,
    clearance_verified BOOLEAN DEFAULT FALSE,
    payment_verified BOOLEAN DEFAULT FALSE,
    schedule_generated BOOLEAN DEFAULT FALSE,
    enrollment_date DATE DEFAULT NULL,
    rejection_reason TEXT DEFAULT NULL,
    processed_by INT DEFAULT NULL COMMENT 'Admin user ID',
    processed_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (processed_by) REFERENCES admins(id) ON DELETE SET NULL,
    UNIQUE KEY unique_enrollment_request (user_id, target_academic_year, target_semester)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 4. Next Semester Subject Selections Table (using curriculum)
CREATE TABLE IF NOT EXISTS `next_semester_subject_selections` (
    id INT AUTO_INCREMENT PRIMARY KEY,
    enrollment_request_id INT NOT NULL,
    curriculum_id INT NOT NULL COMMENT 'References curriculum table',
    section_id INT DEFAULT NULL,
    prerequisite_met BOOLEAN DEFAULT FALSE,
    prerequisite_grade DECIMAL(3,2) DEFAULT NULL,
    status ENUM('pending', 'approved', 'rejected') DEFAULT 'pending',
    rejection_reason TEXT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (enrollment_request_id) REFERENCES next_semester_enrollments(id) ON DELETE CASCADE,
    FOREIGN KEY (curriculum_id) REFERENCES curriculum(id) ON DELETE CASCADE,
    FOREIGN KEY (section_id) REFERENCES sections(id) ON DELETE SET NULL,
    UNIQUE KEY unique_subject_selection (enrollment_request_id, curriculum_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 5. Grade Scale Reference Table
CREATE TABLE IF NOT EXISTS `grade_scale` (
    id INT AUTO_INCREMENT PRIMARY KEY,
    grade_numeric DECIMAL(3,2) NOT NULL,
    grade_letter VARCHAR(5) NOT NULL,
    grade_description VARCHAR(50) NOT NULL,
    is_passing BOOLEAN DEFAULT TRUE,
    equivalent_percentage_min DECIMAL(5,2) DEFAULT NULL,
    equivalent_percentage_max DECIMAL(5,2) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Insert standard Philippine grading scale
INSERT INTO grade_scale (grade_numeric, grade_letter, grade_description, is_passing, equivalent_percentage_min, equivalent_percentage_max) VALUES
(1.00, 'A', 'Excellent', TRUE, 97.00, 100.00),
(1.25, 'A-', 'Excellent', TRUE, 94.00, 96.99),
(1.50, 'B+', 'Very Good', TRUE, 91.00, 93.99),
(1.75, 'B', 'Very Good', TRUE, 88.00, 90.99),
(2.00, 'B-', 'Good', TRUE, 85.00, 87.99),
(2.25, 'C+', 'Good', TRUE, 82.00, 84.99),
(2.50, 'C', 'Satisfactory', TRUE, 79.00, 81.99),
(2.75, 'C-', 'Satisfactory', TRUE, 76.00, 78.99),
(3.00, 'D', 'Passing', TRUE, 75.00, 75.99),
(4.00, 'F', 'Failed', FALSE, 0.00, 74.99),
(5.00, 'INC', 'Incomplete', FALSE, NULL, NULL),
(0.00, 'W', 'Withdrawn', FALSE, NULL, NULL);

-- Create indexes for better performance
CREATE INDEX idx_student_grades_user ON student_grades(user_id);
CREATE INDEX idx_student_grades_curriculum ON student_grades(curriculum_id);
CREATE INDEX idx_student_grades_status ON student_grades(status);
CREATE INDEX idx_prerequisites_curriculum ON subject_prerequisites(curriculum_id);
CREATE INDEX idx_next_semester_user ON next_semester_enrollments(user_id);
CREATE INDEX idx_next_semester_status ON next_semester_enrollments(request_status);

