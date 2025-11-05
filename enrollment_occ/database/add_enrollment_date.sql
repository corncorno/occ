-- Add enrollment_date field to enrolled_students table
-- This field will store the scheduled enrollment date for students

ALTER TABLE enrolled_students 
ADD COLUMN enrollment_date DATE NULL AFTER enrolled_date;

-- Add index for better performance when querying by enrollment date
CREATE INDEX idx_enrollment_date ON enrolled_students(enrollment_date);
