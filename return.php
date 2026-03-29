<?php
session_start();
require_once 'connect.php';
mysqli_set_charset($connect, 'utf8');

function h($s){
  return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function bind_params($stmt, string $types, array $params): void {
  if ($types === '') return;
  $refs = [$types];
  foreach ($params as $k => &$v) {
    $refs[] = &$v;
  }
  call_user_func_array([$stmt, 'bind_param'], $refs);
}

function fetch_one($conn, $sql, $types = '', $params = []) {
  $stmt = mysqli_prepare($conn, $sql);
  if (!$stmt) {
    die('Prepare failed: ' . mysqli_error($conn));
  }
  bind_params($stmt, $types, $params);
  mysqli_stmt_execute($stmt);
  $res = mysqli_stmt_get_result($stmt);
  return $res ? mysqli_fetch_assoc($res) : null;
}

function fetch_all($conn, $sql, $types = '', $params = []) {
  $stmt = mysqli_prepare($conn, $sql);
  if (!$stmt) {
    die('Prepare failed: ' . mysqli_error($conn));
  }
  bind_params($stmt, $types, $params);
  mysqli_stmt_execute($stmt);
  $res = mysqli_stmt_get_result($stmt);
  $data = [];
  if ($res) {
    while ($row = mysqli_fetch_assoc($res)) {
      $data[] = $row;
    }
  }
  return $data;
}

function norm_img($p){
  $p = trim((string)$p);
  if ($p === '') return 'vahicle/car2.jpg';
  return ltrim(str_replace('\\', '/', $p), '/');
}

function parse_dt_local($value){
  $value = trim((string)$value);
  if ($value === '') return false;

  foreach (['Y-m-d\TH:i', 'Y-m-d H:i:s', 'Y-m-d H:i'] as $fmt) {
    $dt = DateTime::createFromFormat($fmt, $value);
    if ($dt instanceof DateTime) {
      $err = DateTime::getLastErrors();
      if (
        ($err['warning_count'] ?? 0) === 0 &&
        ($err['error_count'] ?? 0) === 0
      ) {
        return $dt;
      }
    }
  }
  return false;
}

if (!isset($_SESSION['account_id'])) {
  header("Location: login.php?redirect=return.php");
  exit;
}
$account_id = (int)$_SESSION['account_id'];

$booking_id = (int)($_GET['booking_id'] ?? $_POST['booking_id'] ?? 0);
$errors = [];
$success = isset($_GET['done']) ? 'คืนรถสำเร็จ' : '';

$selected = null;

if ($booking_id > 0) {
  $selected = fetch_one(
    $connect,
    "
      SELECT
        b.booking_id,
        b.account_id,
        b.start_datetime,
        b.end_datetime,
        b.booking_status,
        b.total_price,
        v.vahicle_id,
        v.brard,
        v.model,
        v.image,
        v.price_hour,
        v.price_per_day
      FROM booking b
      LEFT JOIN vahicle v ON v.vahicle_id = b.vehicle_id
      LEFT JOIN carreturn r ON r.booking_id = b.booking_id
      WHERE b.booking_id = ?
        AND b.account_id = ?
        AND b.booking_status = 'confirmed'
        AND r.booking_id IS NULL
      LIMIT 1
    ",
    "ii",
    [$booking_id, $account_id]
  );

  if (!$selected) {
    $errors[] = 'ไม่พบรายการคืนรถนี้ หรือรายการนี้ถูกคืนไปแล้ว';
  }
}

$return_datetime = $_POST['actual_return_datetime'] ?? date('Y-m-d\TH:i');
$mileage = trim($_POST['return_mileage'] ?? '');
$car_condition = trim($_POST['Car_condition'] ?? 'perfect');

$extra_hours = 0;
$extra_price = 0;

if ($selected) {
  $endDT = parse_dt_local($selected['end_datetime'] ?? '');
  $retDT = parse_dt_local($return_datetime);

  if ($endDT && $retDT) {
    $diff = $retDT->getTimestamp() - $endDT->getTimestamp();
    if ($diff > 0) {
      $extra_hours = (int)ceil($diff / 3600);
      $price_hour = (float)($selected['price_hour'] ?? 0);
      if ($price_hour <= 0) {
        $price_day = (float)($selected['price_per_day'] ?? 0);
        $price_hour = $price_day > 0 ? $price_day / 24 : 0;
      }
      $extra_price = round($extra_hours * $price_hour, 2);
    }
  }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $selected = fetch_one(
    $connect,
    "
      SELECT
        b.booking_id,
        b.account_id,
        b.start_datetime,
        b.end_datetime,
        b.booking_status,
        b.total_price,
        v.vahicle_id,
        v.brard,
        v.model,
        v.image,
        v.price_hour,
        v.price_per_day
      FROM booking b
      LEFT JOIN vahicle v ON v.vahicle_id = b.vehicle_id
      LEFT JOIN carreturn r ON r.booking_id = b.booking_id
      WHERE b.booking_id = ?
        AND b.account_id = ?
        AND b.booking_status = 'confirmed'
        AND r.booking_id IS NULL
      LIMIT 1
    ",
    "ii",
    [$booking_id, $account_id]
  );

  if (!$selected) {
    $errors[] = 'ไม่พบรายการคืนรถนี้ หรือรายการนี้ถูกคืนไปแล้ว';
  }

  if ($mileage === '') {
    $errors[] = 'กรุณากรอกเลขไมล์';
  } elseif (!is_numeric($mileage) || (float)$mileage < 0) {
    $errors[] = 'เลขไมล์ไม่ถูกต้อง';
  }

  if (!in_array($car_condition, ['perfect', 'scratch', 'damaged'], true)) {
    $errors[] = 'กรุณาเลือกสภาพรถ';
  }

  $retDT = parse_dt_local($return_datetime);
  if (!$retDT) {
    $errors[] = 'รูปแบบเวลาคืนรถไม่ถูกต้อง';
  }

  if (empty($errors) && $selected && $retDT) {
    $endDT = parse_dt_local($selected['end_datetime'] ?? '');
    $diff = $endDT ? ($retDT->getTimestamp() - $endDT->getTimestamp()) : 0;

    $extra_hours = 0;
    $extra_price = 0;
    if ($diff > 0) {
      $extra_hours = (int)ceil($diff / 3600);
      $price_hour = (float)($selected['price_hour'] ?? 0);
      if ($price_hour <= 0) {
        $price_day = (float)($selected['price_per_day'] ?? 0);
        $price_hour = $price_day > 0 ? $price_day / 24 : 0;
      }
      $extra_price = round($extra_hours * $price_hour, 2);
    }

    mysqli_begin_transaction($connect);

    try {
      $insert = mysqli_prepare($connect, "
        INSERT INTO carreturn
        (actual_return_datetime, return_mileage, Car_condition, extra_chargehour, booking_id)
        VALUES (?, ?, ?, ?, ?)
      ");
      if (!$insert) {
        throw new Exception('Prepare insert ไม่ผ่าน: ' . mysqli_error($connect));
      }

      $retStr = $retDT->format('Y-m-d H:i:s');
      $mileageNum = (float)$mileage;

      mysqli_stmt_bind_param(
        $insert,
        'sdsii',
        $retStr,
        $mileageNum,
        $car_condition,
        $extra_hours,
        $booking_id
      );

      if (!mysqli_stmt_execute($insert)) {
        throw new Exception('บันทึกการคืนรถไม่สำเร็จ: ' . mysqli_error($connect));
      }

      $update = mysqli_prepare($connect, "
        UPDATE booking
        SET booking_status = 'completed'
        WHERE booking_id = ?
          AND account_id = ?
      ");
      if (!$update) {
        throw new Exception('Prepare update ไม่ผ่าน: ' . mysqli_error($connect));
      }

      mysqli_stmt_bind_param($update, 'ii', $booking_id, $account_id);

      if (!mysqli_stmt_execute($update)) {
        throw new Exception('อัปเดตสถานะการจองไม่สำเร็จ: ' . mysqli_error($connect));
      }

      mysqli_commit($connect);
      header("Location: return.php?booking_id=" . $booking_id . "&done=1");
      exit;
    } catch (Throwable $e) {
      mysqli_rollback($connect);
      $errors[] = $e->getMessage();
    }
  }
}

$listParams = [$account_id];
$listTypes = 'i';
$listSql = "
  SELECT
    b.booking_id,
    b.start_datetime,
    b.end_datetime,
    b.total_price,
    v.brard,
    v.model,
    v.image,
    v.price_hour
  FROM booking b
  LEFT JOIN vahicle v ON v.vahicle_id = b.vehicle_id
  LEFT JOIN carreturn r ON r.booking_id = b.booking_id
  WHERE b.account_id = ?
    AND b.booking_status = 'confirmed'
    AND r.booking_id IS NULL
";

if ($booking_id > 0 && $selected) {
  $listSql .= " AND b.booking_id <> ?";
  $listParams[] = $booking_id;
  $listTypes .= 'i';
}

$listSql .= " ORDER BY b.end_datetime ASC";
$list = fetch_all($connect, $listSql, $listTypes, $listParams);

$img = $selected ? norm_img($selected['image'] ?? '') : '';
$title = $selected ? trim(($selected['brard'] ?? '') . ' ' . ($selected['model'] ?? '')) : '';
?>
<!DOCTYPE html>
<html lang="th">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>คืนรถ</title>
  <link rel="stylesheet" href="styles.css?v=3">
</head>
<body>

<?php include 'header.php'; ?>

<main class="page">
  <div class="container">

    <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:18px;">
      <h2 style="margin:0;">เลือกรายการคืนรถ</h2>
      <?php if ($success): ?>
        <div class="alert success" style="margin:0;"><?php echo h($success); ?></div>
      <?php endif; ?>
    </div>

    <?php if ($errors): ?>
      <div class="alert error">
        <?php foreach ($errors as $e): ?>
          <div><?php echo h($e); ?></div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php if ($selected): ?>
      <section class="booking-layout" style="margin-bottom:24px;">
        <div class="card car-card vehicle-card">
          <div class="car-card__image">
            <img
              src="<?php echo h($img ?: 'vahicle/car2.jpg'); ?>"
              alt="<?php echo h($title); ?>"
              onerror="this.onerror=null;this.src='vahicle/car2.jpg';"
            >
          </div>

          <div class="car-card__info">
            <div>
              <h3><?php echo h($title ?: '-'); ?></h3>
              <p>เวลาเช่า: <?php echo h($selected['start_datetime'] ?? '-'); ?></p>
              <p>กำหนดคืน: <?php echo h($selected['end_datetime'] ?? '-'); ?></p>
              <p>สถานะ: <?php echo h($selected['booking_status'] ?? '-'); ?></p>
              <p>ยอดจอง: <?php echo h(number_format((float)($selected['total_price'] ?? 0), 2)); ?> บาท</p>
            </div>

            <div>
              <p class="help-muted">กรอกข้อมูลด้านขวาเพื่อบันทึกการคืนรถ</p>
            </div>
          </div>
        </div>

        <div class="card form-card">
          <h2>บันทึกการคืนรถ</h2>

          <form method="POST" action="">
            <input type="hidden" name="booking_id" value="<?php echo h($booking_id); ?>">

            <div class="form-group">
              <label>เวลาคืนรถ</label>
              <input type="datetime-local" name="actual_return_datetime" value="<?php echo h($return_datetime); ?>">
            </div>

            <div class="form-group">
              <label>เลขไมล์</label>
              <input type="number" name="return_mileage" min="0" step="1" value="<?php echo h($mileage); ?>">
            </div>

            <div class="form-group">
              <label>สภาพรถ</label>
              <select name="Car_condition">
                <option value="perfect" <?php echo $car_condition === 'perfect' ? 'selected' : ''; ?>>สมบูรณ์</option>
                <option value="scratch" <?php echo $car_condition === 'scratch' ? 'selected' : ''; ?>>มีรอย</option>
                <option value="damaged" <?php echo $car_condition === 'damaged' ? 'selected' : ''; ?>>เสียหาย</option>
              </select>
            </div>

            <div class="price-box">
              <?php if ($extra_hours > 0): ?>
                <p>เกินเวลา: <b><?php echo h($extra_hours); ?> ชม.</b></p>
                <p class="late-price">ค่าปรับ: <?php echo h(number_format($extra_price, 2)); ?> บาท</p>
              <?php else: ?>
                <p class="ok">คืนตรงเวลา (ไม่มีค่าปรับ)</p>
              <?php endif; ?>
            </div>

            <button class="btn-submit" type="submit">คืนรถ</button>
          </form>
        </div>
      </section>
    <?php else: ?>
      <div class="alert info">เลือกหนึ่งรายการด้านล่างเพื่อบันทึกการคืนรถ</div>
    <?php endif; ?>

    <?php if ($list && count($list) > 0): ?>
      <div class="car-grid">
        <?php foreach ($list as $r): ?>
          <?php
            $rowTitle = trim(($r['brard'] ?? '') . ' ' . ($r['model'] ?? ''));
            $rowImg = norm_img($r['image'] ?? '');
          ?>
          <div class="car-card">
            <div class="car-card__image">
              <img
                src="<?php echo h($rowImg); ?>"
                alt="<?php echo h($rowTitle); ?>"
                onerror="this.onerror=null;this.src='vahicle/car2.jpg';"
              >
            </div>

            <div class="car-card__info">
              <div>
                <h3><?php echo h($rowTitle); ?></h3>
                <p>เวลาเช่า: <?php echo h($r['start_datetime'] ?? '-'); ?></p>
                <p>กำหนดคืน: <?php echo h($r['end_datetime'] ?? '-'); ?></p>
              </div>

              <div>
                <p>ราคา/ชั่วโมง: <?php echo h(number_format((float)($r['price_hour'] ?? 0), 2)); ?> บาท</p>
                <p>ยอดจอง: <?php echo h(number_format((float)($r['total_price'] ?? 0), 2)); ?> บาท</p>
                <button type="button" onclick="window.location.href='return.php?booking_id=<?php echo urlencode($r['booking_id']); ?>'">คืนรถ</button>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <?php if (!$selected): ?>
        <div class="alert info">ยังไม่มีรายการที่พร้อมคืนรถ</div>
      <?php endif; ?>
    <?php endif; ?>

  </div>
</main>

</body>
</html>