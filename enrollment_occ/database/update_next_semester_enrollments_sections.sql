-- Add columns for section selection in next semester enrollments
-- Run this SQL to update the next_semester_enrollments table

ALTER TABLE `next_semester_enrollments` 
ADD COLUMN `selected_section_id` INT NULL AFTER `current_year_level`,
ADD COLUMN `preferred_schedule` VARCHAR(50) NULL AFTER `selected_section_id`,
ADD FOREIGN KEY (`selected_section_id`) REFERENCES `sections`(`id`) ON DELETE SET NULL;

