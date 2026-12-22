<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

include 'db.php';

$username = $conn->real_escape_string(trim($_POST['username'] ?? ''));
$password = $conn->real_escape_string(trim($_POST['password'] ?? ''));
$role     = $conn->real_escape_string(trim($_POST['role'] ?? ''));

if (!in_array($role, ['owner', 'worker'])) {
    header("Location: index.html?error=1");
    exit;
}

$sql = "SELECT id, username, role FROM users 
        WHERE username = '$username' 
        AND password = '$password' 
        AND role = '$role' 
        LIMIT 1";

$result = $conn->query($sql);

if (!$result) {
    die("SQL Error: " . $conn->error);
}

if ($result->num_rows > 0) {

    $user = $result->fetch_assoc();

    session_start();

    $_SESSION['user_id']  = $user['id'];
    $_SESSION['username'] = $user['username'];
    $_SESSION['role']     = $user['role'];

    if ($role === 'owner') {
        header("Location: dashboard_owner.php");
    } else {
        header("Location: dashboard_worker.php");
    }

    exit;

} else {
    header("Location: index.html?error=1");
    exit;
}
?>