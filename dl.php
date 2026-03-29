<?php
session_start();
require_once 'connect.php';

function h($s){
  return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/* ===== LOGIN ===== */
if(!isset($_SESSION['account_id'])){
  header("Location: login.php?redirect=dl.php");
  exit;
}
$account_id = (int)$_SESSION['account_id'];

/* ===== FETCH DATA ===== */
$stmt = mysqli_prepare($connect,"
SELECT license_id, license_no, license_type, issue_country, expiry_date
FROM `dl(drivver license)`
WHERE account_id=? LIMIT 1
");
mysqli_stmt_bind_param($stmt,"i",$account_id);
mysqli_stmt_execute($stmt);
$res = mysqli_stmt_get_result($stmt);
$existing = mysqli_fetch_assoc($res);

/* ===== INIT ===== */
$errors=[];
$success='';

$license_no = trim($_POST['license_no'] ?? ($existing['license_no'] ?? ''));
$license_type = trim($_POST['license_type'] ?? ($existing['license_type'] ?? ''));
$issue_country = trim($_POST['issue_country'] ?? ($existing['issue_country'] ?? 'ประเทศไทย'));
$expiry_date = trim($_POST['expiry_date'] ?? ($existing['expiry_date'] ?? ''));

/* ===== SUBMIT ===== */
if($_SERVER['REQUEST_METHOD']==='POST'){

  if(!$license_no) $errors[]="กรุณากรอกเลขใบขับขี่";
  if(!$license_type) $errors[]="กรุณากรอกประเภท";
  if(!$issue_country) $errors[]="กรุณากรอกประเทศ";
  if(!$expiry_date) $errors[]="กรุณาเลือกวันหมดอายุ";

  if(empty($errors)){

    if($existing){
      $stmt = mysqli_prepare($connect,"
      UPDATE `dl(drivver license)`
      SET license_no=?, license_type=?, issue_country=?, expiry_date=?
      WHERE account_id=?
      ");
      mysqli_stmt_bind_param($stmt,"ssssi",
        $license_no,$license_type,$issue_country,$expiry_date,$account_id
      );
    }else{
      $stmt = mysqli_prepare($connect,"
      INSERT INTO `dl(drivver license)`
      (license_no,license_type,issue_country,expiry_date,account_id)
      VALUES (?,?,?,?,?)
      ");
      mysqli_stmt_bind_param($stmt,"ssssi",
        $license_no,$license_type,$issue_country,$expiry_date,$account_id
      );
    }

    if(mysqli_stmt_execute($stmt)){
      $success="บันทึกข้อมูลสำเร็จ";
    }else{
      $errors[]="บันทึกไม่สำเร็จ";
    }
  }
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<title>ยืนยันใบขับขี่</title>
<link rel="stylesheet" href="styles.css">
</head>
<body>

<?php include 'header.php'; ?>

<main class="page">
<div class="container">

<div class="card form-card">

<h2>ยืนยันใบขับขี่</h2>

<div class="alert info">
ข้อมูลนี้ใช้สำหรับการจองรถ
</div>

<?php if($success): ?>
<div class="alert success"><?=h($success)?></div>
<?php endif; ?>

<?php if($errors): ?>
<div class="alert error">
<?php foreach($errors as $e): ?>
<div><?=h($e)?></div>
<?php endforeach; ?>
</div>
<?php endif; ?>

<form method="POST">

<div class="form-grid">

<div class="form-group">
<label>เลขใบขับขี่</label>
<input name="license_no" value="<?=h($license_no)?>">
</div>

<div class="form-group">
<label>ประเภท</label>
<input name="license_type" value="<?=h($license_type)?>">
</div>

<div class="form-group">
<label>ประเทศ</label>
<input name="issue_country" value="<?=h($issue_country)?>">
</div>

<div class="form-group">
<label>วันหมดอายุ</label>
<input type="date" name="expiry_date" value="<?=h($expiry_date)?>">
</div>

<div class="form-group" style="grid-column:1/-1;">
<button class="btn-submit">บันทึกข้อมูล</button>
</div>

</div>

</form>

<?php if($existing): ?>
<hr>
<h3>ข้อมูลปัจจุบัน</h3>

<div class="kv">
<div><b>เลข</b><br><?=h($existing['license_no'])?></div>
<div><b>ประเภท</b><br><?=h($existing['license_type'])?></div>
<div><b>ประเทศ</b><br><?=h($existing['issue_country'])?></div>
<div><b>หมดอายุ</b><br><?=h($existing['expiry_date'])?></div>
</div>

<?php endif; ?>

</div>
</div>
</main>

</body>
</html>