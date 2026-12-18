
<?php
header("Content-Type: application/json; charset=UTF-8");

$host = "localhost";
$dbname = "build_mate";
$username = "root";
$password = "";

function sendJSON($data, $status = 200) {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// เชื่อมต่อฐานข้อมูล
try {
    $pdo = new PDO(
        "mysql:host=$host;dbname=$dbname;charset=utf8mb4",
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]
    );
} catch (PDOException $e) {
    sendJSON(["error" => "เชื่อมต่อฐานข้อมูลไม่ได้: " . $e->getMessage()], 500);
}

// รับข้อมูลตัวเลข
function getNumber($data, $key, $min = 0) {
    if (!isset($data[$key]) || $data[$key] === "" ||
        !is_numeric($data[$key])) {
        sendJSON(["error" => "กรุณาตรวจสอบข้อมูล " . $key], 400);
    }

    $value = (float)$data[$key];

    if (!is_finite($value) || $value < $min) {
        sendJSON(["error" => "ค่า " . $key . " ไม่ถูกต้อง"], 400);
    }

    return $value;
}

// ==================================
// GET : โหลดประวัติ
// ==================================

if ($_SERVER["REQUEST_METHOD"] === "GET") {
    try {
        $stmt = $pdo->query("
            SELECT id, work_type, volume, total_price, created_at
            FROM calculation_history_v2
            ORDER BY id DESC
            LIMIT 50
        ");

        sendJSON([
            "success" => true,
            "history" => $stmt->fetchAll()
        ]);

    } catch (PDOException $e) {
        sendJSON(["error" => "โหลดประวัติไม่ได้: " . $e->getMessage()], 500);
    }
}

// ==================================
// POST : คำนวณวัสดุ
// ==================================

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    sendJSON(["error" => "ไม่รองรับคำสั่งนี้"], 405);
}

$data = json_decode(file_get_contents("php://input"), true);

if (!is_array($data)) {
    sendJSON(["error" => "ข้อมูลที่ส่งมาไม่ถูกต้อง"], 400);
}

$type = $data["type"] ?? "";

$allowed = ["mix", "ready", "soil", "sand", "stone"];

if (!in_array($type, $allowed, true)) {
    sendJSON(["error" => "ประเภทงานไม่ถูกต้อง"], 400);
}

// รับขนาดพื้นที่
$width = getNumber($data, "width", 0.000001);
$length = getNumber($data, "length", 0.000001);
$thickness = getNumber($data, "thickness", 0.000001);
$waste = getNumber($data, "waste", 0);

if ($waste > 100) {
    sendJSON(["error" => "เปอร์เซ็นต์เผื่อวัสดุต้องไม่เกิน 100"], 400);
}

// ปริมาตรรวมเผื่อวัสดุ
$volume = $width * $length * $thickness;
$volume = $volume * (1 + $waste / 100);
$volume = round($volume, 3);

$materials = [];
$totalPrice = 0;

// เพิ่มรายการวัสดุ
function addMaterial(&$materials, &$totalPrice, $name, $quantity, $unit, $cost) {
    $cost = round($cost, 2);

    $materials[] = [
        "name" => $name,
        "quantity" => round($quantity, 3),
        "unit" => $unit,
        "price" => $cost
    ];

    $totalPrice += $cost;
}

// ==================================
// งานผสมคอนกรีตเอง
// ==================================

if ($type === "mix") {

    $ratio = $data["ratio"] ?? "1:2:4";

    $ratios = [
        "1:2:4" => [1, 2, 4],
        "1:2:3" => [1, 2, 3]
    ];

    if (!isset($ratios[$ratio])) {
        sendJSON(["error" => "สูตรผสมไม่ถูกต้อง"], 400);
    }

    $bagWeight = getNumber($data, "bag_weight", 1);

    if (!in_array($bagWeight, [40, 50])) {
        sendJSON(["error" => "น้ำหนักปูนต้องเป็น 40 หรือ 50 กิโลกรัม"], 400);
    }

    $cementPrice = getNumber($data, "cement_price");
    $sandPrice = getNumber($data, "sand_price");
    $stonePrice = getNumber($data, "stone_price");
    $truck = getNumber($data, "truck", 0.001);

    // ปริมาตรวัสดุแห้งโดยประมาณ
    $dryVolume = $volume * 1.54;

    [$c, $s, $st] = $ratios[$ratio];

    $sum = $c + $s + $st;

    $cementVolume = $dryVolume * $c / $sum;
    $sandVolume = $dryVolume * $s / $sum;
    $stoneVolume = $dryVolume * $st / $sum;

    // คำนวณจำนวนถุงปูน
    $cementKg = $cementVolume * 1440;
    $cementBags = ceil($cementKg / $bagWeight);

    // คำนวณจำนวนรถ
    $sandTrucks = ceil($sandVolume / $truck);
    $stoneTrucks = ceil($stoneVolume / $truck);

    addMaterial(
        $materials, $totalPrice,
        "ปูนซีเมนต์",
        $cementBags,
        "ถุง",
        $cementBags * $cementPrice
    );

    addMaterial(
        $materials, $totalPrice,
        "ทราย",
        $sandVolume,
        "คิว",
        $sandTrucks * $sandPrice
    );

    addMaterial(
        $materials, $totalPrice,
        "หิน",
        $stoneVolume,
        "คิว",
        $stoneTrucks * $stonePrice
    );
}

// ==================================
// คอนกรีตผสมเสร็จ
// ==================================

elseif ($type === "ready") {

    $price = getNumber($data, "ready_price");

    addMaterial(
        $materials, $totalPrice,
        "คอนกรีตผสมเสร็จ",
        $volume,
        "คิว",
        $volume * $price
    );
}

// ==================================
// ดินถม
// ==================================

elseif ($type === "soil") {

    $price = getNumber($data, "soil_price");

    addMaterial(
        $materials, $totalPrice,
        "ดินถม",
        $volume,
        "คิว",
        $volume * $price
    );
}

// ==================================
// ทราย
// ==================================

elseif ($type === "sand") {

    $price = getNumber($data, "sand_price");
    $truck = getNumber($data, "truck", 0.001);

    $trucks = ceil($volume / $truck);

    addMaterial(
        $materials, $totalPrice,
        "ทราย",
        $volume,
        "คิว",
        $trucks * $price
    );
}

// ==================================
// หิน
// ==================================

elseif ($type === "stone") {

    $price = getNumber($data, "stone_price");
    $truck = getNumber($data, "truck", 0.001);

    $trucks = ceil($volume / $truck);

    addMaterial(
        $materials, $totalPrice,
        "หิน",
        $volume,
        "คิว",
        $trucks * $price
    );
}

// ==================================
// บันทึกประวัติ
// ==================================

try {

    $stmt = $pdo->prepare("
        INSERT INTO calculation_history_v2
        (
            work_type,
            width,
            length,
            thickness,
            waste,
            volume,
            total_price,
            materials
        )
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");

    $stmt->execute([
        $type,
        $width,
        $length,
        $thickness,
        $waste,
        $volume,
        round($totalPrice, 2),
        json_encode($materials, JSON_UNESCAPED_UNICODE)
    ]);

} catch (PDOException $e) {

    sendJSON([
        "error" => "บันทึกประวัติไม่สำเร็จ",
        "detail" => $e->getMessage()
    ], 500);
}

// ==================================
// ส่งผลกลับเว็บไซต์
// ==================================

sendJSON([
    "success" => true,
    "volume" => $volume,
    "materials" => $materials,
    "total_price" => round($totalPrice, 2)
]);

?>
