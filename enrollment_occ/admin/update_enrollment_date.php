<?php
require_once '../config/database.php';
require_once '../config/session_helper.php';

if (!isLoggedIn() || !isAdmin()) {
	redirect('public/login.php');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
	redirect('admin/dashboard.php');
}

$user_id = $_POST['user_id'] ?? null;
$enrollment_date = $_POST['enrollment_date'] ?? null;

if (!$user_id || !$enrollment_date) {
	$_SESSION['message'] = 'Missing required fields.';
	redirect('admin/dashboard.php');
}

try {
	$conn = (new Database())->getConnection();

	// Does an enrolled_students row exist?
	$check = $conn->prepare("SELECT id FROM enrolled_students WHERE user_id = :user_id");
	$check->bindParam(':user_id', $user_id);
	$check->execute();
	$existing = $check->fetch();

    if ($existing) {
		$upd = $conn->prepare("UPDATE enrolled_students SET enrollment_date = :d WHERE user_id = :user_id");
		$upd->bindParam(':d', $enrollment_date);
		$upd->bindParam(':user_id', $user_id);
		$upd->execute();
	} else {
        // fetch required user fields to satisfy unique/not-null constraints
        $u = $conn->prepare("SELECT student_id, first_name, last_name, email, phone FROM users WHERE id = :user_id");
        $u->bindParam(':user_id', $user_id);
        $u->execute();
        $user = $u->fetch(PDO::FETCH_ASSOC);

        if (!$user || empty($user['student_id'])) {
            throw new Exception('Student ID missing for user.');
        }

        $ins = $conn->prepare(
            "INSERT INTO enrolled_students (user_id, student_id, first_name, last_name, email, phone, enrollment_date, enrolled_date)
             VALUES (:user_id, :student_id, :first_name, :last_name, :email, :phone, :d, NOW())"
        );
        $ins->bindParam(':user_id', $user_id);
        $ins->bindParam(':student_id', $user['student_id']);
        $ins->bindParam(':first_name', $user['first_name']);
        $ins->bindParam(':last_name', $user['last_name']);
        $ins->bindParam(':email', $user['email']);
        $ins->bindParam(':phone', $user['phone']);
        $ins->bindParam(':d', $enrollment_date);
        $ins->execute();
	}

	$_SESSION['message'] = 'Enrollment date saved.';
} catch (Exception $e) {
	$_SESSION['message'] = 'Error: ' . $e->getMessage();
}

redirect('admin/dashboard.php');
