# Quick Setup Guide: Grading & Next Semester Enrollment System

## Step-by-Step Installation

### Step 1: Run Database Script

**Option A: Using phpMyAdmin (Recommended for XAMPP)**

1. Open your browser and go to: `http://localhost/phpmyadmin`
2. Login (usually no password for local XAMPP)
3. Click on `enrollment_occ` database in the left sidebar
4. Click the "SQL" tab at the top
5. Copy the entire contents of `database/create_grading_system.sql`
6. Paste into the SQL query box
7. Click "Go" button at the bottom right
8. Wait for success message

**Option B: Using Command Line**

```bash
# Navigate to your project directory
cd C:\xampp\htdocs\enrollment_occ

# Run the SQL script
mysql -u root enrollment_occ < database/create_grading_system.sql
```

### Step 2: Verify Installation

Run this SQL query in phpMyAdmin to check if tables were created:

```sql
SHOW TABLES LIKE '%grade%';
SHOW TABLES LIKE '%next_semester%';
SHOW TABLES LIKE '%prerequisite%';
```

You should see:
- student_grades
- grade_scale
- subject_prerequisites
- next_semester_enrollments
- next_semester_subject_selections

### Step 3: Check Grade Scale Data

Run this query to verify the grade scale was populated:

```sql
SELECT * FROM grade_scale ORDER BY grade_numeric;
```

You should see 12 rows with grades from 1.00 to 5.00.

### Step 4: Test Admin Access

1. Login to admin dashboard: `http://localhost/enrollment_occ/admin/dashboard.php`
2. You should see new menu items:
   - **Student Grading** (link in sidebar)
   - **Next Semester Enrollments** (link in sidebar)

### Step 5: Test Student Access (for enrolled students only)

1. Login as an enrolled student
2. You should see "Quick Actions" section with:
   - View My Grades
   - Enroll for Next Semester
   - My Subjects

### Step 6: Setup Prerequisites (Optional but Recommended)

1. Go to: `http://localhost/enrollment_occ/admin/manage_prerequisites.php`
2. Click "Add Prerequisite"
3. Set up subject prerequisites based on your curriculum

Example:
- Subject: MATH 102 (Calculus II)
- Prerequisite: MATH 101 (Calculus I)
- Minimum Grade: 3.00

---

## Quick Test Procedure

### Test 1: Enter Grades

1. Go to Admin Dashboard → Student Grading
2. Click "Enter/View Grades" for any enrolled student
3. Enter a grade (e.g., 1.50)
4. Click "Verify" button
5. Grade should turn green and show "Verified"

### Test 2: View Grades as Student

1. Logout from admin
2. Login as that student
3. Click "View My Grades"
4. You should see the verified grade

### Test 3: Enroll for Next Semester

1. As student, click "Enroll for Next Semester"
2. Select academic year and semester
3. Choose subjects (some may be blocked by prerequisites)
4. Click "Submit Enrollment Request"
5. Should redirect to dashboard with "pending" message

### Test 4: Review Enrollment Request

1. Logout from student
2. Login as admin
3. Go to "Next Semester Enrollments"
4. Click "Review" on the request
5. Check grades and prerequisites
6. Click "Approve Enrollment"

---

## Troubleshooting

### Problem: SQL script fails

**Solution:**
- Make sure you're running it on the `enrollment_occ` database
- Check if tables already exist (might need to drop them first)
- Look for error messages in phpMyAdmin

### Problem: Menu items don't appear

**Solution:**
- Clear browser cache (Ctrl+Shift+Delete)
- Hard refresh the page (Ctrl+F5)
- Check if files were uploaded correctly

### Problem: "No grades available" for student

**Solution:**
- Make sure student is enrolled (enrollment_status = 'enrolled')
- Grades must be "verified" by admin to be visible
- Check if student has any verified grades in database

### Problem: Can't enter grades for student

**Solution:**
- Student must be enrolled in sections
- Student must have active section_enrollments
- Check if subjects exist in the database

---

## Database Cleanup (If Needed)

If you need to start fresh, run these commands:

```sql
-- Drop tables (careful - this deletes all data!)
DROP TABLE IF EXISTS next_semester_subject_selections;
DROP TABLE IF EXISTS next_semester_enrollments;
DROP TABLE IF EXISTS subject_prerequisites;
DROP TABLE IF EXISTS student_grades;
DROP TABLE IF EXISTS grade_scale;
```

Then re-run the setup from Step 1.

---

## Sample Data for Testing

### Add a Test Prerequisite:

```sql
-- Assuming you have subjects with IDs 1 and 2
INSERT INTO subject_prerequisites (subject_id, prerequisite_subject_id, minimum_grade)
VALUES (2, 1, 3.00);
```

### Add Sample Grades:

```sql
-- Replace USER_ID with actual student user ID
-- Replace SUBJECT_ID with actual subject ID
INSERT INTO student_grades (user_id, subject_id, academic_year, semester, grade, grade_letter, status)
VALUES 
(USER_ID, SUBJECT_ID, 'AY 2024-2025', 'First Semester', 1.50, 'B+', 'verified'),
(USER_ID, SUBJECT_ID+1, 'AY 2024-2025', 'First Semester', 2.00, 'B-', 'verified');
```

---

## Next Steps After Setup

1. **Configure Prerequisites**
   - Define all subject prerequisite relationships
   - Set appropriate minimum grades

2. **Enter Historical Grades**
   - Input grades for current enrolled students
   - Verify all grades

3. **Enable Next Semester Enrollment**
   - Announce to students that they can enroll
   - Set deadlines for enrollment requests

4. **Train Staff**
   - Show admins how to enter grades
   - Demonstrate the review process
   - Explain prerequisite management

---

## File Checklist

Make sure these files exist in your project:

**Database:**
- ✅ `database/create_grading_system.sql`

**Admin Files:**
- ✅ `admin/student_grading.php`
- ✅ `admin/get_student_grades.php`
- ✅ `admin/save_student_grade.php`
- ✅ `admin/verify_student_grade.php`
- ✅ `admin/manage_prerequisites.php`
- ✅ `admin/review_next_semester.php`
- ✅ `admin/dashboard.php` (updated)

**Student Files:**
- ✅ `student/view_grades.php`
- ✅ `student/enroll_next_semester.php`
- ✅ `student/dashboard.php` (updated)

**Documentation:**
- ✅ `GRADING_AND_NEXT_SEMESTER_ENROLLMENT_SYSTEM.md`
- ✅ `SETUP_GRADING_SYSTEM.md`

---

## Support

If you encounter issues:
1. Check error logs: `C:\xampp\apache\logs\error.log`
2. Enable PHP error display in your php.ini
3. Check database connection in `config/database.php`
4. Verify all files were uploaded correctly

---

**Setup Complete!** 🎉

Your grading and next semester enrollment system is now ready to use.


