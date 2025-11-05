# Optimized Grading System Using Existing Database Structure

## Overview
This implementation leverages your existing database tables to avoid redundancy:
- **`curriculum`** table = subjects/courses
- **`section_schedules`** = links sections to curriculum items
- **`enrolled_students`** = existing enrollment records
- **`users`** = student records
- **`admins`** = admin users

## New Tables Added (Only 5)

### 1. `student_grades`
Links to existing `curriculum` table for subject information.

```sql
CREATE TABLE `student_grades` (
    id INT PRIMARY KEY,
    user_id INT,              -- FK to users
    curriculum_id INT,        -- FK to curriculum (your subjects)
    academic_year VARCHAR(20),
    semester VARCHAR(20),
    grade DECIMAL(3,2),
    grade_letter VARCHAR(5),
    status ENUM('pending', 'verified', 'finalized'),
    verified_by INT,          -- FK to admins
    verified_at TIMESTAMP
)
```

### 2. `subject_prerequisites`
Structured prerequisite relationships (supplements curriculum.pre_requisites).

```sql
CREATE TABLE `subject_prerequisites` (
    id INT PRIMARY KEY,
    curriculum_id INT,              -- FK to curriculum
    prerequisite_curriculum_id INT, -- FK to curriculum
    minimum_grade DECIMAL(3,2)
)
```

### 3. `next_semester_enrollments`
Enrollment requests from continuing students.

```sql
CREATE TABLE `next_semester_enrollments` (
    id INT PRIMARY KEY,
    user_id INT,                    -- FK to users
    target_academic_year VARCHAR(20),
    target_semester VARCHAR(20),
    current_year_level VARCHAR(20),
    request_status ENUM('pending','approved','rejected'),
    processed_by INT                -- FK to admins
)
```

### 4. `next_semester_subject_selections`
Subject selections for enrollment requests.

```sql
CREATE TABLE `next_semester_subject_selections` (
    id INT PRIMARY KEY,
    enrollment_request_id INT,      -- FK to next_semester_enrollments
    curriculum_id INT,              -- FK to curriculum
    section_id INT,                 -- FK to sections (optional)
    prerequisite_met BOOLEAN
)
```

### 5. `grade_scale`
Reference table for grading system.

```sql
CREATE TABLE `grade_scale` (
    id INT PRIMARY KEY,
    grade_numeric DECIMAL(3,2),
    grade_letter VARCHAR(5),
    grade_description VARCHAR(50),
    is_passing BOOLEAN
)
```

---

## Data Relationships

```
EXISTING TABLES                    NEW TABLES
===============                    ==========

users ─────────────┬──────────► student_grades
                   │                    │
                   │                    ▼
                   │              curriculum (existing)
                   │                    ▲
                   │                    │
                   └──────────► next_semester_enrollments
                                       │
                                       ▼
                                next_semester_subject_selections
                                       │
                                       ▼
                                 sections (existing)

curriculum ◄──────────────────► subject_prerequisites
(existing subjects)

admins ──────────────────────► verified grades & processed enrollments
```

---

## Key Code Changes Required

### 1. Update PHP Files to Use `curriculum` Instead of `subjects`

**Original queries using `subjects`:**
```php
// OLD
$query = "SELECT * FROM subjects WHERE id = :id";
```

**Updated queries using `curriculum`:**
```php
// NEW
$query = "SELECT id, course_code as subject_code, course_name as subject_name, 
          units, year_level, semester 
          FROM curriculum WHERE id = :id";
```

### 2. Field Mapping

| New System Field | Your Database Field | Table |
|-----------------|-------------------|--------|
| subject_id | id | curriculum |
| subject_code | course_code | curriculum |
| subject_name | course_name | curriculum |
| units | units | curriculum |
| year_level | year_level | curriculum |
| semester | semester | curriculum |

### 3. Getting Student's Enrolled Subjects

```php
// Get subjects a student is enrolled in through section_schedules
$query = "SELECT DISTINCT 
          c.id as curriculum_id,
          c.course_code,
          c.course_name,
          c.units,
          ss.section_id,
          s.academic_year,
          s.semester
          FROM section_enrollments se
          JOIN sections s ON se.section_id = s.id
          JOIN section_schedules ss ON s.id = ss.section_id
          JOIN curriculum c ON ss.curriculum_id = c.id
          WHERE se.user_id = :user_id 
          AND se.status = 'active'";
```

---

## Quick Implementation Steps

### Step 1: Run Optimized SQL Script

```bash
# Use the optimized version
mysql -u root enrollment_occ < database/create_grading_system_optimized.sql
```

### Step 2: Update PHP Constants

Create a file `config/grade_config.php`:

```php
<?php
// Map curriculum fields to expected subject fields
define('SUBJECT_TABLE', 'curriculum');
define('SUBJECT_ID_FIELD', 'id');
define('SUBJECT_CODE_FIELD', 'course_code');
define('SUBJECT_NAME_FIELD', 'course_name');
define('SUBJECT_UNITS_FIELD', 'units');
```

### Step 3: Update Admin Grade Entry Query

```php
// admin/get_student_grades.php
$subjects_query = "SELECT DISTINCT 
                   c.id as subject_id,
                   c.course_code as subject_code,
                   c.course_name as subject_name,
                   c.units,
                   s.academic_year,
                   s.semester,
                   s.year_level
                   FROM section_enrollments se
                   JOIN sections s ON se.section_id = s.id
                   JOIN section_schedules ss ON s.id = ss.section_id
                   JOIN curriculum c ON ss.curriculum_id = c.id
                   WHERE se.user_id = :user_id 
                   AND se.status = 'active'
                   ORDER BY s.academic_year DESC, s.semester DESC, c.course_code";
```

### Step 4: Update Student Grade Viewing

```php
// student/view_grades.php
$grades_query = "SELECT sg.*, 
                 c.course_code as subject_code, 
                 c.course_name as subject_name, 
                 c.units,
                 sg.grade, sg.grade_letter, sg.status,
                 gs.grade_description, gs.is_passing
                 FROM student_grades sg
                 JOIN curriculum c ON sg.curriculum_id = c.id
                 LEFT JOIN grade_scale gs ON sg.grade = gs.grade_numeric
                 WHERE sg.user_id = :user_id
                 AND sg.status IN ('verified', 'finalized')
                 ORDER BY sg.academic_year DESC, sg.semester DESC, c.course_code";
```

### Step 5: Update Prerequisite Checking

```php
// student/enroll_next_semester.php
$next_subjects_query = "SELECT c.*, 
                        sp.prerequisite_curriculum_id, 
                        sp.minimum_grade,
                        pc.course_code as prereq_code, 
                        pc.course_name as prereq_name,
                        sg.grade as student_grade
                        FROM curriculum c
                        LEFT JOIN subject_prerequisites sp ON c.id = sp.curriculum_id
                        LEFT JOIN curriculum pc ON sp.prerequisite_curriculum_id = pc.id
                        LEFT JOIN student_grades sg ON pc.id = sg.curriculum_id 
                            AND sg.user_id = :user_id
                        WHERE c.year_level = :next_year_level
                        AND c.program_id = :program_id
                        ORDER BY c.course_code";
```

---

## Benefits of This Approach

1. **No Redundant Tables**: Uses existing `curriculum` table instead of creating new `subjects` table
2. **Leverages Existing Relationships**: Uses `section_schedules` to link sections to curriculum
3. **Maintains Data Integrity**: All subject/course data stays in one place
4. **Easier Maintenance**: No need to sync between multiple subject tables
5. **Uses Existing Enrollment Structure**: Works with your current `enrolled_students` and `section_enrollments`

---

## Migration from Original Design

If you already ran the original SQL, here's how to migrate:

```sql
-- Drop the redundant tables
DROP TABLE IF EXISTS next_semester_subject_selections;
DROP TABLE IF EXISTS subject_prerequisites;
DROP TABLE IF EXISTS student_grades;

-- Then run the optimized version
SOURCE database/create_grading_system_optimized.sql;
```

---

## Sample Data Using Your Structure

```sql
-- Add sample prerequisites (using curriculum IDs)
-- Example: BSE-C102 requires BSE-C101
INSERT INTO subject_prerequisites (curriculum_id, prerequisite_curriculum_id, minimum_grade)
SELECT c1.id, c2.id, 3.00
FROM curriculum c1
JOIN curriculum c2 ON c2.course_code = 'BSE-C101'
WHERE c1.course_code = 'BSE-C102';

-- Add sample grades
INSERT INTO student_grades (user_id, curriculum_id, academic_year, semester, grade, grade_letter, status)
SELECT se.user_id, ss.curriculum_id, 'AY 2024-2025', 'First Semester', 1.50, 'B+', 'verified'
FROM section_enrollments se
JOIN section_schedules ss ON se.section_id = ss.section_id
WHERE se.user_id = 1
LIMIT 5;
```

---

## Summary

Your existing database structure is well-designed. By using:
- `curriculum` as subjects
- `section_schedules` for section-subject links
- `enrolled_students` for enrollment records
- `users` and `admins` for authentication

We only need to add 5 new tables for the grading and next semester enrollment system, making it much more efficient and maintainable!

