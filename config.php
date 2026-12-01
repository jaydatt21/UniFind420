<?php
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function e($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function redirect(string $path): void {
    header('Location: ' . $path);
    exit;
}

function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verify_csrf(?string $token): bool {
    return is_string($token) && isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

function set_flash(string $type, string $message): void {
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function get_flash(): ?array {
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $flash;
}

function current_user(): ?array {
    return $_SESSION['user'] ?? null;
}

function is_admin(?array $user = null): bool {
    $u = $user ?? current_user();
    return $u !== null && ($u['role'] ?? 'student') === 'admin';
}

function item_categories(): array {
    return [
        'Electronics',
        'ID & Cards',
        'Keys',
        'Books & Notes',
        'Bags & Clothing',
        'Personal Items',
        'Other',
    ];
}

function campus_locations(): array {
    return [
        'Library',
        'Cafeteria',
        'Main Block',
        'Science Block',
        'Hostel A',
        'Hostel B',
        'Sports Complex',
        'Auditorium',
        'Parking Lot',
        'Admin Office',
    ];
}

function handle_image_upload(?array $file): array {
    if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'path' => null, 'error' => null];
    }

    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'path' => null, 'error' => 'Image upload failed. Please try again.'];
    }

    if (($file['size'] ?? 0) > 2 * 1024 * 1024) {
        return ['ok' => false, 'path' => null, 'error' => 'Image must be 2 MB or smaller.'];
    }

    $tmp = $file['tmp_name'] ?? '';
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return ['ok' => false, 'path' => null, 'error' => 'Invalid uploaded image.'];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($tmp);
    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    if (!isset($allowed[$mime]) || @getimagesize($tmp) === false) {
        return ['ok' => false, 'path' => null, 'error' => 'Only JPG, PNG, WebP, or GIF images are allowed.'];
    }

    $upload_dir = __DIR__ . '/uploads';
    if (!is_dir($upload_dir) && !mkdir($upload_dir, 0755, true)) {
        return ['ok' => false, 'path' => null, 'error' => 'Could not create uploads directory.'];
    }

    $filename = bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
    $dest = $upload_dir . '/' . $filename;
    if (!move_uploaded_file($tmp, $dest)) {
        return ['ok' => false, 'path' => null, 'error' => 'Could not save uploaded image.'];
    }

    return ['ok' => true, 'path' => 'uploads/' . $filename, 'error' => null];
}

function delete_uploaded_image(?string $relative_path): void {
    if ($relative_path === null || $relative_path === '') {
        return;
    }
    $clean = basename($relative_path);
    $full_path = __DIR__ . '/uploads/' . $clean;
    if (is_file($full_path)) {
        @unlink($full_path);
    }
}

function require_login(): array {
    global $conn;
    $user = current_user();
    if ($user === null) {
        set_flash('error', 'Please sign in to access UniFind.');
        redirect('login.php');
    }

    if ($conn !== null && isset($user['id'])) {
        $stmt = $conn->prepare('SELECT name, email, role FROM users WHERE id = ? LIMIT 1');
        $stmt->bind_param('i', $user['id']);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            $_SESSION = [];
            set_flash('error', 'Your account is no longer active. Please sign in again.');
            redirect('login.php');
        }
        $user['name'] = $row['name'];
        $user['email'] = $row['email'];
        $user['role'] = $row['role'] ?: 'student';
        $_SESSION['user'] = $user;
    } elseif (!isset($user['role'])) {
        $user['role'] = 'student';
        $_SESSION['user']['role'] = 'student';
    }

    return $user;
}

function require_admin(): array {
    $user = require_login();
    if (!is_admin($user)) {
        set_flash('error', 'Admin access is required to view that page.');
        redirect('index.php');
    }
    return $user;
}

// Ensure CSRF token exists for the active session.
csrf_token();

$conn = null;
$db_error = null;

try {
    // Default XAMPP credentials: username root, blank password.
    $conn = new mysqli('localhost', 'root', '');
    $conn->set_charset('utf8mb4');

    $conn->query(
        "CREATE DATABASE IF NOT EXISTS campus_portal
         CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    );
    $conn->select_db('campus_portal');

    $conn->query(
        "CREATE TABLE IF NOT EXISTS users (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL,
            email VARCHAR(150) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            role VARCHAR(20) NOT NULL DEFAULT 'student',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    // Upgrade existing users table with role column if missing.
    $role_col = $conn->query("SHOW COLUMNS FROM users LIKE 'role'");
    if ($role_col->num_rows === 0) {
        $conn->query("ALTER TABLE users ADD COLUMN role VARCHAR(20) NOT NULL DEFAULT 'student' AFTER password_hash");
    }
    $role_col->close();

    // Seed a default site admin if no admin account exists yet.
    $admin_check = $conn->query("SELECT id FROM users WHERE role = 'admin' LIMIT 1");
    if ($admin_check->num_rows === 0) {
        $default_admin_hash = password_hash('admin123', PASSWORD_DEFAULT);
        $seed_stmt = $conn->prepare(
            "INSERT IGNORE INTO users (name, email, password_hash, role) VALUES (?, ?, ?, 'admin')"
        );
        $admin_name = 'Site Admin';
        $admin_email = 'admin@unifind.edu';
        $seed_stmt->bind_param('sss', $admin_name, $admin_email, $default_admin_hash);
        $seed_stmt->execute();
        $seed_stmt->close();
    }
    $admin_check->close();

    $conn->query(
        "CREATE TABLE IF NOT EXISTS items (
            id INT AUTO_INCREMENT PRIMARY KEY,
            item_name VARCHAR(100) NOT NULL,
            category VARCHAR(50) NOT NULL DEFAULT 'Other',
            description VARCHAR(255) NULL,
            image_path VARCHAR(255) NULL,
            status VARCHAR(20) NOT NULL,
            location VARCHAR(100) NOT NULL,
            contact VARCHAR(100) NOT NULL,
            user_id INT NULL,
            is_resolved TINYINT(1) NOT NULL DEFAULT 0,
            resolved_at TIMESTAMP NULL DEFAULT NULL,
            resolved_by INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_items_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
            CONSTRAINT fk_items_resolver FOREIGN KEY (resolved_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    // Upgrade existing installations created before user accounts or history were added.
    $col_check = $conn->query("SHOW COLUMNS FROM items LIKE 'user_id'");
    if ($col_check->num_rows === 0) {
        $conn->query(
            "ALTER TABLE items
             ADD COLUMN user_id INT NULL AFTER contact,
             ADD CONSTRAINT fk_items_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL"
        );
    }
    $col_check->close();

    $hist_check = $conn->query("SHOW COLUMNS FROM items LIKE 'is_resolved'");
    if ($hist_check->num_rows === 0) {
        $conn->query(
            "ALTER TABLE items
             ADD COLUMN is_resolved TINYINT(1) NOT NULL DEFAULT 0 AFTER user_id,
             ADD COLUMN resolved_at TIMESTAMP NULL DEFAULT NULL AFTER is_resolved,
             ADD COLUMN resolved_by INT NULL AFTER resolved_at,
             ADD CONSTRAINT fk_items_resolver FOREIGN KEY (resolved_by) REFERENCES users(id) ON DELETE SET NULL"
        );
    }
    $hist_check->close();

    $cat_check = $conn->query("SHOW COLUMNS FROM items LIKE 'category'");
    if ($cat_check->num_rows === 0) {
        $conn->query(
            "ALTER TABLE items
             ADD COLUMN category VARCHAR(50) NOT NULL DEFAULT 'Other' AFTER item_name,
             ADD COLUMN description VARCHAR(255) NULL AFTER category"
        );
    }
    $cat_check->close();

    $img_check = $conn->query("SHOW COLUMNS FROM items LIKE 'image_path'");
    if ($img_check->num_rows === 0) {
        $conn->query("ALTER TABLE items ADD COLUMN image_path VARCHAR(255) NULL AFTER description");
    }
    $img_check->close();

    $conn->query(
        "CREATE TABLE IF NOT EXISTS claims (
            id INT AUTO_INCREMENT PRIMARY KEY,
            item_id INT NOT NULL,
            claimant_id INT NOT NULL,
            message VARCHAR(300) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_claims_item FOREIGN KEY (item_id) REFERENCES items(id) ON DELETE CASCADE,
            CONSTRAINT fk_claims_user FOREIGN KEY (claimant_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
} catch (Throwable $ex) {
    $conn = null;
    $db_error = $ex->getMessage();
}
