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

if (!isset($_SESSION['account_id'])) {
  header('Location: login.php?redirect=' . urlencode('payment.php'));
  exit;
}
$account_id = (int)$_SESSION['account_id'];

$booking_id = isset($_GET['booking_id']) ? (int)$_GET['booking_id'] : 0;
if ($booking_id <= 0) {
  die('ไม่พบ booking_id');
}

$bk = fetch_one(
  $connect,
  "SELECT
      b.booking_id,
      b.vehicle_id,
      b.account_id,
      b.period_type_id,
      b.start_datetime,
      b.end_datetime,
      b.booking_status,
      b.total_price,
      b.created_at,
      b.service_type_id,
      b.`Pickup_location_id`,
      b.`Dropoff_locaton_id`,
      v.brard AS brand,
      v.model,
      v.color,
      v.seat_count,
      v.price_per_day,
      v.price_hour,
      v.image,
      v.status AS vehicle_status,
      s.shop_name,
      s.phone AS shop_phone,
      p.province_name,
      l1.Location_name AS pickup_location_name,
      l1.Location_type AS pickup_location_type,
      l2.Location_name AS dropoff_location_name,
      l2.Location_type AS dropoff_location_type,
      st.service_name,
      st.service_price
   FROM booking b
   LEFT JOIN vahicle v ON v.vahicle_id = b.vehicle_id
   LEFT JOIN rentalshop s ON s.shop_id = v.shop_id
   LEFT JOIN province p ON p.province_id = s.province_id
   LEFT JOIN location l1 ON l1.`Location_id(True)` = b.`Pickup_location_id`
   LEFT JOIN location l2 ON l2.`Location_id(True)` = b.`Dropoff_locaton_id`
   LEFT JOIN servicetype st ON st.service_type_id = b.service_type_id
   WHERE b.booking_id = ?
   LIMIT 1",
  'i',
  [$booking_id]
);

if (!$bk) {
  die('ไม่พบรายการจองนี้');
}
if ((int)$bk['account_id'] !== $account_id) {
  die('คุณไม่มีสิทธิ์ดูรายการนี้');
}

$banks = fetch_all($connect, 'SELECT bank_id, bank_name FROM bank ORDER BY bank_id');

$errors = [];
$success = '';

$existingPay = fetch_one(
  $connect,
  'SELECT payment_id, payment_status FROM payment WHERE booking_id = ? LIMIT 1',
  'i',
  [$booking_id]
);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if ($existingPay) {
    $errors[] = 'รายการนี้มีการสร้าง Payment แล้ว (payment_id: ' . $existingPay['payment_id'] . ')';
  } else {
    $method = trim($_POST['payment_method'] ?? '');
    if ($method !== 'bank' && $method !== 'card') {
      $errors[] = 'กรุณาเลือกวิธีชำระเงิน';
    }

    $amount = (float)($bk['total_price'] ?? 0);
    if ($amount <= 0) {
      $errors[] = 'ยอดชำระไม่ถูกต้อง';
    }

    $bank_id = null;
    $card_holder_name = trim($_POST['card_holder_name'] ?? '');
    $card_number = preg_replace('/\D+/', '', ($_POST['card_number'] ?? ''));
    $expiry_month = (int)($_POST['expiry_month'] ?? 0);
    $expiry_year = (int)($_POST['expiry_year'] ?? 0);
    $cvv = preg_replace('/\D+/', '', ($_POST['cvv'] ?? ''));

    if ($method === 'bank') {
      $bank_id = (int)($_POST['bank_id'] ?? 0);
      if ($bank_id <= 0) {
        $errors[] = 'กรุณาเลือกธนาคาร';
      }
    }

    if ($method === 'card') {
      if ($card_holder_name === '') $errors[] = 'กรุณากรอกชื่อบนบัตร';
      if (strlen($card_number) < 12) $errors[] = 'เลขบัตรไม่ถูกต้อง';
      if ($expiry_month < 1 || $expiry_month > 12) $errors[] = 'เดือนหมดอายุไม่ถูกต้อง';
      if ($expiry_year < 2000) $errors[] = 'ปีหมดอายุไม่ถูกต้อง';
      if (strlen($cvv) < 3) $errors[] = 'CVV ไม่ถูกต้อง';
    }

    if (empty($errors)) {
      $payment_method_db = ($method === 'bank') ? 'transfer' : 'card';

      if ($method === 'card') {
        $payment_status_db = 'paid';
        $newBookingStatus = 'confirmed';
      } else {
        $payment_status_db = 'unpaid';
        $newBookingStatus = 'pending';
      }

      mysqli_begin_transaction($connect);

      try {
        $card_payment_id = null;

        if ($method === 'card') {
          $card_last4 = substr($card_number, -4);

          $stmtCard = mysqli_prepare(
            $connect,
            'INSERT INTO cardpayment (card_holder_name, expiry_month, expiry_year, card_number, card_last4digits) VALUES (?, ?, ?, ?, ?)'
          );
          if (!$stmtCard) {
            throw new Exception('Prepare CardPayment ไม่ผ่าน: ' . mysqli_error($connect));
          }

          mysqli_stmt_bind_param(
            $stmtCard,
            'siiss',
            $card_holder_name,
            $expiry_month,
            $expiry_year,
            $card_number,
            $card_last4
          );

          if (!mysqli_stmt_execute($stmtCard)) {
            throw new Exception('Insert CardPayment ไม่สำเร็จ: ' . mysqli_error($connect));
          }

          $card_payment_id = mysqli_insert_id($connect);
        }

        $stmtPay = mysqli_prepare(
          $connect,
          'INSERT INTO payment (booking_id, amount, payment_method, payment_status, bank_id, card_payment_id) VALUES (?, ?, ?, ?, ?, ?)'
        );
        if (!$stmtPay) {
          throw new Exception('Prepare Payment ไม่ผ่าน: ' . mysqli_error($connect));
        }

        mysqli_stmt_bind_param(
          $stmtPay,
          'idssii',
          $booking_id,
          $amount,
          $payment_method_db,
          $payment_status_db,
          $bank_id,
          $card_payment_id
        );

        if (!mysqli_stmt_execute($stmtPay)) {
          throw new Exception('Insert Payment ไม่สำเร็จ: ' . mysqli_error($connect));
        }

        $new_payment_id = mysqli_insert_id($connect);

        $st = mysqli_prepare($connect, 'UPDATE booking SET booking_status = ? WHERE booking_id = ?');
        if ($st) {
          mysqli_stmt_bind_param($st, 'si', $newBookingStatus, $booking_id);
          mysqli_stmt_execute($st);
        }

        mysqli_commit($connect);
        $success = 'ชำระเงินสำเร็จ! (payment_id: ' . $new_payment_id . ')';
        $existingPay = ['payment_id' => $new_payment_id, 'payment_status' => $payment_status_db];
      } catch (Throwable $e) {
        mysqli_rollback($connect);
        $errors[] = $e->getMessage();
      }
    }
  }
}

$title = trim(($bk['brand'] ?? '') . ' ' . ($bk['model'] ?? ''));
$img = norm_img($bk['image'] ?? '');
?>
<!DOCTYPE html>
<html lang="th">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>ชำระเงิน</title>
  <link rel="stylesheet" href="./styles.css?v=4">
</head>
<body>
<?php include 'header.php'; ?>

<main class="page">
  <div class="container">
    <div class="grid">

      <section class="card">
        <h2>สรุปรายการจอง</h2>

        <div class="meta">
          <span class="badge">Booking #<?php echo h($bk['booking_id']); ?></span>
          <span class="badge"><?php echo h($bk['province_name'] ?? '-'); ?></span>
          <span class="badge"><?php echo h($bk['shop_name'] ?? '-'); ?></span>
          <span class="badge">สถานะ: <?php echo h($bk['booking_status'] ?? '-'); ?></span>
        </div>

        <div class="kv">
          <div><span>รถ</span><br><?php echo h($title); ?></div>
          <div><span>ช่วงเวลา</span><br><?php echo h($bk['start_datetime'] ?? '-'); ?> → <?php echo h($bk['end_datetime'] ?? '-'); ?></div>
          <div><span>ยอดชำระ</span><br><b><?php echo h(number_format((float)$bk['total_price'], 2)); ?> บาท</b></div>
          <div><span>สาขาโทร</span><br><?php echo h($bk['shop_phone'] ?? '-'); ?></div>
          <div><span>จุดรับรถ</span><br><?php echo h($bk['pickup_location_name'] ?? '-'); ?> (<?php echo h($bk['pickup_location_type'] ?? '-'); ?>)</div>
          <div><span>จุดคืนรถ</span><br><?php echo h($bk['dropoff_location_name'] ?? '-'); ?> (<?php echo h($bk['dropoff_location_type'] ?? '-'); ?>)</div>
          <div><span>บริการ</span><br><?php echo h($bk['service_name'] ?? '-'); ?></div>
          <div><span>สถานะรถ</span><br><?php echo h($bk['vehicle_status'] ?? '-'); ?></div>
        </div>

        <?php if ($existingPay): ?>
          <div class="alert success" style="margin-top:12px;">
            มี Payment แล้ว: payment_id <?php echo h($existingPay['payment_id']); ?> (<?php echo h($existingPay['payment_status'] ?? '-'); ?>)
          </div>
        <?php endif; ?>
      </section>

      <section class="card">
        <h2>ชำระเงิน</h2>

        <?php if ($success): ?>
          <div class="alert success"><?php echo h($success); ?></div>
        <?php endif; ?>

        <?php if ($errors): ?>
          <div class="alert error">
            <ul style="margin:0;padding-left:18px;">
              <?php foreach ($errors as $e): ?><li><?php echo h($e); ?></li><?php endforeach; ?>
            </ul>
          </div>
        <?php endif; ?>

        <?php if (!$existingPay): ?>
        <form method="POST" id="payForm" action="">
          <div class="radio-row">
            <div class="radio-card active" data-method="bank">
              <label style="cursor:pointer">
                <input type="radio" name="payment_method" value="bank" checked>
                โอนธนาคาร
              </label>
            </div>
            <div class="radio-card" data-method="card">
              <label style="cursor:pointer">
                <input type="radio" name="payment_method" value="card">
                บัตรเครดิต/เดบิต
              </label>
            </div>
          </div>

          <div id="bankBox">
            <div class="form-group">
              <label>เลือกธนาคาร</label>
              <select name="bank_id" id="bankSelect" required>
                <option value="">-- เลือกธนาคาร --</option>
                <?php foreach ($banks as $b): ?>
                  <option value="<?php echo h($b['bank_id']); ?>">
                    <?php echo h($b['bank_name']); ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="hint">*เดโม: ถือว่าโอนสำเร็จทันที</div>
          </div>

          <div id="cardBox" class="hide">
            <div class="form-group">
              <label>ชื่อบนบัตร</label>
              <input type="text" name="card_holder_name" placeholder="Card Holder Name">
            </div>
            <div class="form-group">
              <label>เลขบัตร</label>
              <input type="text" name="card_number" inputmode="numeric" placeholder="xxxx xxxx xxxx xxxx">
            </div>
            <div class="form-group">
              <label>หมดอายุ (เดือน/ปี)</label>
              <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
                <input type="number" name="expiry_month" min="1" max="12" placeholder="MM">
                <input type="number" name="expiry_year" min="2024" max="2099" placeholder="YYYY">
              </div>
            </div>
            <div class="form-group">
              <label>CVV</label>
              <input type="password" name="cvv" inputmode="numeric" placeholder="***">
            </div>
            <div class="hint">*เดโม: ระบบจะเก็บเฉพาะข้อมูลบัตรที่จำเป็น และไม่เก็บ CVV</div>
          </div>

          <hr style="margin:14px 0;border:none;border-top:1px solid #e5e7eb">

          <button class="btn primary full" type="submit">
            ชำระ <?php echo h(number_format((float)$bk['total_price'], 2)); ?> บาท
          </button>
        </form>
        <?php else: ?>
          <div class="hint">รายการนี้ชำระแล้ว หรือมี Payment อยู่แล้ว</div>
        <?php endif; ?>
      </section>

    </div>
  </div>
</main>

<script>
(function(){
  const cards = document.querySelectorAll('.radio-card');
  const bankBox = document.getElementById('bankBox');
  const cardBox = document.getElementById('cardBox');
  const bankSelect = document.getElementById('bankSelect');

  function setActive(method){
    cards.forEach(c => {
      c.classList.toggle('active', c.dataset.method === method);
      const radio = c.querySelector('input[type="radio"]');
      if (radio) radio.checked = (c.dataset.method === method);
    });

    if (method === 'bank') {
      bankBox.classList.remove('hide');
      cardBox.classList.add('hide');
      if (bankSelect) bankSelect.setAttribute('required', 'required');
    } else {
      bankBox.classList.add('hide');
      cardBox.classList.remove('hide');
      if (bankSelect) bankSelect.removeAttribute('required');
    }
  }

  cards.forEach(c => {
    c.addEventListener('click', () => setActive(c.dataset.method));
  });

  setActive('bank');
})();
</script>
</body>
</html>