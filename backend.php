<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
mysqli_report(MYSQLI_REPORT_OFF);

$secret_key = getenv('APP_SECRET') ?: 'wellnest_vercel_secret_key_2026';

// Keep sessions & flash alerts alive across stateless Vercel serverless functions
if (empty($_SESSION['user_id']) && !empty($_COOKIE['wn_auth'])) {
    $parts = explode('|', base64_decode($_COOKIE['wn_auth']), 3);
    if (count($parts) === 3) {
        list($uid, $uname, $sig) = $parts;
        if (hash_equals(hash_hmac('sha256', "$uid|$uname", $secret_key), $sig)) {
            $_SESSION['user_id'] = (int)$uid;
            $_SESSION['user_name'] = $uname;
        }
    }
}
if (empty($_SESSION['flash_msg']) && !empty($_COOKIE['wn_flash'])) {
    $f = json_decode(base64_decode($_COOKIE['wn_flash']), true);
    if (is_array($f)) {
        $_SESSION['flash_msg'] = $f['m'] ?? '';
        $_SESSION['flash_type'] = $f['t'] ?? 'success';
    }
    setcookie('wn_flash', '', time() - 3600, '/');
}

function persistAuthCookie($uid, $uname) {
    global $secret_key;
    $sig = hash_hmac('sha256', "$uid|$uname", $secret_key);
    $is_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    setcookie('wn_auth', base64_encode("$uid|$uname|$sig"), time() + 86400 * 7, '/', '', $is_https, true);
}

// Detect Vercel Cloud DB variables (supports manual DB_* or Vercel Marketplace TIDB_* / MYSQL_*)
$cloud_host = getenv('DB_HOST') ?: getenv('TIDB_HOST') ?: getenv('MYSQL_HOST');

if ($cloud_host) {
    $db_port = (int)(getenv('DB_PORT') ?: getenv('TIDB_PORT') ?: getenv('MYSQL_PORT') ?: 4000);
    $db_user = getenv('DB_USER') ?: getenv('TIDB_USER') ?: getenv('MYSQL_USER') ?: 'root';
    $db_pass = getenv('DB_PASS') ?: getenv('TIDB_PASSWORD') ?: getenv('MYSQL_PASSWORD') ?: '';
    $db_name = getenv('DB_NAME') ?: getenv('TIDB_DATABASE') ?: getenv('MYSQL_DATABASE') ?: 'test';

    $conn = mysqli_init();
    mysqli_ssl_set($conn, NULL, NULL, NULL, NULL, NULL);
    $ok = @mysqli_real_connect($conn, $cloud_host, $db_user, $db_pass, $db_name, $db_port, NULL, MYSQLI_CLIENT_SSL);
    if (!$ok) {
        $conn = @new mysqli($cloud_host, $db_user, $db_pass, $db_name, $db_port);
    }
} else {
    // Local XAMPP fallback (Port 3307 or 3306)
    $conn = @new mysqli("127.0.0.1", "root", "", "wellnest_db", 3307);
    if ($conn->connect_error) {
        $conn = @new mysqli("127.0.0.1", "root", "", "wellnest_db", 3306);
    }
}

if (!$conn || $conn->connect_error) {
    die("<div style='font-family:sans-serif;max-width:600px;margin:40px auto;padding:24px;background:#EAF4F4;color:#1B4332;border:1px solid #CCE3DE;border-radius:12px;'>
        <h3>🌱 Almost Live! Connect Your Cloud MySQL Database</h3>
        <p style='margin-top:8px;'>In your <strong>Vercel Project → Storage</strong> (or <strong>Settings → Environment Variables</strong>), add a free <strong>TiDB Cloud</strong> database or set <code>DB_HOST</code>, <code>DB_PORT</code>, <code>DB_USER</code>, <code>DB_PASS</code>, and <code>DB_NAME</code>, then redeploy.</p>
    </div>");
}
$conn->set_charset("utf8mb4");

// Auto-initialize the 4 tables & starter tips on first cloud visit if empty
if (@$conn->query("SELECT 1 FROM wellness_tips LIMIT 1") === false) {
    $conn->query("CREATE TABLE IF NOT EXISTS users (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, email VARCHAR(150) NOT NULL UNIQUE, password VARCHAR(255) NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
    $conn->query("CREATE TABLE IF NOT EXISTS wellness_logs (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, log_date DATE NOT NULL, water_glasses INT DEFAULT 0, sleep_hours DECIMAL(4,1) DEFAULT 0.0, steps INT DEFAULT 0, mood VARCHAR(20) DEFAULT 'Happy', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY unique_user_day (user_id, log_date))");
    $conn->query("CREATE TABLE IF NOT EXISTS feedback (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, email VARCHAR(150) NOT NULL, message TEXT NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
    $conn->query("CREATE TABLE IF NOT EXISTS wellness_tips (id INT AUTO_INCREMENT PRIMARY KEY, category VARCHAR(50) NOT NULL, title VARCHAR(150) NOT NULL, description TEXT NOT NULL)");
    $conn->query("INSERT INTO wellness_tips (category, title, description) VALUES
        ('Hydration','Morning Hydration Kickstart','Drink one full glass of water right after waking up to rehydrate your body and boost focus.'),
        ('Hydration','Follow the 8-Glass Rule','Aim for at least 8 glasses (2 liters) of water spaced evenly across the day.'),
        ('Sleep','Consistent Sleep Window','Go to bed and wake up at the same time daily to strengthen your natural circadian rhythm.'),
        ('Sleep','30-Minute Screen Sunset','Step away from phones and laptops 30 minutes before sleep so your brain produces melatonin.'),
        ('Movement','Hourly 5-Minute Stretch','Stand up and walk for 5 minutes after every hour of study or desk work.'),
        ('Movement','Target 7,000+ Daily Steps','A brisk 30-minute walk combined with daily errands supports heart health and energy.'),
        ('Mindfulness','4-4-4-4 Box Breathing','Inhale 4s, hold 4s, exhale 4s, and hold 4s whenever exam or work stress builds up.'),
        ('Nutrition','Balanced Whole-Food Plates','Include seasonal fruits, leafy greens, and protein to prevent afternoon energy crashes.'),
        ('Environment','Check AQI Before Outdoor Runs','When AQI exceeds 100, swap heavy outdoor cardio for indoor stretching.')");
}

function setFlash($message, $type = "success") {
    $_SESSION['flash_msg'] = $message;
    $_SESSION['flash_type'] = $type;
    setcookie('wn_flash', base64_encode(json_encode(['m' => $message, 't' => $type])), time() + 60, '/');
}

function registerUser($conn, $name, $email, $password) {
    $check = $conn->prepare("SELECT id FROM users WHERE email = ?");
    $check->bind_param("s", $email);
    $check->execute();
    $check->store_result();
    if ($check->num_rows > 0) { $check->close(); return "Email already registered. Please log in."; }
    $check->close();

    $hashed = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $conn->prepare("INSERT INTO users (name, email, password) VALUES (?, ?, ?)");
    $stmt->bind_param("sss", $name, $email, $hashed);
    if ($stmt->execute()) {
        $uid = $stmt->insert_id;
        $_SESSION['user_id'] = $uid;
        $_SESSION['user_name'] = $name;
        persistAuthCookie($uid, $name);
        $stmt->close();
        return true;
    }
    $stmt->close();
    return "Registration failed. Please try again.";
}

function loginUser($conn, $email, $password) {
    $stmt = $conn->prepare("SELECT id, name, password FROM users WHERE email = ?");
    $stmt->bind_param("s", $email);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($user && password_verify($password, $user['password'])) {
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['user_name'] = $user['name'];
        persistAuthCookie($user['id'], $user['name']);
        return true;
    }
    return false;
}

function adjustWater($conn, $user_id, $delta) {
    if ($delta > 0) {
        $stmt = $conn->prepare("INSERT INTO wellness_logs (user_id, log_date, water_glasses, sleep_hours, steps, mood) VALUES (?, CURDATE(), 1, 0.0, 0, 'Happy') ON DUPLICATE KEY UPDATE water_glasses = water_glasses + 1");
    } else {
        $stmt = $conn->prepare("UPDATE wellness_logs SET water_glasses = GREATEST(0, water_glasses - 1) WHERE user_id = ? AND log_date = CURDATE()");
    }
    $stmt->bind_param("i", $user_id);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

function saveWellnessLog($conn, $user_id, $water, $sleep, $steps, $mood) {
    if (!in_array($mood, ['Happy', 'Neutral', 'Sad'], true)) $mood = 'Happy';
    $stmt = $conn->prepare("INSERT INTO wellness_logs (user_id, log_date, water_glasses, sleep_hours, steps, mood) VALUES (?, CURDATE(), ?, ?, ?, ?) ON DUPLICATE KEY UPDATE water_glasses=VALUES(water_glasses), sleep_hours=VALUES(sleep_hours), steps=VALUES(steps), mood=VALUES(mood)");
    $stmt->bind_param("iidis", $user_id, $water, $sleep, $steps, $mood);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

function deleteWellnessLog($conn, $user_id, $log_date) {
    $stmt = $conn->prepare("DELETE FROM wellness_logs WHERE user_id = ? AND log_date = ?");
    $stmt->bind_param("is", $user_id, $log_date);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

function getTodayWellness($conn, $user_id) {
    $stmt = $conn->prepare("SELECT water_glasses, sleep_hours, steps, mood FROM wellness_logs WHERE user_id = ? AND log_date = CURDATE()");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: ['water_glasses' => 0, 'sleep_hours' => 0.0, 'steps' => 0, 'mood' => 'Happy'];
}

function getRecentLogs($conn, $user_id) {
    $stmt = $conn->prepare("SELECT log_date, water_glasses, sleep_hours, steps, mood FROM wellness_logs WHERE user_id = ? ORDER BY log_date DESC LIMIT 7");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function getWeeklyStats($conn, $user_id) {
    $stmt = $conn->prepare("SELECT COUNT(*) AS days_logged, COALESCE(ROUND(AVG(water_glasses),1),0) AS avg_water, COALESCE(ROUND(AVG(sleep_hours),1),0) AS avg_sleep, COALESCE(ROUND(AVG(steps),0),0) AS avg_steps FROM wellness_logs WHERE user_id = ? AND log_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: ['days_logged' => 0, 'avg_water' => 0, 'avg_sleep' => 0, 'avg_steps' => 0];
}

function getWellnessTips($conn) {
    $res = $conn->query("SELECT category, title, description FROM wellness_tips ORDER BY id DESC");
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}

function addWellnessTip($conn, $cat, $title, $desc) {
    if (!in_array($cat, ['Hydration', 'Sleep', 'Movement', 'Mindfulness', 'Nutrition', 'Environment'], true)) $cat = 'Mindfulness';
    $stmt = $conn->prepare("INSERT INTO wellness_tips (category, title, description) VALUES (?, ?, ?)");
    $stmt->bind_param("sss", $cat, $title, $desc);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

function saveFeedback($conn, $name, $email, $message) {
    $stmt = $conn->prepare("INSERT INTO feedback (name, email, message) VALUES (?, ?, ?)");
    $stmt->bind_param("sss", $name, $email, $message);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

function getRecentFeedback($conn) {
    $res = $conn->query("SELECT name, message, DATE_FORMAT(created_at, '%d %b %Y') AS submitted_on FROM feedback ORDER BY id DESC LIMIT 4");
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}

if (isset($_GET['action'])) {
    if ($_GET['action'] === 'logout') {
        session_unset();
        session_destroy();
        setcookie('wn_auth', '', time() - 3600, '/');
        header("Location: index.php?page=home");
        exit;
    }
    if ($_GET['action'] === 'export_csv' && isset($_SESSION['user_id'])) {
        $uid = (int)$_SESSION['user_id'];
        $stmt = $conn->prepare("SELECT log_date, water_glasses, sleep_hours, steps, mood FROM wellness_logs WHERE user_id = ? ORDER BY log_date DESC");
        $stmt->bind_param("i", $uid);
        $stmt->execute();
        $res = $stmt->get_result();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="wellnest_logs.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Date', 'Water (Glasses)', 'Sleep (Hours)', 'Steps', 'Mood']);
        while ($r = $res->fetch_assoc()) fputcsv($out, $r);
        fclose($out);
        $stmt->close();
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];
    if ($action === 'signup') {
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $pass = $_POST['password'] ?? '';
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($pass) < 6) {
            setFlash("Enter a valid name, email, and 6+ character password.", "error");
        } else {
            $res = registerUser($conn, $name, $email, $pass);
            $res === true ? setFlash("Welcome to WellNest, " . htmlspecialchars($name) . "!") : setFlash($res, "error");
        }
        header("Location: index.php?page=dashboard"); exit;
    }
    if ($action === 'login') {
        if (loginUser($conn, trim($_POST['email'] ?? ''), $_POST['password'] ?? '')) {
            setFlash("Welcome back, " . htmlspecialchars($_SESSION['user_name']) . "!");
        } else {
            setFlash("Invalid email or password.", "error");
        }
        header("Location: index.php?page=dashboard"); exit;
    }
    if ($action === 'add_water' && isset($_SESSION['user_id'])) {
        adjustWater($conn, (int)$_SESSION['user_id'], 1);
        setFlash("+1 glass of water logged!");
        header("Location: index.php?page=dashboard"); exit;
    }
    if ($action === 'remove_water' && isset($_SESSION['user_id'])) {
        adjustWater($conn, (int)$_SESSION['user_id'], -1);
        setFlash("-1 glass adjusted.");
        header("Location: index.php?page=dashboard"); exit;
    }
    if ($action === 'save_wellness' && isset($_SESSION['user_id'])) {
        $w = max(0, (int)($_POST['water_glasses'] ?? 0));
        $sl = max(0, min(24, (float)($_POST['sleep_hours'] ?? 0)));
        $st = max(0, (int)($_POST['steps'] ?? 0));
        $m = $_POST['mood'] ?? 'Happy';
        saveWellnessLog($conn, (int)$_SESSION['user_id'], $w, $sl, $st, $m) ? setFlash("Today's wellness log saved!") : setFlash("Save failed.", "error");
        header("Location: index.php?page=dashboard"); exit;
    }
    if ($action === 'delete_log' && isset($_SESSION['user_id'])) {
        deleteWellnessLog($conn, (int)$_SESSION['user_id'], $_POST['log_date'] ?? '');
        setFlash("Wellness log deleted.");
        header("Location: index.php?page=dashboard"); exit;
    }
    if ($action === 'add_tip' && isset($_SESSION['user_id'])) {
        $t = trim($_POST['title'] ?? ''); $d = trim($_POST['description'] ?? '');
        if ($t !== '' && $d !== '' && addWellnessTip($conn, $_POST['category'] ?? 'Mindfulness', $t, $d)) {
            setFlash("Community wellness tip added to MySQL!");
        } else {
            setFlash("Please fill in all tip fields.", "error");
        }
        header("Location: index.php?page=tips"); exit;
    }
    if ($action === 'contact') {
        $n = trim($_POST['name'] ?? ''); $e = trim($_POST['email'] ?? ''); $msg = trim($_POST['message'] ?? '');
        if ($n !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) && $msg !== '' && saveFeedback($conn, $n, $e, $msg)) {
            setFlash("Thank you! Your feedback has been saved to MySQL.");
        } else {
            setFlash("Please enter a valid name, email, and message.", "error");
        }
        header("Location: index.php?page=contact"); exit;
    }
}