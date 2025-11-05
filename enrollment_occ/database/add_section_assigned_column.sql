-- Add section_assigned column to existing enrollment_verification table
-- Run this script if the table already exists

ALTER TABLE enrollment_verification 
ADD COLUMN section_assigned BOOLEAN DEFAULT FALSE AFTER medical_assessment_verified;

-- Update any existing records to have the new column
UPDATE enrollment_verification 
SET section_assigned = FALSE 
WHERE section_assigned IS NULL;
