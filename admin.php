<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';

$admin = require_admin();

if ($conn !== null && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        set_flash('error', 'Session expired. Please try again.');
        redirect('admin.php');
    }

    if (isset($_POST['resolve_item'])) {
        $id = filter_var($_POST['item_id'] ?? null, FILTER_VALIDATE_INT);
        if ($id && $id > 0) {
            $stmt = $conn->prepare(
                'UPDATE items SET is_resolved = 1, resolved_at = NOW(), resolved_by = ? WHERE id = ? AND is_resolved = 0'
            );
            $stmt->bind_param('ii', $admin['id'], $id);
            $stmt->execute();
            $updated = $stmt->affected_rows;
            $stmt->close();
            set_flash(
                $updated > 0 ? 'success' : 'error',
                $updated > 0 ? 'Listing marked as resolved.' : 'Listing was already resolved or not found.'
            );
        }
        redirect('admin.php');
    }

    if (isset($_POST['reopen_item'])) {
        $id = filter_var($_POST['item_id'] ?? null, FILTER_VALIDATE_INT);
        if ($id && $id > 0) {
            $stmt = $conn->prepare(
                'UPDATE items SET is_resolved = 0, resolved_at = NULL, resolved_by = NULL WHERE id = ? AND is_resolved = 1'
            );
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $updated = $stmt->affected_rows;
            $stmt->close();
            set_flash(
                $updated > 0 ? 'success' : 'error',
                $updated > 0 ? 'Listing reopened and moved back to active board.' : 'Listing was already active or not found.'
            );
        }
        redirect('admin.php');
    }

    if (isset($_POST['delete_item'])) {
        $id = filter_var($_POST['item_id'] ?? null, FILTER_VALIDATE_INT);
        if ($id && $id > 0) {
            $img_stmt = $conn->prepare('SELECT image_path FROM items WHERE id = ? LIMIT 1');
            $img_stmt->bind_param('i', $id);
            $img_stmt->execute();
            $img_row = $img_stmt->get_result()->fetch_assoc();
            $img_stmt->close();

            $stmt = $conn->prepare('DELETE FROM items WHERE id = ?');
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $deleted = $stmt->affected_rows;
            $stmt->close();

            if ($deleted > 0 && !empty($img_row['image_path'])) {
                delete_uploaded_image($img_row['image_path']);
            }
            set_flash(
                $deleted > 0 ? 'success' : 'error',
                $deleted > 0 ? 'Listing permanently deleted.' : 'Listing was not found.'
            );
        }
        redirect('admin.php');
    }

    if (isset($_POST['toggle_role'])) {
        $target_id = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
        $new_role = $_POST['new_role'] ?? '';
        if (!$target_id || $target_id <= 0 || !in_array($new_role, ['student', 'admin'], true)) {
            set_flash('error', 'Invalid role update request.');
        } elseif ($target_id === $admin['id']) {
            set_flash('error', 'You cannot change your own admin role.');
        } else {
            $stmt = $conn->prepare('UPDATE users SET role = ? WHERE id = ?');
            $stmt->bind_param('si', $new_role, $target_id);
            $stmt->execute();
            $stmt->close();
            set_flash('success', 'User role updated to ' . ($new_role === 'admin' ? 'Admin / Staff' : 'Student') . '.');
        }
        redirect('admin.php');
    }
}

$search = trim($_GET['q'] ?? '');
$state_filter = $_GET['state'] ?? 'all';
$type_filter = $_GET['type'] ?? 'All';
$sort = $_GET['sort'] ?? 'newest';
$page = max(1, (int)($_GET['page'] ?? 1));
$per_page = 10;

if (!in_array($state_filter, ['all', 'active', 'resolved'], true)) {
    $state_filter = 'all';
}
if (!in_array($type_filter, ['All', 'Lost', 'Found'], true)) {
    $type_filter = 'All';
}
if (!in_array($sort, ['newest', 'oldest', 'location'], true)) {
    $sort = 'newest';
}

$where_sql = ' WHERE 1=1';
$types = '';
$params = [];

if ($search !== '') {
    $where_sql .= ' AND (items.item_name LIKE ? OR items.location LIKE ? OR reporter.name LIKE ?)';
    $like = '%' . $search . '%';
    $types .= 'sss';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}
if ($state_filter === 'active') {
    $where_sql .= ' AND items.is_resolved = 0';
} elseif ($state_filter === 'resolved') {
    $where_sql .= ' AND items.is_resolved = 1';
}
if ($type_filter !== 'All') {
    $where_sql .= ' AND items.status = ?';
    $types .= 's';
    $params[] = $type_filter;
}

$order_by = ' ORDER BY items.id DESC';
if ($sort === 'oldest') {
    $order_by = ' ORDER BY items.id ASC';
} elseif ($sort === 'location') {
    $order_by = ' ORDER BY items.location ASC, items.id DESC';
}

// CSV Export
if ($conn !== null && ($_GET['export'] ?? '') === 'csv') {
    $csv_sql = 'SELECT items.id, items.item_name, items.category, items.status, items.location, items.contact,
                       items.description, items.is_resolved, items.created_at, items.resolved_at,
                       reporter.name AS owner_name, resolver.name AS resolver_name
                FROM items
                LEFT JOIN users AS reporter ON items.user_id = reporter.id
                LEFT JOIN users AS resolver ON items.resolved_by = resolver.id'
        . $where_sql . $order_by;
    $csv_stmt = $conn->prepare($csv_sql);
    if ($types !== '') {
        $csv_stmt->bind_param($types, ...$params);
    }
    $csv_stmt->execute();
    $csv_res = $csv_stmt->get_result();

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="unifind-records-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['ID', 'Item', 'Category', 'Type', 'Location', 'Contact', 'Description', 'State', 'Reported By', 'Posted At', 'Resolved By', 'Resolved At']);

    $safe_cell = static function ($val): string {
        $s = (string)($val ?? '');
        if ($s !== '' && in_array($s[0], ['=', '+', '-', '@'], true)) {
            return "'" . $s;
        }
        return $s;
    };

    while ($r = $csv_res->fetch_assoc()) {
        fputcsv($out, [
            $r['id'],
            $safe_cell($r['item_name']),
            $safe_cell($r['category'] ?? 'Other'),
            $safe_cell($r['status']),
            $safe_cell($r['location']),
            $safe_cell($r['contact']),
            $safe_cell($r['description'] ?? ''),
            (int)$r['is_resolved'] === 1 ? 'Resolved' : 'Active',
            $safe_cell($r['owner_name'] ?? 'Legacy / Deleted User'),
            $r['created_at'],
            $safe_cell($r['resolver_name'] ?? ''),
            $r['resolved_at'] ?? '',
        ]);
    }
    fclose($out);
    $csv_stmt->close();
    exit;
}

$site_stats = ['users' => 0, 'active' => 0, 'resolved' => 0];
$all_items = [];
$all_users = [];
$total_records = 0;
$total_pages = 1;

if ($conn !== null) {
    $u_count = $conn->query('SELECT COUNT(*) AS cnt FROM users')->fetch_assoc();
    $site_stats['users'] = (int)($u_count['cnt'] ?? 0);

    $i_counts = $conn->query(
        'SELECT
            SUM(CASE WHEN is_resolved = 0 THEN 1 ELSE 0 END) AS active_count,
            SUM(CASE WHEN is_resolved = 1 THEN 1 ELSE 0 END) AS resolved_count
         FROM items'
    )->fetch_assoc();
    $site_stats['active'] = (int)($i_counts['active_count'] ?? 0);
    $site_stats['resolved'] = (int)($i_counts['resolved_count'] ?? 0);

    $count_sql = 'SELECT COUNT(*) AS cnt
                  FROM items
                  LEFT JOIN users AS reporter ON items.user_id = reporter.id' . $where_sql;
    $c_stmt = $conn->prepare($count_sql);
    if ($types !== '') {
        $c_stmt->bind_param($types, ...$params);
    }
    $c_stmt->execute();
    $total_records = (int)($c_stmt->get_result()->fetch_assoc()['cnt'] ?? 0);
    $c_stmt->close();

    $total_pages = max(1, (int)ceil($total_records / $per_page));
    if ($page > $total_pages) {
        $page = $total_pages;
    }
    $offset = ($page - 1) * $per_page;

    $sql = 'SELECT items.*, reporter.name AS owner_name, resolver.name AS resolver_name
            FROM items
            LEFT JOIN users AS reporter ON items.user_id = reporter.id
            LEFT JOIN users AS resolver ON items.resolved_by = resolver.id'
        . $where_sql . $order_by . ' LIMIT ? OFFSET ?';
    $stmt = $conn->prepare($sql);
    $d_types = $types . 'ii';
    $d_params = array_merge($params, [$per_page, $offset]);
    $stmt->bind_param($d_types, ...$d_params);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $all_items[] = $row;
    }
    $stmt->close();

    $u_res = $conn->query('SELECT id, name, email, role, created_at FROM users ORDER BY id ASC');
    while ($u_row = $u_res->fetch_assoc()) {
        $all_users[] = $u_row;
    }
}

$admin_params = [
    'q' => $search,
    'state' => $state_filter,
    'type' => $type_filter,
    'sort' => $sort,
];
$has_admin_filters = ($search !== '' || $state_filter !== 'all' || $type_filter !== 'All' || $sort !== 'newest');
$flash = get_flash();
render_header('All Records & History', $admin);
?>

<main class="container">
  <section class="hero hero-row">
    <div>
      <h2>All Records &amp; History</h2>
      <p>Admin view of all current and resolved lost &amp; found records across campus.</p>
    </div>
    <a class="back-btn" href="index.php">&larr; Back to Board</a>
  </section>

  <?php if ($db_error !== null): ?>
    <?php render_db_error($db_error); ?>
  <?php else: ?>
    <?php render_flash($flash); ?>

    <section class="admin-stats-grid">
      <div class="panel stat-card">
        <span class="stat-num"><?php echo $site_stats['users']; ?></span>
        <span class="stat-label">Registered Users</span>
      </div>
      <div class="panel stat-card">
        <span class="stat-num"><?php echo $site_stats['active']; ?></span>
        <span class="stat-label">Active Listings</span>
      </div>
      <div class="panel stat-card">
        <span class="stat-num"><?php echo $site_stats['resolved']; ?></span>
        <span class="stat-label">Resolved Items</span>
      </div>
    </section>

    <section class="admin-stack">
      <div class="panel">
        <div class="panel-header-row">
          <h3>All Lost &amp; Found History (<?php echo $total_records; ?>)</h3>
          <a class="export-btn" href="admin.php?<?php echo e(http_build_query(array_merge($admin_params, ['export' => 'csv']))); ?>">Export CSV</a>
        </div>
        <form class="toolbar" method="GET" action="admin.php">
          <input type="search" name="q" value="<?php echo e($search); ?>" placeholder="Search item, location, or reporter...">
          <select name="state" aria-label="Filter listings by state" onchange="this.form.submit()">
            <option value="all" <?php echo $state_filter === 'all' ? 'selected' : ''; ?>>All states</option>
            <option value="active" <?php echo $state_filter === 'active' ? 'selected' : ''; ?>>Active only</option>
            <option value="resolved" <?php echo $state_filter === 'resolved' ? 'selected' : ''; ?>>Resolved only</option>
          </select>
          <select name="type" aria-label="Filter listings by type" onchange="this.form.submit()">
            <option value="All" <?php echo $type_filter === 'All' ? 'selected' : ''; ?>>All types</option>
            <option value="Lost" <?php echo $type_filter === 'Lost' ? 'selected' : ''; ?>>Lost</option>
            <option value="Found" <?php echo $type_filter === 'Found' ? 'selected' : ''; ?>>Found</option>
          </select>
          <select name="sort" aria-label="Sort records" onchange="this.form.submit()">
            <option value="newest" <?php echo $sort === 'newest' ? 'selected' : ''; ?>>Newest</option>
            <option value="oldest" <?php echo $sort === 'oldest' ? 'selected' : ''; ?>>Oldest</option>
            <option value="location" <?php echo $sort === 'location' ? 'selected' : ''; ?>>Location A-Z</option>
          </select>
          <button class="search-btn" type="submit">Search</button>
          <?php if ($has_admin_filters): ?>
            <a class="reset-link" href="admin.php">Reset</a>
          <?php endif; ?>
        </form>

        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Item</th>
                <th>Type</th>
                <th>Reported By</th>
                <th>Location</th>
                <th>State</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
            <?php if (count($all_items) > 0): ?>
              <?php foreach ($all_items as $item): ?>
                <?php $is_resolved = (int)$item['is_resolved'] === 1; ?>
                <tr>
                  <td>
                    <div class="item-cell-wrap">
                      <?php if (!empty($item['image_path'])): ?>
                        <img class="item-thumb" src="<?php echo e($item['image_path']); ?>" alt="<?php echo e($item['item_name']); ?>">
                      <?php endif; ?>
                      <div>
                        <span class="item-title"><?php echo e($item['item_name']); ?></span>
                        <?php if (!empty($item['description'])): ?>
                          <span class="item-desc"><?php echo e($item['description']); ?></span>
                        <?php endif; ?>
                        <span class="category-chip"><?php echo e($item['category'] ?? 'Other'); ?></span>
                      </div>
                    </div>
                  </td>
                  <td><span class="status <?php echo strtolower(e($item['status'])); ?>"><?php echo e($item['status']); ?></span></td>
                  <td><?php echo e($item['owner_name'] ?? 'Legacy / Deleted User'); ?></td>
                  <td><?php echo e($item['location']); ?></td>
                  <td>
                    <?php if ($is_resolved): ?>
                      <span class="status resolved-badge">Resolved</span>
                    <?php else: ?>
                      <span class="status active-badge">Active</span>
                    <?php endif; ?>
                  </td>
                  <td class="action-cell">
                    <a class="edit-link" href="edit_item.php?id=<?php echo (int)$item['id']; ?>">Edit</a>
                    <?php if (!$is_resolved): ?>
                      <form method="POST" action="admin.php" class="inline-form">
                        <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                        <input type="hidden" name="item_id" value="<?php echo (int)$item['id']; ?>">
                        <button class="resolve-btn" type="submit" name="resolve_item">Resolve</button>
                      </form>
                    <?php else: ?>
                      <form method="POST" action="admin.php" class="inline-form">
                        <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                        <input type="hidden" name="item_id" value="<?php echo (int)$item['id']; ?>">
                        <button class="resolve-btn" type="submit" name="reopen_item">Reopen</button>
                      </form>
                    <?php endif; ?>
                    <form method="POST" action="admin.php" class="inline-form" onsubmit="return confirm('Permanently delete this listing?');">
                      <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                      <input type="hidden" name="item_id" value="<?php echo (int)$item['id']; ?>">
                      <button class="danger-btn" type="submit" name="delete_item">Delete</button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php else: ?>
              <tr><td colspan="6" class="empty">No listings match this filter.</td></tr>
            <?php endif; ?>
            </tbody>
          </table>
        </div>

        <?php render_pagination($page, $total_pages, 'admin.php', $admin_params); ?>
      </div>

      <div class="panel">
        <h3>User Accounts &amp; Roles</h3>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Name</th>
                <th>Email</th>
                <th>Role</th>
                <th>Joined</th>
                <th>Action</th>
              </tr>
            </thead>
            <tbody>
            <?php foreach ($all_users as $u): ?>
              <?php $target_is_admin = ($u['role'] === 'admin'); ?>
              <tr>
                <td><strong><?php echo e($u['name']); ?></strong></td>
                <td><?php echo e($u['email']); ?></td>
                <td>
                  <span class="role-badge <?php echo $target_is_admin ? 'role-admin' : 'role-student'; ?>">
                    <?php echo $target_is_admin ? 'Admin / Staff' : 'Student'; ?>
                  </span>
                </td>
                <td><?php echo e(date('d M Y', strtotime($u['created_at']))); ?></td>
                <td>
                  <?php if ((int)$u['id'] === $admin['id']): ?>
                    <span class="owner-note">Current user</span>
                  <?php else: ?>
                    <form method="POST" action="admin.php" class="inline-form">
                      <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                      <input type="hidden" name="user_id" value="<?php echo (int)$u['id']; ?>">
                      <input type="hidden" name="new_role" value="<?php echo $target_is_admin ? 'student' : 'admin'; ?>">
                      <button class="resolve-btn" type="submit" name="toggle_role">
                        <?php echo $target_is_admin ? 'Make Student' : 'Make Admin / Staff'; ?>
                      </button>
                    </form>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </section>
  <?php endif; ?>
</main>

<?php render_footer(); ?>
