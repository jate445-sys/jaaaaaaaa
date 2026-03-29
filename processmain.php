<?php
session_start();
require_once 'connect.php';
mysqli_set_charset($connect, 'utf8');

function safe_redirect(string $path): string {
  $path = trim($path);
  if ($path === '' || preg_match('/^(https?:)?\/\//i', $path) || str_contains($path, "\n") || str_contains($path, "\r")) {
    return 'index.php';
  }
  return $path;
}

if (!isset($_POST['email_account'], $_POST['password_account'])) {
  header('Location: login.php');
  exit;
}

$email = trim($_POST['email_account']);
$pass = trim($_POST['password_account']);
$redirect = safe_redirect($_POST['redirect'] ?? 'index.php');

$stmt = mysqli_prepare($connect, 'SELECT account_id, full_name, email, password_account, salt FROM customeraccount WHERE email = ? LIMIT 1');
if (!$stmt) {
  die('Prepare failed: ' . mysqli_error($connect));
}

mysqli_stmt_bind_param($stmt, 's', $email);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);

if (!$result || mysqli_num_rows($result) !== 1) {
  echo "<script>alert('อีเมลหรือรหัสผ่านไม่ถูกต้อง');window.location.href='login.php';</script>";
  exit;
}

$row = mysqli_fetch_assoc($result);
$hash = $row['password_account'] ?? '';
$salt = $row['salt'] ?? '';
$check = $pass . $salt;

if (password_verify($check, $hash)) {
  $_SESSION['account_id'] = (int)$row['account_id'];
  $_SESSION['full_name'] = $row['full_name'];
  $_SESSION['email_account'] = $row['email'];

  echo "<script>
    alert('เข้าสู่ระบบสำเร็จ');
    window.location.href = '" . addslashes($redirect) . "';
  </script>";
  exit;
}

echo "<script>alert('อีเมลหรือรหัสผ่านไม่ถูกต้อง');window.location.href='login.php';</script>";
exit;
?>
