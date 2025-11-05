# Grading and Next Semester Enrollment System

## Overview
This comprehensive system allows administrators to manage student grades and enables continuing students to enroll for the next semester. It includes prerequisite checking to ensure students meet requirements for advanced subjects.

---

## Key Features

### For Administrators:
1. **Student Grading System**
   - Input and verify grades for all enrolled students
   - Track grade status (pending, verified, finalized)
   - View grade statistics for each student
   - Support for Philippine grading scale (1.00 - 5.00)

2. **Prerequisite Management**
   - Define subject prerequisites
   - Set minimum grade requirements
   - Automatic eligibility checking

3. **Next Semester Enrollment Review**
   - Review student enrollment requests
   - Check prerequisite compliance
   - Approve or reject enrollments
   - View student's complete academic history

### For Students:
1. **View Grades**
   - See verified grades by semester
   - GPA calculation per term
   - Color-coded grade display

2. **Enroll for Next Semester**
   - Select subjects for next level
   - Automatic prerequisite checking
   - Real-time eligibility feedback
   - Submit enrollment requests

---

## Database Schema

### 1. `student_grades`
Stores all student grades with verification status.

```sql
CREATE TABLE `student_grades` (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    subject_id INT NOT NULL,
    academic_year VARCHAR(20) NOT NULL,
    semester VARCHAR(20) NOT NULL,
    grade DECIMAL(3,2) DEFAULT NULL,
    grade_letter VARCHAR(5) DEFAULT NULL,
    status ENUM('pending', 'verified', 'finalized') DEFAULT 'pending',
    remarks TEXT DEFAULT NULL,
    verified_by INT DEFAULT NULL,
    verified_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);
```

### 2. `subject_prerequisites`
Defines prerequisite relationships between subjects.

```sql
CREATE TABLE `subject_prerequisites` (
    id INT AUTO_INCREMENT PRIMARY KEY,
    subject_id INT NOT NULL,
    prerequisite_subject_id INT NOT NULL,
    minimum_grade DECIMAL(3,2) DEFAULT 3.00,
    is_required BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
```

### 3. `next_semester_enrollments`
Tracks enrollment requests for the next semester.

```sql
CREATE TABLE `next_semester_enrollments` (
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
    processed_by INT DEFAULT NULL,
    processed_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
```

### 4. `next_semester_subject_selections`
Stores subject selections for enrollment requests.

```sql
CREATE TABLE `next_semester_subject_selections` (
    id INT AUTO_INCREMENT PRIMARY KEY,
    enrollment_request_id INT NOT NULL,
    subject_id INT NOT NULL,
    section_id INT DEFAULT NULL,
    prerequisite_met BOOLEAN DEFAULT FALSE,
    prerequisite_grade DECIMAL(3,2) DEFAULT NULL,
    status ENUM('pending', 'approved', 'rejected') DEFAULT 'pending',
    rejection_reason TEXT DEFAULT NULL
);
```

### 5. `grade_scale`
Reference table for Philippine grading system.

```sql
CREATE TABLE `grade_scale` (
    id INT AUTO_INCREMENT PRIMARY KEY,
    grade_numeric DECIMAL(3,2) NOT NULL,
    grade_letter VARCHAR(5) NOT NULL,
    grade_description VARCHAR(50) NOT NULL,
    is_passing BOOLEAN DEFAULT TRUE,
    equivalent_percentage_min DECIMAL(5,2) DEFAULT NULL,
    equivalent_percentage_max DECIMAL(5,2) DEFAULT NULL
);
```

---

## Installation

### Step 1: Run Database Scripts

Execute the following SQL scripts in order:

```bash
mysql -u root -p enrollment_occ < database/create_grading_system.sql
```

Or import via phpMyAdmin:
1. Open phpMyAdmin
2. Select `enrollment_occ` database
3. Click "Import"
4. Select `database/create_grading_system.sql`
5. Click "Go"

### Step 2: Verify Tables Created

Check that all tables exist:
- student_grades
- subject_prerequisites
- next_semester_enrollments
- next_semester_subject_selections
- grade_scale

### Step 3: Add Prerequisites (Optional)

Use the admin interface to define subject prerequisites:
1. Login as admin
2. Go to "Manage Prerequisites" (separate page)
3. Add prerequisite relationships

---

## Admin Workflows

### Workflow 1: Enter and Verify Grades

1. **Navigate to Student Grading**
   - Login to admin dashboard
   - Click "Student Grading" in the sidebar

2. **Select Student**
   - Browse enrolled students
   - Click "Enter/View Grades"

3. **Enter Grades**
   - Input numeric grades (0.00 - 5.00)
   - Grades auto-save as "pending"

4. **Verify Grades**
   - Click "Verify" button for each grade
   - Verified grades are visible to students
   - Can unverify to make corrections

**Grade Scale:**
- 1.00 - 1.25: Excellent (A/A-)
- 1.50 - 1.75: Very Good (B+/B)
- 2.00 - 2.25: Good (B-/C+)
- 2.50 - 2.75: Satisfactory (C/C-)
- 3.00: Passing (D)
- 4.00: Failed (F)
- 5.00: Incomplete (INC)

### Workflow 2: Manage Prerequisites

1. **Navigate to Prerequisites**
   - Go to `admin/manage_prerequisites.php`

2. **Add Prerequisite**
   - Click "Add Prerequisite"
   - Select subject
   - Select prerequisite subject
   - Set minimum grade requirement
   - Save

3. **View/Delete Prerequisites**
   - See all prerequisite relationships
   - Delete if no longer needed

### Workflow 3: Review Next Semester Enrollments

1. **Navigate to Next Semester Enrollments**
   - Admin dashboard → "Next Semester Enrollments"

2. **Review Request**
   - Click "Review" on pending requests
   - View student information
   - Check current grades
   - Verify prerequisite compliance

3. **Make Decision**
   - **Approve**: Student can proceed with enrollment
   - **Reject**: Provide reason for rejection

4. **Automatic Checks**
   - System highlights subjects with unmet prerequisites
   - Shows student's grades for prerequisite courses
   - Calculates total units

---

## Student Workflows

### Workflow 1: View Grades

1. **Navigate to Grades**
   - Student dashboard → "View My Grades"

2. **View Grade History**
   - Grades grouped by academic year and semester
   - See letter grades and numeric values
   - GPA calculated per term
   - Color-coded by performance

**Grade Colors:**
- Green: Excellent (≤1.50)
- Blue: Good (1.51-2.50)
- Yellow: Passing (2.51-3.00)
- Red: Failed (>3.00)

### Workflow 2: Enroll for Next Semester

1. **Check Eligibility**
   - Must be enrolled student
   - Must have verified grades
   - Must complete current semester

2. **Navigate to Enrollment**
   - Student dashboard → "Enroll for Next Semester"

3. **Select Academic Term**
   - Choose academic year
   - Choose semester (First/Second/Summer)

4. **Select Subjects**
   - View available subjects for next level
   - System shows prerequisite requirements
   - Cannot select subjects with unmet prerequisites
   - See warning messages for ineligible subjects

5. **Submit Request**
   - Review selected subjects
   - Submit enrollment request
   - Wait for admin approval

6. **Track Status**
   - Dashboard shows pending request status
   - Cannot submit new request while one is pending

---

## File Structure

### Admin Files

```
admin/
├── student_grading.php           # Main grading interface
├── get_student_grades.php        # API: Fetch student grades
├── save_student_grade.php        # API: Save grade
├── verify_student_grade.php      # API: Verify/unverify grade
├── manage_prerequisites.php      # Prerequisite management
├── review_next_semester.php      # Review enrollment requests
└── dashboard.php                 # Updated with new sections
```

### Student Files

```
student/
├── view_grades.php               # View grades interface
├── enroll_next_semester.php      # Next semester enrollment
└── dashboard.php                 # Updated with quick actions
```

### Database Files

```
database/
├── create_grading_system.sql     # Complete schema
└── add_section_assigned_column.sql
```

---

## API Endpoints

### Admin Endpoints

#### 1. Get Student Grades
**URL:** `admin/get_student_grades.php?user_id={id}`  
**Method:** GET  
**Response:**
```json
{
  "success": true,
  "subjects": [...],
  "grades": [...]
}
```

#### 2. Save Student Grade
**URL:** `admin/save_student_grade.php`  
**Method:** POST  
**Parameters:**
- user_id
- subject_id
- academic_year
- semester
- grade
- grade_id (optional, for updates)

#### 3. Verify Grade
**URL:** `admin/verify_student_grade.php`  
**Method:** POST  
**Parameters:**
- grade_id
- action (verify/unverify)

---

## Business Rules

### Grading Rules
1. Grades must be between 0.00 and 5.00
2. Only verified grades are visible to students
3. Admins can unverify grades to make corrections
4. Grade scale follows Philippine standard

### Prerequisite Rules
1. Students must pass prerequisite with minimum grade
2. Default passing grade is 3.00
3. Admins can set custom minimum grades per prerequisite
4. System prevents enrollment in subjects with unmet prerequisites

### Enrollment Rules
1. Students must have at least one verified grade
2. Only enrolled students can enroll for next semester
3. Only one pending request allowed at a time
4. Admin must review and approve all requests
5. System automatically checks year level progression

---

## UI Features

### Admin Interface
- **Grading Dashboard:**
  - Filter students (all/pending/verified)
  - Quick grade entry with auto-save
  - Bulk verification options
  - Grade statistics

- **Review Interface:**
  - Complete student profile
  - Academic history view
  - Prerequisite compliance indicators
  - One-click approve/reject

### Student Interface
- **Grades View:**
  - Semester-by-semester breakdown
  - GPA per term
  - Color-coded performance
  - Print-friendly layout

- **Enrollment Interface:**
  - Visual subject selection
  - Real-time eligibility checking
  - Prerequisite warnings
  - Unit counting

---

## Security Features

1. **Authentication**
   - All pages check login status
   - Role-based access (admin/student)

2. **Authorization**
   - Students can only view own data
   - Admins have full access

3. **Data Validation**
   - Grade range validation
   - SQL injection prevention
   - XSS protection

4. **Audit Trail**
   - Track who verified grades
   - Record approval/rejection actions
   - Timestamp all changes

---

## Integration with Existing System

### Enrollment Verification
- Section assignment still required before enrollment
- Grading system works alongside existing enrollment flow
- No changes to pending student workflow

### Distinction Between Flows

**Pending Students (Freshmen):**
- Online registration
- Document verification
- Section assignment
- Enrollment verification (8 steps)
- Final enrollment

**Continuing Students:**
- View current grades
- Select next semester subjects
- Prerequisite checking
- Admin review and approval
- Section assignment (by admin)

---

## Troubleshooting

### Common Issues

**Issue:** Grade not saving  
**Solution:** Check database connection, verify grade is valid number

**Issue:** Student can't see grades  
**Solution:** Ensure grades are "verified" by admin

**Issue:** Prerequisite not blocking enrollment  
**Solution:** Check prerequisite is properly defined in system

**Issue:** Can't submit enrollment request  
**Solution:** Verify student has verified grades and no pending request

---

## Future Enhancements

1. **Email Notifications**
   - Notify students when grades are available
   - Alert students of enrollment approval/rejection

2. **Auto-Enrollment**
   - Automatically create sections based on demands
   - Auto-assign students to sections

3. **Grade Appeals**
   - Allow students to request grade reviews
   - Admin workflow for handling appeals

4. **Advanced Prerequisites**
   - Co-requisites (must take together)
   - Alternative prerequisites (OR logic)
   - Program-specific prerequisites

5. **Academic Analytics**
   - Student performance trends
   - Failure rate analysis
   - Subject difficulty metrics

---

## Support and Maintenance

### Regular Maintenance Tasks

1. **Semester Rollover**
   - Archive previous semester data
   - Create new academic year/semester options
   - Clear old pending requests

2. **Grade Finalization**
   - Mark all verified grades as "finalized" at semester end
   - Lock finalized grades from editing

3. **Prerequisite Updates**
   - Review and update prerequisites annually
   - Remove obsolete subjects

### Backup Recommendations

- Daily database backups
- Weekly full system backups
- Test restore procedures monthly

---

## Contact and Documentation

For technical support or questions:
- Refer to inline code comments
- Check database schema documentation
- Review API endpoint specifications

---

**Version:** 1.0  
**Last Updated:** October 2024  
**Status:** Production Ready


