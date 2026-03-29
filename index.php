<?php
require_once 'connect.php';
mysqli_set_charset($connect, 'utf8');

function h($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function norm_img($p){
  $p = trim((string)$p);
  if ($p === '') return 'vahicle/car2.jpg';
  return ltrim(str_replace('\\', '/', $p), '/');
}

function fetch_all($conn, $sql, $types = '', $params = []) {
  $stmt = mysqli_prepare($conn, $sql);
  if (!$stmt) {
    die('Prepare failed: ' . mysqli_error($conn));
  }
  if ($types !== '') {
    $refs = [$types];
    foreach ($params as $k => &$v) {
      $refs[] = &$v;
    }
    call_user_func_array([$stmt, 'bind_param'], $refs);
  }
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

$provinces  = fetch_all($connect, 'SELECT province_id, province_name FROM province ORDER BY province_name');
$shops      = fetch_all($connect, 'SELECT shop_id, province_id, shop_name FROM rentalshop ORDER BY shop_name');
$categories = fetch_all($connect, 'SELECT category_id, category_name FROM vehiclecategory ORDER BY category_name');
$types      = fetch_all($connect, 'SELECT vehicle_type_id, type_name FROM vehicletype ORDER BY type_name');
$brands     = fetch_all($connect, "SELECT DISTINCT brard AS brand FROM vahicle WHERE brard IS NOT NULL AND brard<>'' ORDER BY brard");

$province_id     = trim($_GET['province_id'] ?? '');
$shop_id         = trim($_GET['shop_id'] ?? '');
$category_id     = trim($_GET['category_id'] ?? '');
$vehicle_type_id = trim($_GET['vehicle_type_id'] ?? '');
$brand           = trim($_GET['brand'] ?? '');
$minp            = trim($_GET['min_price'] ?? '');
$maxp            = trim($_GET['max_price'] ?? '');

$sql = "
SELECT
  v.vahicle_id,
  v.brard,
  v.model,
  v.price_per_day,
  v.price_hour,
  v.image,
  v.status,
  v.shop_id,
  v.category_id,
  v.vehicle_type_id,
  s.shop_name,
  s.phone AS shop_phone,
  p.province_name,
  c.category_name,
  t.type_name
FROM vahicle v
LEFT JOIN rentalshop s ON s.shop_id = v.shop_id
LEFT JOIN province p ON p.province_id = s.province_id
LEFT JOIN vehiclecategory c ON c.category_id = v.category_id
LEFT JOIN vehicletype t ON t.vehicle_type_id = v.vehicle_type_id
WHERE 1=1
";

$params = [];
$typesBind = '';

if ($province_id !== '' && ctype_digit($province_id)) {
  $sql .= ' AND v.shop_id IN (SELECT shop_id FROM rentalshop WHERE province_id = ?)';
  $params[] = (int)$province_id;
  $typesBind .= 'i';

  if ($shop_id !== '') {
    $ok = false;
    foreach ($shops as $s) {
      if ((string)$s['shop_id'] === (string)$shop_id && (string)$s['province_id'] === (string)$province_id) {
        $ok = true;
        break;
      }
    }
    if (!$ok) {
      $shop_id = '';
    }
  }
}

if ($shop_id !== '' && ctype_digit($shop_id)) {
  $sql .= ' AND v.shop_id = ?';
  $params[] = (int)$shop_id;
  $typesBind .= 'i';
}

if ($category_id !== '' && ctype_digit($category_id)) {
  $sql .= ' AND v.category_id = ?';
  $params[] = (int)$category_id;
  $typesBind .= 'i';
}

if ($vehicle_type_id !== '' && ctype_digit($vehicle_type_id)) {
  $sql .= ' AND v.vehicle_type_id = ?';
  $params[] = (int)$vehicle_type_id;
  $typesBind .= 'i';
}

if ($brand !== '') {
  $sql .= ' AND v.brard = ?';
  $params[] = $brand;
  $typesBind .= 's';
}

if ($minp !== '' && is_numeric($minp)) {
  $sql .= ' AND v.price_per_day >= ?';
  $params[] = (float)$minp;
  $typesBind .= 'd';
}

if ($maxp !== '' && is_numeric($maxp)) {
  $sql .= ' AND v.price_per_day <= ?';
  $params[] = (float)$maxp;
  $typesBind .= 'd';
}

$sql .= ' ORDER BY v.vahicle_id DESC';

$stmt = mysqli_prepare($connect, $sql);
if (!$stmt) {
  die('Prepare failed: ' . mysqli_error($connect));
}
if (!empty($params)) {
  $refs = [$typesBind];
  foreach ($params as $k => &$v) {
    $refs[] = &$v;
  }
  call_user_func_array([$stmt, 'bind_param'], $refs);
}
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
?>
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>หน้าหลัก</title>
<link rel="stylesheet" href="styles.css?v=2" />
</head>
<body>

<?php include 'header.php'; ?>

<section class="hero">
  <div class="hero-content">
    <h1>เช่ารถอย่างง่ายดาย</h1>
    <p>ค้นหารถจาก จังหวัด / สาขา / หมวดหมู่ / ประเภทรถ / แบรนด์ / ราคา</p>

    <form method="GET" action="index.php#cars">
      <div class="search-grid">
        <select name="province_id" id="provinceSelect">
          <option value="">จังหวัดทั้งหมด</option>
          <?php foreach ($provinces as $p): ?>
            <option value="<?php echo h($p['province_id']); ?>" <?php echo ($province_id == $p['province_id']) ? 'selected' : ''; ?>>
              <?php echo h($p['province_name']); ?>
            </option>
          <?php endforeach; ?>
        </select>

        <select name="shop_id" id="shopSelect">
          <option value="">สาขาทั้งหมด</option>
          <?php foreach ($shops as $s): ?>
            <option value="<?php echo h($s['shop_id']); ?>" data-province="<?php echo h($s['province_id']); ?>" <?php echo ($shop_id == $s['shop_id']) ? 'selected' : ''; ?>>
              <?php echo h($s['shop_name']); ?>
            </option>
          <?php endforeach; ?>
        </select>

        <select name="category_id">
          <option value="">หมวดหมู่ทั้งหมด</option>
          <?php foreach ($categories as $c): ?>
            <option value="<?php echo h($c['category_id']); ?>" <?php echo ($category_id == $c['category_id']) ? 'selected' : ''; ?>>
              <?php echo h($c['category_name']); ?>
            </option>
          <?php endforeach; ?>
        </select>

        <select name="vehicle_type_id">
          <option value="">ประเภทรถทั้งหมด</option>
          <?php foreach ($types as $t): ?>
            <option value="<?php echo h($t['vehicle_type_id']); ?>" <?php echo ($vehicle_type_id == $t['vehicle_type_id']) ? 'selected' : ''; ?>>
              <?php echo h($t['type_name']); ?>
            </option>
          <?php endforeach; ?>
        </select>

        <select name="brand">
          <option value="">แบรนด์ทั้งหมด</option>
          <?php foreach ($brands as $b): ?>
            <option value="<?php echo h($b['brand']); ?>" <?php echo ($brand == $b['brand']) ? 'selected' : ''; ?>>
              <?php echo h($b['brand']); ?>
            </option>
          <?php endforeach; ?>
        </select>

        <input type="number" name="min_price" placeholder="ราคาต่ำสุด/วัน" value="<?php echo h($minp); ?>">
        <input type="number" name="max_price" placeholder="ราคาสูงสุด/วัน" value="<?php echo h($maxp); ?>">

        <button type="submit">ค้นหา</button>
      </div>

      <div style="margin-top:10px;">
        <a href="index.php#cars" style="color:#fff;text-decoration:underline;">ล้างตัวกรอง</a>
      </div>
    </form>
  </div>
</section>

<section class="car-listings" id="cars">
  <div class="container">
    <h2>รถแนะนำ</h2>

    <div class="car-grid">
      <?php if ($result && mysqli_num_rows($result) > 0): ?>
        <?php while ($row = mysqli_fetch_assoc($result)): ?>
          <?php
            $title = trim(($row['brard'] ?? '') . ' ' . ($row['model'] ?? ''));
            $img = norm_img($row['image'] ?? '');
          ?>
          <div class="car-card">
            <div class="car-card__image">
              <img src="<?php echo h($img); ?>" alt="<?php echo h($title); ?>" loading="lazy"
                   onerror="this.onerror=null;this.src='vahicle/car2.jpg';">
            </div>

            <div class="car-card__info">
              <h3><?php echo h($title); ?></h3>
              <p>จังหวัด: <?php echo h($row['province_name'] ?? '-'); ?> | สาขา: <?php echo h($row['shop_name'] ?? '-'); ?></p>
              <p>หมวดหมู่: <?php echo h($row['category_name'] ?? '-'); ?> | ประเภท: <?php echo h($row['type_name'] ?? '-'); ?></p>
              <p class="status">สถานะ: <?php echo h($row['status'] ?? '-'); ?></p>
              <p>ราคา: <?php echo h($row['price_per_day'] ?? '-'); ?> บาท/วัน</p>
              <button onclick="window.location.href='booking.php?id=<?php echo urlencode($row['vahicle_id']); ?>'">จองตอนนี้</button>
            </div>
          </div>
        <?php endwhile; ?>
      <?php else: ?>
        <p style="text-align:center;">ไม่พบรถที่ตรงเงื่อนไข</p>
      <?php endif; ?>
    </div>
  </div>
</section>

<script>
const province = document.getElementById('provinceSelect');
const shop = document.getElementById('shopSelect');

function filterShops(resetShop) {
  const pid = province.value;
  [...shop.options].forEach((o, i) => {
    if (i === 0) return;
    const ok = (!pid || o.dataset.province === pid);
    o.hidden = !ok;
  });
  if (resetShop) {
    shop.value = '';
  }
}

filterShops(false);
province.addEventListener('change', () => filterShops(true));
</script>

</body>
</html>




