-- Create table for enrollment verification progress
CREATE TABLE IF NOT EXISTS enrollment_verification (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    pre_registration_completed BOOLEAN DEFAULT FALSE,
    admissions_visit_completed BOOLEAN DEFAULT FALSE,
    interview_completed BOOLEAN DEFAULT FALSE,
    academic_requirements_verified BOOLEAN DEFAULT FALSE,
    library_requirement_verified BOOLEAN DEFAULT FALSE,
    medical_assessment_verified BOOLEAN DEFAULT FALSE,
    section_assigned BOOLEAN DEFAULT FALSE,
    cor_ready BOOLEAN DEFAULT FALSE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    UNIQUE KEY unique_user_verification (user_id)
);

-- Add index for better performance
CREATE INDEX idx_verification_user_id ON enrollment_verification(user_id);
