<?php
session_start();
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}
function go_home() {
    header('Location: index.php');
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

try {
    // Default XAMPP credentials: username root, blank password.
    $conn = new mysqli('localhost', 'root', '');
    $conn->set_charset('utf8mb4');

    $conn->query("CREATE DATABASE IF NOT EXISTS campus_portal
        CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $conn->select_db('campus_portal');

    $conn->query("CREATE TABLE IF NOT EXISTS items (
        id INT AUTO_INCREMENT PRIMARY KEY,
        item_name VARCHAR(100) NOT NULL,
        status VARCHAR(20) NOT NULL,
        location VARCHAR(100) NOT NULL,
        contact VARCHAR(100) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (Exception $ex) {
    $db_error = $ex->getMessage();
}

// CREATE and DELETE actions
if (isset($conn) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'], $token)) {
        $_SESSION['flash'] = ['type' => 'error', 'message' => 'Session expired. Please try again.'];
        go_home();
    }

    if (isset($_POST['add_item'])) {
        $name = trim($_POST['item_name'] ?? '');
        $status = $_POST['status'] ?? '';
        $location = trim($_POST['location'] ?? '');
        $contact = trim($_POST['contact'] ?? '');

        if ($name === '' || $location === '' || $contact === '' ||
            !in_array($status, ['Lost', 'Found'], true)) {
            $_SESSION['flash'] = ['type' => 'error', 'message' => 'Please complete all fields correctly.'];
        } elseif (mb_strlen($name) > 100 || mb_strlen($location) > 100 || mb_strlen($contact) > 100) {
            $_SESSION['flash'] = ['type' => 'error', 'message' => 'Each field must be 100 characters or fewer.'];
        } else {
            $stmt = $conn->prepare(
                'INSERT INTO items (item_name, status, location, contact) VALUES (?, ?, ?, ?)'
            );
            $stmt->bind_param('ssss', $name, $status, $location, $contact);
            $stmt->execute();
            $stmt->close();
            $_SESSION['flash'] = ['type' => 'success', 'message' => 'Your listing has been posted.'];
        }
        go_home();
    }

    if (isset($_POST['resolve_item'])) {
        $id = filter_var($_POST['item_id'] ?? null, FILTER_VALIDATE_INT);
        if ($id && $id > 0) {
            $stmt = $conn->prepare('DELETE FROM items WHERE id = ?');
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $deleted = $stmt->affected_rows;
            $stmt->close();
            $_SESSION['flash'] = $deleted
                ? ['type' => 'success', 'message' => 'Listing marked as resolved and removed.']
                : ['type' => 'error', 'message' => 'Listing was not found.'];
        } else {
            $_SESSION['flash'] = ['type' => 'error', 'message' => 'Invalid listing selected.'];
        }
        go_home();
    }
}

// READ action with optional search and status filter
$search = trim($_GET['q'] ?? '');
$filter = $_GET['status'] ?? 'All';
$items = [];

if (isset($conn)) {
    if (!in_array($filter, ['All', 'Lost', 'Found'], true)) {
        $filter = 'All';
    }

    if ($search !== '' && $filter !== 'All') {
        $stmt = $conn->prepare(
            'SELECT * FROM items
             WHERE (item_name LIKE ? OR location LIKE ?) AND status = ?
             ORDER BY id DESC'
        );
        $like = '%' . $search . '%';
        $stmt->bind_param('sss', $like, $like, $filter);
    } elseif ($search !== '') {
        $stmt = $conn->prepare(
            'SELECT * FROM items
             WHERE item_name LIKE ? OR location LIKE ?
             ORDER BY id DESC'
        );
        $like = '%' . $search . '%';
        $stmt->bind_param('ss', $like, $like);
    } elseif ($filter !== 'All') {
        $stmt = $conn->prepare('SELECT * FROM items WHERE status = ? ORDER BY id DESC');
        $stmt->bind_param('s', $filter);
    } else {
        $stmt = $conn->prepare('SELECT * FROM items ORDER BY id DESC');
    }

    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $items[] = $row;
    }
    $stmt->close();
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>UniFind | Campus Lost &amp; Found</title>
<style>
*{box-sizing:border-box}
body{margin:0;font-family:Arial,Helvetica,sans-serif;background:#f4f7fb;color:#172033;line-height:1.5}
.topbar{background:#173b70;color:#fff;padding:22px 20px}
.topbar-inner,.container{width:min(1100px,92%);margin:0 auto}
.brand{margin:0;font-size:28px}.tagline{margin:4px 0 0;color:#d9e7ff;font-size:14px}
.hero{padding:34px 0 20px}.hero h2{margin:0 0 7px;font-size:27px}.hero p{margin:0;color:#64748b}
.layout{display:grid;grid-template-columns:340px minmax(0,1fr);gap:22px;align-items:start;padding-bottom:45px}
.panel{background:#fff;border:1px solid #e3eaf3;border-radius:13px;padding:22px;box-shadow:0 5px 18px rgba(20,45,80,.05)}
.panel h3{margin:0 0 17px;font-size:19px}
label{display:block;margin:13px 0 6px;font-size:13px;font-weight:bold;color:#334155}
input,select{width:100%;padding:11px 12px;border:1px solid #cbd5e1;border-radius:7px;font:inherit;color:#172033;background:#fff}
input:focus,select:focus{outline:2px solid #bfdbfe;border-color:#3976c6}
.primary-btn{width:100%;margin-top:18px;border:0;border-radius:7px;padding:12px 15px;background:#2463b5;color:#fff;font-size:15px;font-weight:bold;cursor:pointer}
.primary-btn:hover{background:#194f98}
.toolbar{display:flex;gap:10px;margin-bottom:16px}.toolbar input{flex:1;min-width:0}.toolbar select{width:125px}
.search-btn{border:0;border-radius:7px;padding:0 16px;background:#173b70;color:#fff;font-weight:bold;cursor:pointer}
.table-wrap{overflow-x:auto}table{width:100%;border-collapse:collapse;min-width:620px}
th,td{padding:13px 11px;border-bottom:1px solid #edf1f6;text-align:left;font-size:14px}
th{color:#64748b;font-size:12px;text-transform:uppercase;letter-spacing:.5px;background:#f8fafc}
tr:last-child td{border-bottom:0}
.status{display:inline-block;padding:4px 9px;border-radius:20px;font-size:12px;font-weight:bold}
.lost{background:#fff0ed;color:#bd442e}.found{background:#e8f8ef;color:#187344}
.resolve-btn{border:1px solid #cbd5e1;border-radius:6px;background:#fff;color:#334155;padding:7px 10px;font-size:12px;cursor:pointer}
.resolve-btn:hover{background:#f1f5f9}.empty{padding:30px 12px;text-align:center;color:#64748b}
.flash{padding:12px 14px;border-radius:8px;margin-bottom:17px;font-size:14px}
.flash.success{color:#166534;background:#dcfce7}.flash.error{color:#991b1b;background:#fee2e2}
.hint{margin:12px 0 0;font-size:12px;color:#64748b}
footer{padding:20px;text-align:center;color:#718096;font-size:13px}
@media(max-width:800px){.layout{grid-template-columns:1fr}.hero{padding-top:25px}}
@media(max-width:480px){.toolbar{flex-wrap:wrap}.toolbar input{flex-basis:100%}.toolbar select{flex:1}.search-btn{min-height:42px}.panel{padding:17px}}
</style>
</head>
<body>
<header class="topbar">
  <div class="topbar-inner">
    <h1 class="brand">UniFind</h1>
    <p class="tagline">Campus Lost &amp; Found Board</p>
  </div>
</header>

<main class="container">
  <section class="hero">
    <h2>Lost something? Found something?</h2>
    <p>Post a listing and help reunite campus items with their owners.</p>
  </section>

  <?php if (isset($db_error)): ?>
    <div class="flash error">
      <strong>Database connection failed.</strong><br>
      Start MySQL in XAMPP and check your database credentials.<br>
      <small><?php echo e($db_error); ?></small>
    </div>
  <?php else: ?>
    <?php if ($flash): ?>
      <div class="flash <?php echo e($flash['type']); ?>"><?php echo e($flash['message']); ?></div>
    <?php endif; ?>

    <section class="layout">
      <div class="panel">
        <h3>Post an item</h3>
        <form method="POST" action="index.php">
          <input type="hidden" name="csrf_token" value="<?php echo e($_SESSION['csrf_token']); ?>">
          <label for="item_name">Item name</label>
          <input type="text" id="item_name" name="item_name" maxlength="100" placeholder="e.g. Black water bottle" required>

          <label for="status">Listing type</label>
          <select id="status" name="status" required>
            <option value="Lost">Lost</option>
            <option value="Found">Found</option>
          </select>

          <label for="location">Location</label>
          <input type="text" id="location" name="location" maxlength="100" placeholder="e.g. Library, Block A" required>

          <label for="contact">Contact details</label>
          <input type="text" id="contact" name="contact" maxlength="100" placeholder="Email or phone number" required>

          <button class="primary-btn" type="submit" name="add_item">Post listing</button>
          <p class="hint">Contact details are visible to people who can access this board.</p>
        </form>
      </div>

      <div class="panel">
        <h3>Recent listings</h3>
        <form class="toolbar" method="GET" action="index.php">
          <input type="search" name="q" value="<?php echo e($search); ?>" placeholder="Search item or location...">
          <select name="status" aria-label="Filter by status">
            <option value="All" <?php echo $filter === 'All' ? 'selected' : ''; ?>>All items</option>
            <option value="Lost" <?php echo $filter === 'Lost' ? 'selected' : ''; ?>>Lost</option>
            <option value="Found" <?php echo $filter === 'Found' ? 'selected' : ''; ?>>Found</option>
          </select>
          <button class="search-btn" type="submit">Search</button>
        </form>

        <div class="table-wrap">
          <table>
            <thead><tr><th>Item</th><th>Status</th><th>Location</th><th>Contact</th><th>Posted</th><th>Action</th></tr></thead>
            <tbody>
            <?php if (count($items) > 0): ?>
              <?php foreach ($items as $item): ?>
                <tr>
                  <td><strong><?php echo e($item['item_name']); ?></strong></td>
                  <td><span class="status <?php echo strtolower(e($item['status'])); ?>"><?php echo e($item['status']); ?></span></td>
                  <td><?php echo e($item['location']); ?></td>
                  <td><?php echo e($item['contact']); ?></td>
                  <td><?php echo e(date('d M Y', strtotime($item['created_at']))); ?></td>
                  <td>
                    <form method="POST" action="index.php" onsubmit="return confirm('Mark this listing as resolved? It will be removed.');">
                      <input type="hidden" name="csrf_token" value="<?php echo e($_SESSION['csrf_token']); ?>">
                      <input type="hidden" name="item_id" value="<?php echo (int)$item['id']; ?>">
                      <button class="resolve-btn" type="submit" name="resolve_item">Resolved</button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php else: ?>
              <tr><td colspan="6" class="empty">No listings found. Be the first to post one!</td></tr>
            <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </section>
  <?php endif; ?>
</main>

<footer>UniFind &copy; <?php echo date('Y'); ?> · A campus community project</footer>
</body>
</html>
