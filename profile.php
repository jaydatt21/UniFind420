<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';

$user = require_login();

if ($conn !== null && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        set_flash('error', 'Session expired. Please try again.');
        redirect('profile.php');
    }

    if (isset($_POST['update_profile'])) {
        $new_name = trim($_POST['name'] ?? '');
        if ($new_name === '') {
            set_flash('error', 'Display name cannot be empty.');
        } elseif (mb_strlen($new_name) > 100) {
            set_flash('error', 'Display name must be 100 characters or fewer.');
        } else {
            $stmt = $conn->prepare('UPDATE users SET name = ? WHERE id = ?');
            $stmt->bind_param('si', $new_name, $user['id']);
            $stmt->execute();
            $stmt->close();

            $_SESSION['user']['name'] = $new_name;
            set_flash('success', 'Your profile name has been updated.');
        }
        redirect('profile.php');
    }

    if (isset($_POST['change_password'])) {
        $current_pw = $_POST['current_password'] ?? '';
        $new_pw = $_POST['new_password'] ?? '';
        $confirm_pw = $_POST['confirm_password'] ?? '';

        if ($current_pw === '' || $new_pw === '' || $confirm_pw === '') {
            set_flash('error', 'Please fill in all password fields.');
        } elseif (mb_strlen($new_pw) < 6) {
            set_flash('error', 'New password must be at least 6 characters long.');
        } elseif ($new_pw !== $confirm_pw) {
            set_flash('error', 'New passwords do not match.');
        } else {
            $pw_stmt = $conn->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
            $pw_stmt->bind_param('i', $user['id']);
            $pw_stmt->execute();
            $pw_row = $pw_stmt->get_result()->fetch_assoc();
            $pw_stmt->close();

            if ($pw_row && password_verify($current_pw, $pw_row['password_hash'])) {
                $new_hash = password_hash($new_pw, PASSWORD_DEFAULT);
                $upd = $conn->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
                $upd->bind_param('si', $new_hash, $user['id']);
                $upd->execute();
                $upd->close();
                set_flash('success', 'Your password has been updated.');
            } else {
                set_flash('error', 'Current password is incorrect.');
            }
        }
        redirect('profile.php');
    }

    if (isset($_POST['resolve_item'])) {
        $id = filter_var($_POST['item_id'] ?? null, FILTER_VALIDATE_INT);
        if ($id && $id > 0) {
            $stmt = $conn->prepare(
                'UPDATE items
                 SET is_resolved = 1, resolved_at = NOW(), resolved_by = ?
                 WHERE id = ? AND is_resolved = 0 AND user_id = ?'
            );
            $stmt->bind_param('iii', $user['id'], $id, $user['id']);
            $stmt->execute();
            $updated = $stmt->affected_rows;
            $stmt->close();

            set_flash(
                $updated > 0 ? 'success' : 'error',
                $updated > 0 ? 'Listing marked as resolved.' : 'Unable to resolve that listing.'
            );
        } else {
            set_flash('error', 'Invalid listing selected.');
        }
        redirect('profile.php');
    }

    if (isset($_POST['reopen_item'])) {
        $id = filter_var($_POST['item_id'] ?? null, FILTER_VALIDATE_INT);
        if ($id && $id > 0) {
            $stmt = $conn->prepare(
                'UPDATE items
                 SET is_resolved = 0, resolved_at = NULL, resolved_by = NULL
                 WHERE id = ? AND is_resolved = 1 AND user_id = ?'
            );
            $stmt->bind_param('ii', $id, $user['id']);
            $stmt->execute();
            $updated = $stmt->affected_rows;
            $stmt->close();

            set_flash(
                $updated > 0 ? 'success' : 'error',
                $updated > 0 ? 'Listing reopened and moved back to the active board.' : 'Unable to reopen that listing.'
            );
        } else {
            set_flash('error', 'Invalid listing selected.');
        }
        redirect('profile.php');
    }

    if (isset($_POST['handle_claim'])) {
        $claim_id = filter_var($_POST['claim_id'] ?? null, FILTER_VALIDATE_INT);
        $decision = $_POST['decision'] ?? '';
        if ($claim_id && $claim_id > 0 && in_array($decision, ['approve', 'dismiss'], true)) {
            $c_stmt = $conn->prepare(
                'SELECT claims.id, claims.item_id
                 FROM claims
                 INNER JOIN items ON claims.item_id = items.id
                 WHERE claims.id = ? AND items.user_id = ? AND claims.status = \'pending\'
                 LIMIT 1'
            );
            $c_stmt->bind_param('ii', $claim_id, $user['id']);
            $c_stmt->execute();
            $claim_row = $c_stmt->get_result()->fetch_assoc();
            $c_stmt->close();

            if ($claim_row) {
                $new_status = $decision === 'approve' ? 'approved' : 'dismissed';
                $upd_c = $conn->prepare('UPDATE claims SET status = ? WHERE id = ?');
                $upd_c->bind_param('si', $new_status, $claim_id);
                $upd_c->execute();
                $upd_c->close();

                if ($decision === 'approve') {
                    $upd_i = $conn->prepare(
                        'UPDATE items SET is_resolved = 1, resolved_at = NOW(), resolved_by = ? WHERE id = ? AND is_resolved = 0'
                    );
                    $upd_i->bind_param('ii', $user['id'], $claim_row['item_id']);
                    $upd_i->execute();
                    $upd_i->close();
                    set_flash('success', 'Inquiry approved and item marked as resolved.');
                } else {
                    set_flash('success', 'Inquiry dismissed.');
                }
            } else {
                set_flash('error', 'Inquiry was not found or already handled.');
            }
        }
        redirect('profile.php');
    }
}

$state_filter = $_GET['state'] ?? 'all';
if (!in_array($state_filter, ['all', 'active', 'resolved'], true)) {
    $state_filter = 'all';
}

$type_filter = $_GET['type'] ?? 'All';
if (!in_array($type_filter, ['All', 'Lost', 'Found'], true)) {
    $type_filter = 'All';
}

$profile = [
    'name' => $user['name'],
    'email' => $user['email'],
    'role' => $user['role'] ?? 'student',
    'created_at' => null,
];
$stats = ['total' => 0, 'active' => 0, 'resolved' => 0];
$history_items = [];
$incoming_claims = [];

if ($conn !== null) {
    $u_stmt = $conn->prepare('SELECT id, name, email, role, created_at FROM users WHERE id = ? LIMIT 1');
    $u_stmt->bind_param('i', $user['id']);
    $u_stmt->execute();
    $u_row = $u_stmt->get_result()->fetch_assoc();
    $u_stmt->close();
    if ($u_row) {
        $profile = $u_row;
        $_SESSION['user']['role'] = $u_row['role'];
        $user['role'] = $u_row['role'];
    }

    $s_stmt = $conn->prepare(
        'SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN is_resolved = 0 THEN 1 ELSE 0 END) AS active_count,
            SUM(CASE WHEN is_resolved = 1 THEN 1 ELSE 0 END) AS resolved_count
         FROM items
         WHERE user_id = ?'
    );
    $s_stmt->bind_param('i', $user['id']);
    $s_stmt->execute();
    $s_row = $s_stmt->get_result()->fetch_assoc();
    $s_stmt->close();
    if ($s_row) {
        $stats['total'] = (int)$s_row['total'];
        $stats['active'] = (int)$s_row['active_count'];
        $stats['resolved'] = (int)$s_row['resolved_count'];
    }

    $sql = 'SELECT * FROM items WHERE user_id = ?';
    $types = 'i';
    $params = [$user['id']];

    if ($state_filter === 'active') {
        $sql .= ' AND is_resolved = 0';
    } elseif ($state_filter === 'resolved') {
        $sql .= ' AND is_resolved = 1';
    }

    if ($type_filter !== 'All') {
        $sql .= ' AND status = ?';
        $types .= 's';
        $params[] = $type_filter;
    }

    $sql .= ' ORDER BY id DESC';
    $h_stmt = $conn->prepare($sql);
    $h_stmt->bind_param($types, ...$params);
    $h_stmt->execute();
    $res = $h_stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $history_items[] = $row;
    }
    $h_stmt->close();

    $cl_stmt = $conn->prepare(
        "SELECT claims.*, items.item_name, items.status AS item_type, claimant.name AS claimant_name, claimant.email AS claimant_email
         FROM claims
         INNER JOIN items ON claims.item_id = items.id
         INNER JOIN users AS claimant ON claims.claimant_id = claimant.id
         WHERE items.user_id = ? AND claims.status = 'pending'
         ORDER BY claims.id DESC"
    );
    $cl_stmt->bind_param('i', $user['id']);
    $cl_stmt->execute();
    $cl_res = $cl_stmt->get_result();
    while ($cl_row = $cl_res->fetch_assoc()) {
        $incoming_claims[] = $cl_row;
    }
    $cl_stmt->close();
}

$flash = get_flash();
render_header('My Profile', $user);
?>

<main class="container">
  <section class="hero hero-row">
    <div>
      <h2>My Profile &amp; Activity</h2>
      <p>Manage your account details and review your lost and found item history.</p>
    </div>
    <a class="back-btn" href="index.php">&larr; Back to Board</a>
  </section>

  <?php if ($db_error !== null): ?>
    <?php render_db_error($db_error); ?>
  <?php else: ?>
    <?php render_flash($flash); ?>

    <section class="layout">
      <div class="panel">
        <div class="profile-card-head">
          <div class="profile-avatar-lg" aria-hidden="true">
            <svg viewBox="0 0 24 24" width="32" height="32" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
              <circle cx="12" cy="7" r="4"/>
            </svg>
          </div>
          <div>
            <h3 class="profile-card-name"><?php echo e($profile['name']); ?></h3>
            <div class="profile-card-email"><?php echo e($profile['email']); ?></div>
            <span class="role-badge <?php echo is_admin($profile) ? 'role-admin' : 'role-student'; ?>">
              <?php echo is_admin($profile) ? 'Admin / Staff' : 'Student'; ?>
            </span>
          </div>
        </div>

        <?php if (!empty($profile['created_at'])): ?>
          <p class="member-since">Member since <?php echo e(date('d M Y', strtotime($profile['created_at']))); ?></p>
        <?php endif; ?>

        <div class="stats-grid">
          <div class="stat-box">
            <span class="stat-num"><?php echo $stats['total']; ?></span>
            <span class="stat-label">Reported</span>
          </div>
          <div class="stat-box">
            <span class="stat-num"><?php echo $stats['active']; ?></span>
            <span class="stat-label">Active</span>
          </div>
          <div class="stat-box">
            <span class="stat-num"><?php echo $stats['resolved']; ?></span>
            <span class="stat-label">Resolved</span>
          </div>
        </div>

        <form method="POST" action="profile.php" class="profile-edit-form">
          <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
          <label for="name">Display name</label>
          <input type="text" id="name" name="name" maxlength="100" value="<?php echo e($profile['name']); ?>" required>

          <button class="primary-btn" type="submit" name="update_profile">Save profile</button>
        </form>

        <form method="POST" action="profile.php" class="section-divider">
          <h4>Change password</h4>
          <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

          <label for="current_password">Current password</label>
          <input type="password" id="current_password" name="current_password" autocomplete="current-password" required>

          <label for="new_password">New password</label>
          <input type="password" id="new_password" name="new_password" minlength="6" autocomplete="new-password" required>

          <label for="confirm_password">Confirm new password</label>
          <input type="password" id="confirm_password" name="confirm_password" minlength="6" autocomplete="new-password" required>

          <button class="primary-btn" type="submit" name="change_password">Update password</button>
        </form>
      </div>

      <div class="panel">
        <h3>Lost &amp; Found History</h3>
        <form class="toolbar" method="GET" action="profile.php">
          <select name="state" aria-label="Filter by state" onchange="this.form.submit()">
            <option value="all" <?php echo $state_filter === 'all' ? 'selected' : ''; ?>>All states</option>
            <option value="active" <?php echo $state_filter === 'active' ? 'selected' : ''; ?>>Active</option>
            <option value="resolved" <?php echo $state_filter === 'resolved' ? 'selected' : ''; ?>>Resolved</option>
          </select>
          <select name="type" aria-label="Filter by listing type" onchange="this.form.submit()">
            <option value="All" <?php echo $type_filter === 'All' ? 'selected' : ''; ?>>All types</option>
            <option value="Lost" <?php echo $type_filter === 'Lost' ? 'selected' : ''; ?>>Lost</option>
            <option value="Found" <?php echo $type_filter === 'Found' ? 'selected' : ''; ?>>Found</option>
          </select>
          <button class="search-btn" type="submit">Filter</button>
        </form>

        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Item</th>
                <th>Type</th>
                <th>Location</th>
                <th>Posted</th>
                <th>State</th>
                <th>Action</th>
              </tr>
            </thead>
            <tbody>
            <?php if (count($history_items) > 0): ?>
              <?php foreach ($history_items as $item): ?>
                <?php $is_resolved = (int)$item['is_resolved'] === 1; ?>
                <tr>
                  <td>
                    <span class="item-title"><?php echo e($item['item_name']); ?></span>
                    <?php if (!empty($item['description'])): ?>
                      <span class="item-desc"><?php echo e($item['description']); ?></span>
                    <?php endif; ?>
                    <span class="category-chip"><?php echo e($item['category'] ?? 'Other'); ?></span>
                  </td>
                  <td><span class="status <?php echo strtolower(e($item['status'])); ?>"><?php echo e($item['status']); ?></span></td>
                  <td><?php echo e($item['location']); ?></td>
                  <td><?php echo e(date('d M Y', strtotime($item['created_at']))); ?></td>
                  <td>
                    <?php if ($is_resolved): ?>
                      <span class="status resolved-badge">Resolved</span>
                    <?php else: ?>
                      <span class="status active-badge">Active</span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <?php if (!$is_resolved): ?>
                      <a class="edit-link" href="edit_item.php?id=<?php echo (int)$item['id']; ?>">Edit</a>
                      <form method="POST" action="profile.php" class="inline-form" onsubmit="return confirm('Mark this listing as resolved?');">
                        <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                        <input type="hidden" name="item_id" value="<?php echo (int)$item['id']; ?>">
                        <button class="resolve-btn" type="submit" name="resolve_item">Mark Resolved</button>
                      </form>
                    <?php else: ?>
                      <form method="POST" action="profile.php" class="inline-form">
                        <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                        <input type="hidden" name="item_id" value="<?php echo (int)$item['id']; ?>">
                        <button class="resolve-btn" type="submit" name="reopen_item">Reopen</button>
                      </form>
                      <span class="owner-note">
                        <?php echo !empty($item['resolved_at']) ? e(date('d M Y', strtotime($item['resolved_at']))) : ''; ?>
                      </span>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php else: ?>
              <tr><td colspan="6" class="empty">No items in your history yet. Post a listing from the <a href="index.php">board</a>!</td></tr>
            <?php endif; ?>
            </tbody>
          </table>
        </div>

        <?php if (count($incoming_claims) > 0): ?>
          <div class="section-divider">
            <h4>Pending Inquiries &amp; Claims (<?php echo count($incoming_claims); ?>)</h4>
            <div class="table-wrap">
              <table>
                <thead>
                  <tr>
                    <th>Item</th>
                    <th>From</th>
                    <th>Message</th>
                    <th>Action</th>
                  </tr>
                </thead>
                <tbody>
                <?php foreach ($incoming_claims as $cl): ?>
                  <tr>
                    <td>
                      <strong><?php echo e($cl['item_name']); ?></strong>
                      <span class="status <?php echo strtolower(e($cl['item_type'])); ?>"><?php echo e($cl['item_type']); ?></span>
                    </td>
                    <td>
                      <span class="item-title"><?php echo e($cl['claimant_name']); ?></span>
                      <span class="item-desc"><?php echo e($cl['claimant_email']); ?></span>
                    </td>
                    <td><?php echo e($cl['message']); ?></td>
                    <td class="action-cell">
                      <form method="POST" action="profile.php" class="inline-form">
                        <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                        <input type="hidden" name="claim_id" value="<?php echo (int)$cl['id']; ?>">
                        <input type="hidden" name="decision" value="approve">
                        <button class="resolve-btn" type="submit" name="handle_claim">Approve &amp; Resolve</button>
                      </form>
                      <form method="POST" action="profile.php" class="inline-form">
                        <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                        <input type="hidden" name="claim_id" value="<?php echo (int)$cl['id']; ?>">
                        <input type="hidden" name="decision" value="dismiss">
                        <button class="danger-btn" type="submit" name="handle_claim">Dismiss</button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
        <?php endif; ?>
      </div>
    </section>
  <?php endif; ?>
</main>

<?php render_footer(); ?>
