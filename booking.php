<?php
session_start();
require_once 'connect.php';
mysqli_set_charset($connect, 'utf8');

function h($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function fetch_one($conn, $sql, $types = "", $params = []){
  $stmt = mysqli_prepare($conn, $sql);
  if(!$stmt) die("Prepare failed: " . mysqli_error($conn));
  if($types !== "") mysqli_stmt_bind_param($stmt, $types, ...$params);
  mysqli_stmt_execute($stmt);
  $res = mysqli_stmt_get_result($stmt);
  return $res ? mysqli_fetch_assoc($res) : null;
}
function fetch_all($conn, $sql){
  $res = mysqli_query($conn, $sql);
  $data = [];
  if($res){
    while($row = mysqli_fetch_assoc($res)) $data[] = $row;
  }
  return $data;
}
function norm_img($p){
  $p = trim((string)$p);
  if($p === '') return 'vahicle/car2.jpg';
  return ltrim(str_replace("\\", "/", $p), "/");
}
function parse_datetime_local($value){
  $value = trim((string)$value);
  if($value === '') return false;
  foreach(['Y-m-d H:i:s','Y-m-d H:i'] as $fmt){
    $dt = DateTime::createFromFormat($fmt, $value);
    if($dt instanceof DateTime){
      $err = DateTime::getLastErrors();
      if(($err['warning_count'] ?? 0) === 0 && ($err['error_count'] ?? 0) === 0) return $dt;
    }
  }
  return false;
}

/* AJAX: ช่วงเวลาที่ถูกจองแล้ว */
if(isset($_GET['ajax']) && $_GET['ajax'] === 'blocked'){
  header('Content-Type: application/json; charset=utf-8');
  $vehicle_id = (int)($_GET['id'] ?? 0);
  if($vehicle_id <= 0){ echo json_encode([]); exit; }

  $rows = [];
  $stmt = mysqli_prepare($connect, "
    SELECT start_datetime, end_datetime
    FROM booking
    WHERE vehicle_id = ?
      AND booking_status IN ('pending','confirmed')
    ORDER BY start_datetime ASC
  ");
  if($stmt){
    mysqli_stmt_bind_param($stmt, "i", $vehicle_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    while($res && ($r = mysqli_fetch_assoc($res))){
      $rows[] = ['start' => $r['start_datetime'], 'end' => $r['end_datetime']];
    }
  }
  echo json_encode($rows, JSON_UNESCAPED_UNICODE);
  exit;
}

$carId = (int)($_GET['id'] ?? 0);
if($carId <= 0) die("ไม่พบรถ");

if(!isset($_SESSION['account_id'])){
  header("Location: login.php?redirect=" . urlencode("booking.php?id=" . $carId));
  exit;
}
$account_id = (int)$_SESSION['account_id'];
$hasDL = fetch_one(
  $connect,
  "SELECT license_id FROM `dl(drivver license)` WHERE account_id = ? LIMIT 1",
  "i",
  [$account_id]
);

if (!$hasDL) {
  header("Location: dl.php");
  exit;
}

/* รถ */
$vehicle = fetch_one($connect, "
  SELECT vahicle_id, brard, model, color, seat_count, price_per_day, price_hour, status, image
  FROM vahicle
  WHERE vahicle_id = ?
  LIMIT 1
", "i", [$carId]);
if(!$vehicle) die("ไม่พบรถ");

/* ฟอร์ม */
$locations = fetch_all($connect, "
  SELECT `Location_id(True)` AS location_id, Location_name, Location_type
  FROM location
  ORDER BY Location_type, Location_name
");
$types = fetch_all($connect, "
  SELECT DISTINCT Location_type
  FROM location
  ORDER BY Location_type
");
$periods = fetch_all($connect, "
  SELECT period_type_id, period_name
  FROM rentalperiodtype
  ORDER BY period_type_id
");
$services = fetch_all($connect, "
  SELECT service_type_id, service_name, service_price
  FROM servicetype
  ORDER BY service_type_id
");

$postedLocationId = (int)($_POST['location_id'] ?? 0);
$postedPeriodId   = (int)($_POST['period_type_id'] ?? 0);
$postedServiceId  = (int)($_POST['service_type_id'] ?? 0);
$postedStart      = trim($_POST['start_datetime'] ?? '');
$postedEnd        = trim($_POST['end_datetime'] ?? '');

$selectedLocationType = '';
if($postedLocationId > 0){
  $tmp = fetch_one($connect, "
    SELECT Location_type
    FROM location
    WHERE `Location_id(True)` = ?
    LIMIT 1
  ", "i", [$postedLocationId]);
  if($tmp) $selectedLocationType = $tmp['Location_type'] ?? '';
}

$errors = [];

if($_SERVER['REQUEST_METHOD'] === 'POST'){
  $location_id   = (int)($_POST['location_id'] ?? 0);
  $period_id     = (int)($_POST['period_type_id'] ?? 0);
  $service_id    = (int)($_POST['service_type_id'] ?? 0);
  $start_raw     = trim($_POST['start_datetime'] ?? '');
  $end_raw       = trim($_POST['end_datetime'] ?? '');

  if($location_id <= 0) $errors[] = "กรุณาเลือกสถานที่";
  if($period_id <= 0) $errors[] = "กรุณาเลือกรูปแบบการเช่า";
  if($service_id <= 0) $errors[] = "กรุณาเลือกบริการ";

  $startDT = false;
  $endDT   = false;
  if($start_raw === '' || $end_raw === ''){
    $errors[] = "กรุณาเลือกช่วงเวลาให้ครบ";
  }else{
    $startDT = parse_datetime_local($start_raw);
    $endDT   = parse_datetime_local($end_raw);
    if(!$startDT || !$endDT) $errors[] = "รูปแบบวันเวลาไม่ถูกต้อง";
  }

  $periodRow = null;
  if($period_id > 0){
    $periodRow = fetch_one($connect, "
      SELECT period_name
      FROM rentalperiodtype
      WHERE period_type_id = ?
      LIMIT 1
    ", "i", [$period_id]);
    if(!$periodRow) $errors[] = "ไม่พบรูปแบบการเช่าที่เลือก";
  }

  $serviceRow = null;
  if($service_id > 0){
    $serviceRow = fetch_one($connect, "
      SELECT service_price
      FROM servicetype
      WHERE service_type_id = ?
      LIMIT 1
    ", "i", [$service_id]);
    if(!$serviceRow) $errors[] = "ไม่พบบริการที่เลือก";
  }

  if($startDT instanceof DateTime && $endDT instanceof DateTime){
    $now = new DateTime('now');
    if($startDT < $now) $errors[] = "เวลาเริ่มเช่าต้องเป็นเวลาปัจจุบันหรืออนาคต";
    if($endDT <= $startDT) $errors[] = "เวลาคืนต้องมากกว่าเวลาเริ่ม";
  }

  $isHour = false;
  if($periodRow){
    $p = mb_strtolower((string)($periodRow['period_name'] ?? ''), 'UTF-8');
    $isHour = str_contains($p, 'hour') || str_contains($p, 'ชัว') || str_contains($p, 'โมง');
  }

  if($startDT instanceof DateTime && $endDT instanceof DateTime && empty($errors)){
    $minEnd = clone $startDT;
    if($isHour){
      $minEnd->modify('+1 hour');
      if($endDT < $minEnd) $errors[] = "แบบชั่วโมง: เวลาคืนต้องมากกว่าเวลาเริ่มอย่างน้อย 1 ชั่วโมง";
    }else{
      $minEnd->modify('+1 day');
      if($endDT < $minEnd) $errors[] = "แบบรายวัน: เวลาคืนต้องมากกว่าเวลาเริ่มอย่างน้อย 1 วัน";
    }
  }

  if(empty($errors) && $startDT instanceof DateTime && $endDT instanceof DateTime){
    $sd = $startDT->format('Y-m-d H:i:s');
    $ed = $endDT->format('Y-m-d H:i:s');

    mysqli_begin_transaction($connect);
    try{
      $overlap = fetch_one($connect, "
        SELECT booking_id
        FROM booking
        WHERE vehicle_id = ?
          AND booking_status IN ('pending','confirmed')
          AND NOT (end_datetime <= ? OR start_datetime >= ?)
        LIMIT 1
      ", "iss", [$carId, $sd, $ed]);

      if($overlap){
        mysqli_rollback($connect);
        $errors[] = "ช่วงเวลานี้รถถูกจองแล้ว";
      }else{
        $price_per_day  = (float)($vehicle['price_per_day'] ?? 0);
        $price_per_hour = (float)($vehicle['price_hour'] ?? 0);
        if($price_per_hour <= 0 && $price_per_day > 0) $price_per_hour = $price_per_day / 24.0;

        $service_price = (float)($serviceRow['service_price'] ?? 0);
        $diffSeconds = $endDT->getTimestamp() - $startDT->getTimestamp();

        if($isHour){
          $qty = max(1, (int)ceil($diffSeconds / 3600));
          $base = $qty * $price_per_hour;
        }else{
          $qty = max(1, (int)ceil($diffSeconds / 86400));
          $base = $qty * $price_per_day;
        }

        $total_price = round($base + $service_price, 2);

        $stmt = mysqli_prepare($connect, "
          INSERT INTO booking
          (vehicle_id, account_id, period_type_id, start_datetime, end_datetime, booking_status, total_price, service_type_id, Pickup_location_id, Dropoff_locaton_id)
          VALUES (?,?,?,?,?,?,?,?,?,?)
        ");
        if(!$stmt){
          mysqli_rollback($connect);
          $errors[] = "Prepare insert ไม่ผ่าน: " . mysqli_error($connect);
        }else{
          $status = 'pending';
          mysqli_stmt_bind_param(
            $stmt,
            "iiisssdiii",
            $carId, $account_id, $period_id, $sd, $ed, $status, $total_price, $service_id, $location_id, $location_id
          );
          if(!mysqli_stmt_execute($stmt)){
            mysqli_rollback($connect);
            $errors[] = "บันทึกการจองไม่สำเร็จ: " . mysqli_error($connect);
          }else{
            $booking_id = mysqli_insert_id($connect);
            mysqli_commit($connect);
            header("Location: payment.php?booking_id=" . $booking_id);
            exit;
          }
        }
      }
    }catch(Throwable $e){
      mysqli_rollback($connect);
      $errors[] = "เกิดข้อผิดพลาด: " . $e->getMessage();
    }
  }
}

$title = trim(($vehicle['brard'] ?? '') . ' ' . ($vehicle['model'] ?? ''));
$img   = norm_img($vehicle['image'] ?? '');
?>
<!DOCTYPE html>
<html lang="th">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>จองรถ</title>
  <link rel="stylesheet" href="styles.css?v=4">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
</head>
<body>
<?php include 'header.php'; ?>

<main class="page">
  <div class="container">
    <div class="booking-layout">

      <section class="card vehicle-card">
        <div class="vehicle-card__img">
          <img src="<?=h($img)?>" alt="<?=h($title)?>" onerror="this.onerror=null;this.src='vahicle/car2.jpg';">
        </div>
        <div class="vehicle-card__body">
          <h1 class="vehicle-card__title"><?=h($title)?></h1>
          <div class="meta-row">
            <span class="badge">สี: <?=h($vehicle['color'] ?? '-')?></span>
            <span class="badge">ที่นั่ง: <?=h($vehicle['seat_count'] ?? '-')?></span>
            <span class="badge">ราคา/วัน: <?=h($vehicle['price_per_day'] ?? '-')?></span>
          </div>
        </div>
      </section>

      <section class="card form-card">
        <h2>ฟอร์มจองรถ</h2>

        <?php if($errors): ?>
          <div class="alert error">
            <?php foreach($errors as $e): ?>
              <div><?=h($e)?></div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <form method="POST" id="bookingForm" autocomplete="off">
          <div class="form-grid">
            <div class="form-group field-wide">
              <label>ประเภทสถานที่</label>
              <select id="locationTypeSelect">
                <option value="">-- เลือก --</option>
                <?php foreach($types as $t): ?>
                  <option value="<?=h($t['Location_type'])?>" <?=($selectedLocationType !== '' && $selectedLocationType === $t['Location_type']) ? 'selected' : ''?>>
                    <?=h($t['Location_type'])?>
                  </option>
                <?php endforeach; ?>
              </select>
              <div class="location-type-note">เลือกประเภทก่อน แล้วค่อยเลือกชื่อสถานที่</div>
            </div>

            <div class="form-group field-wide">
              <label>จุดรับรถและคืนรถ</label>
              <select name="location_id" id="locationSelect" required>
                <option value="">-- เลือก --</option>
                <?php foreach($locations as $l): ?>
                  <option
                    value="<?=h($l['location_id'])?>"
                    data-type="<?=h($l['Location_type'])?>"
                    <?=($postedLocationId > 0 && $postedLocationId === (int)$l['location_id']) ? 'selected' : ''?>
                  >
                    <?=h($l['Location_name'])?>
                  </option>
                <?php endforeach; ?>
              </select>
              <div class="location-type-note">ตำแหน่งที่เลือกจะใช้เป็นทั้งจุดรับรถและจุดคืนรถ</div>
            </div>

            <div class="form-group">
              <label>รูปแบบการเช่า</label>
              <select name="period_type_id" id="periodTypeSelect" required>
                <option value="">-- เลือก --</option>
                <?php foreach($periods as $p): ?>
                  <option value="<?=h($p['period_type_id'])?>" <?=($postedPeriodId === (int)$p['period_type_id']) ? 'selected' : ''?>>
                    <?=h($p['period_name'])?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="form-group">
              <label>บริการ</label>
              <select name="service_type_id" required>
                <option value="">-- เลือก --</option>
                <?php foreach($services as $s): ?>
                  <option value="<?=h($s['service_type_id'])?>" <?=($postedServiceId === (int)$s['service_type_id']) ? 'selected' : ''?>>
                    <?=h($s['service_name'])?> (+<?=h($s['service_price'])?>)
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="form-group field-wide">
              <label>ช่วงเวลาเช่า</label>
              <input type="text" id="rangePicker" placeholder="เลือกวัน/เวลาเริ่ม - วัน/เวลาคืน" readonly>
              <input type="hidden" id="start_datetime" name="start_datetime" value="<?=h($postedStart)?>">
              <input type="hidden" id="end_datetime" name="end_datetime" value="<?=h($postedEnd)?>">
              <div class="hint">* ระบบจะไม่ให้เลือกช่วงเวลาที่ชนกับรายการจองที่มีอยู่แล้ว</div>
            </div>

            <div class="form-group field-wide">
              <button type="submit" class="btn-submit">ยืนยันการจอง</button>
            </div>
          </div>
        </form>
      </section>

    </div>
  </div>
</main>

<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<script>
function formatLocal(date){
  const pad = n => String(n).padStart(2, '0');
  return date.getFullYear() + '-' + pad(date.getMonth()+1) + '-' + pad(date.getDate()) + ' ' + pad(date.getHours()) + ':' + pad(date.getMinutes()) + ':' + pad(date.getSeconds());
}

function syncLocationFilter(){
  const typeSelect = document.getElementById('locationTypeSelect');
  const locationSelect = document.getElementById('locationSelect');
  const type = typeSelect.value;

  [...locationSelect.options].forEach((opt, idx) => {
    if(idx === 0) return;
    opt.hidden = type ? (opt.dataset.type !== type) : false;
  });

  if(locationSelect.value){
    const selectedOpt = locationSelect.options[locationSelect.selectedIndex];
    if(selectedOpt && type && selectedOpt.dataset.type && selectedOpt.dataset.type !== type){
      locationSelect.value = "";
    }
  }
}

async function loadBlockedRanges(carId){
  try{
    const res = await fetch(`booking.php?id=${carId}&ajax=blocked`);
    if(!res.ok) return [];
    const data = await res.json();
    return Array.isArray(data) ? data : [];
  }catch(e){
    return [];
  }
}

(async function(){
  const carId = <?= (int)$carId ?>;
  const rangeInput = document.getElementById('rangePicker');
  const startEl = document.getElementById('start_datetime');
  const endEl = document.getElementById('end_datetime');
  const periodTypeSelect = document.getElementById('periodTypeSelect');
  const locationTypeSelect = document.getElementById('locationTypeSelect');
  const locationSelect = document.getElementById('locationSelect');

  syncLocationFilter();
  locationTypeSelect.addEventListener('change', syncLocationFilter);

  const blocked = await loadBlockedRanges(carId);
  const disabledRanges = blocked
    .filter(r => r && r.start && r.end)
    .map(r => ({ from: String(r.start).replace(' ', 'T'), to: String(r.end).replace(' ', 'T') }));

  function isHourly(){
    const txt = (periodTypeSelect.options[periodTypeSelect.selectedIndex]?.text || '').toLowerCase();
    return txt.includes('hour') || txt.includes('ชัว') || txt.includes('โมง');
  }

  const fp = flatpickr(rangeInput, {
    enableTime: true,
    time_24hr: true,
    minuteIncrement: 15,
    mode: "range",
    dateFormat: "Y-m-d H:i:S",
    minDate: "today",
    disable: disabledRanges,
    allowInput: false,
    onChange: function(selectedDates){
      if(!selectedDates || selectedDates.length < 2) return;
      let start = selectedDates[0];
      let end = selectedDates[1];
      const minEnd = new Date(start.getTime());
      if(isHourly()) minEnd.setHours(minEnd.getHours() + 1);
      else minEnd.setDate(minEnd.getDate() + 1);
      if(end < minEnd){
        end = minEnd;
        fp.setDate([start, end], true);
      }
      startEl.value = formatLocal(start);
      endEl.value = formatLocal(end);
    }
  });

  if(startEl.value && endEl.value){
    fp.setDate([startEl.value, endEl.value], true, "Y-m-d H:i:S");
  }

  periodTypeSelect.addEventListener('change', () => {
    const dates = fp.selectedDates;
    if(dates && dates.length === 2) fp.setDate(dates, true);
  });
})();
</script>
</body>
</html>