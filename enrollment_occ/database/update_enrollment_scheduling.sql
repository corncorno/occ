-- Update script for enrollment scheduling feature
-- Run this script to add the enrollment_date field to the enrolled_students table

-- Check if the column already exists before adding it
SET @sql = (SELECT IF(
    (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS 
     WHERE TABLE_SCHEMA = DATABASE() 
     AND TABLE_NAME = 'enrolled_students' 
     AND COLUMN_NAME = 'enrollment_date') > 0,
    'SELECT "enrollment_date column already exists" as message',
    'ALTER TABLE enrolled_students ADD COLUMN enrollment_date DATE NULL AFTER enrolled_date'
));

PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Add index for better performance
CREATE INDEX IF NOT EXISTS idx_enrollment_date ON enrolled_students(enrollment_date);

-- Show the updated table structure
DESCRIBE enrolled_students;
