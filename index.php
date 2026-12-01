<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';

$user = require_login();
$categories = item_categories();
$locations = campus_locations();

// CREATE, RESOLVE, and CLAIM actions
if ($conn !== null && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        set_flash('error', 'Session expired. Please try again.');
        redirect('index.php');
    }

    if (isset($_POST['add_item'])) {
        $name = trim($_POST['item_name'] ?? '');
        $category = $_POST['category'] ?? 'Other';
        $description = trim($_POST['description'] ?? '');
        $status = $_POST['status'] ?? '';
        $location = trim($_POST['location'] ?? '');
        $contact = trim($_POST['contact'] ?? '');

        if ($name === '' || $location === '' || $contact === '' ||
            !in_array($status, ['Lost', 'Found'], true) ||
            !in_array($category, $categories, true)) {
            set_flash('error', 'Please complete all required fields correctly.');
        } elseif (mb_strlen($name) > 100 || mb_strlen($location) > 100 || mb_strlen($contact) > 100) {
            set_flash('error', 'Item name, location, and contact must be 100 characters or fewer.');
        } elseif (mb_strlen($description) > 255) {
            set_flash('error', 'Description must be 255 characters or fewer.');
        } else {
            $upload = handle_image_upload($_FILES['item_image'] ?? null);
            if (!$upload['ok']) {
                set_flash('error', $upload['error']);
            } else {
                $desc_param = $description !== '' ? $description : null;
                $image_path = $upload['path'];
                $stmt = $conn->prepare(
                    'INSERT INTO items (item_name, category, description, image_path, status, location, contact, user_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->bind_param(
                    'sssssssi',
                    $name,
                    $category,
                    $desc_param,
                    $image_path,
                    $status,
                    $location,
                    $contact,
                    $user['id']
                );
                $stmt->execute();
                $stmt->close();
                set_flash('success', 'Your listing has been posted to the board.');
            }
        }
        redirect('index.php');
    }

    if (isset($_POST['resolve_item'])) {
        $id = filter_var($_POST['item_id'] ?? null, FILTER_VALIDATE_INT);
        if ($id && $id > 0) {
            if (is_admin($user)) {
                $stmt = $conn->prepare(
                    'UPDATE items
                     SET is_resolved = 1, resolved_at = NOW(), resolved_by = ?
                     WHERE id = ? AND is_resolved = 0'
                );
                $stmt->bind_param('ii', $user['id'], $id);
            } else {
                $stmt = $conn->prepare(
                    'UPDATE items
                     SET is_resolved = 1, resolved_at = NOW(), resolved_by = ?
                     WHERE id = ? AND is_resolved = 0 AND (user_id = ? OR user_id IS NULL)'
                );
                $stmt->bind_param('iii', $user['id'], $id, $user['id']);
            }
            $stmt->execute();
            $updated = $stmt->affected_rows;
            $stmt->close();
            if ($updated > 0) {
                set_flash('success', 'Listing marked as resolved and moved to history.');
            } else {
                set_flash('error', 'You can only resolve active listings you posted.');
            }
        } else {
            set_flash('error', 'Invalid listing selected.');
        }
        redirect('index.php');
    }

    if (isset($_POST['submit_claim'])) {
        $item_id = filter_var($_POST['item_id'] ?? null, FILTER_VALIDATE_INT);
        $message = trim($_POST['claim_message'] ?? '');

        if (!$item_id || $item_id <= 0 || $message === '') {
            set_flash('error', 'Please enter a short message explaining your claim or find.');
        } elseif (mb_strlen($message) > 300) {
            set_flash('error', 'Claim message must be 300 characters or fewer.');
        } else {
            $check_item = $conn->prepare('SELECT id, user_id, is_resolved FROM items WHERE id = ? LIMIT 1');
            $check_item->bind_param('i', $item_id);
            $check_item->execute();
            $target = $check_item->get_result()->fetch_assoc();
            $check_item->close();

            if (!$target || (int)$target['is_resolved'] === 1) {
                set_flash('error', 'This listing is no longer active.');
            } elseif ((int)$target['user_id'] === $user['id']) {
                set_flash('error', 'You cannot submit a claim on your own listing.');
            } else {
                $dup = $conn->prepare(
                    "SELECT id FROM claims WHERE item_id = ? AND claimant_id = ? AND status = 'pending' LIMIT 1"
                );
                $dup->bind_param('ii', $item_id, $user['id']);
                $dup->execute();
                $has_dup = $dup->get_result()->fetch_assoc();
                $dup->close();

                if ($has_dup) {
                    set_flash('error', 'You already have a pending inquiry on this item.');
                } else {
                    $ins = $conn->prepare('INSERT INTO claims (item_id, claimant_id, message) VALUES (?, ?, ?)');
                    $ins->bind_param('iis', $item_id, $user['id'], $message);
                    $ins->execute();
                    $ins->close();
                    set_flash('success', 'Your inquiry has been sent to the listing owner.');
                }
            }
        }
        redirect('index.php');
    }
}

// READ action with search, status, category, sort, view mode, and pagination
$search = trim($_GET['q'] ?? '');
$filter = $_GET['status'] ?? 'All';
$cat_filter = $_GET['category'] ?? 'All';
$sort = $_GET['sort'] ?? 'newest';
$view = $_GET['view'] ?? 'table';
$page = max(1, (int)($_GET['page'] ?? 1));
$per_page = 10;

if (!in_array($filter, ['All', 'Lost', 'Found'], true)) {
    $filter = 'All';
}
if ($cat_filter !== 'All' && !in_array($cat_filter, $categories, true)) {
    $cat_filter = 'All';
}
if (!in_array($sort, ['newest', 'oldest', 'location'], true)) {
    $sort = 'newest';
}
if (!in_array($view, ['table', 'cards'], true)) {
    $view = 'table';
}

$items = [];
$total_items = 0;
$total_pages = 1;
$board_stats = ['lost' => 0, 'found' => 0, 'resolved' => 0];

if ($conn !== null) {
    $stat_row = $conn->query(
        "SELECT
            SUM(CASE WHEN is_resolved = 0 AND status = 'Lost' THEN 1 ELSE 0 END) AS active_lost,
            SUM(CASE WHEN is_resolved = 0 AND status = 'Found' THEN 1 ELSE 0 END) AS active_found,
            SUM(CASE WHEN is_resolved = 1 THEN 1 ELSE 0 END) AS total_resolved
         FROM items"
    )->fetch_assoc();
    if ($stat_row) {
        $board_stats['lost'] = (int)($stat_row['active_lost'] ?? 0);
        $board_stats['found'] = (int)($stat_row['active_found'] ?? 0);
        $board_stats['resolved'] = (int)($stat_row['total_resolved'] ?? 0);
    }

    $where_sql = ' WHERE items.is_resolved = 0';
    $types = '';
    $params = [];

    if ($search !== '') {
        $where_sql .= ' AND (items.item_name LIKE ? OR items.location LIKE ? OR items.description LIKE ?)';
        $like = '%' . $search . '%';
        $types .= 'sss';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }

    if ($filter !== 'All') {
        $where_sql .= ' AND items.status = ?';
        $types .= 's';
        $params[] = $filter;
    }

    if ($cat_filter !== 'All') {
        $where_sql .= ' AND items.category = ?';
        $types .= 's';
        $params[] = $cat_filter;
    }

    $count_sql = 'SELECT COUNT(*) AS cnt FROM items' . $where_sql;
    $c_stmt = $conn->prepare($count_sql);
    if ($types !== '') {
        $c_stmt->bind_param($types, ...$params);
    }
    $c_stmt->execute();
    $total_items = (int)($c_stmt->get_result()->fetch_assoc()['cnt'] ?? 0);
    $c_stmt->close();

    $total_pages = max(1, (int)ceil($total_items / $per_page));
    if ($page > $total_pages) {
        $page = $total_pages;
    }
    $offset = ($page - 1) * $per_page;

    $order_by = ' ORDER BY items.id DESC';
    if ($sort === 'oldest') {
        $order_by = ' ORDER BY items.id ASC';
    } elseif ($sort === 'location') {
        $order_by = ' ORDER BY items.location ASC, items.id DESC';
    }

    $data_sql = 'SELECT items.*, users.name AS owner_name
                 FROM items
                 LEFT JOIN users ON items.user_id = users.id'
        . $where_sql . $order_by . ' LIMIT ? OFFSET ?';
    $d_stmt = $conn->prepare($data_sql);
    $d_types = $types . 'ii';
    $d_params = array_merge($params, [$per_page, $offset]);
    $d_stmt->bind_param($d_types, ...$d_params);
    $d_stmt->execute();
    $result = $d_stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $items[] = $row;
    }
    $d_stmt->close();
}

$base_params = [
    'q' => $search,
    'status' => $filter,
    'category' => $cat_filter,
    'sort' => $sort,
    'view' => $view,
];
$has_filters = ($search !== '' || $filter !== 'All' || $cat_filter !== 'All' || $sort !== 'newest');
$flash = get_flash();
render_header('Campus Lost & Found', $user);
?>

<main class="container">
  <section class="hero">
    <h2>Lost something? Found something?</h2>
    <p>Report campus items, search active listings, and help reunite belongings with their owners.</p>
  </section>

  <?php if ($db_error !== null): ?>
    <?php render_db_error($db_error); ?>
  <?php else: ?>
    <?php render_flash($flash); ?>

    <section class="kpi-grid" aria-label="Board summary">
      <div class="kpi-card">
        <div>
          <span class="kpi-label">Active Lost</span>
          <span class="kpi-value"><?php echo $board_stats['lost']; ?></span>
        </div>
        <span class="kpi-icon lost" aria-hidden="true">
          <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
        </span>
      </div>
      <div class="kpi-card">
        <div>
          <span class="kpi-label">Active Found</span>
          <span class="kpi-value"><?php echo $board_stats['found']; ?></span>
        </div>
        <span class="kpi-icon found" aria-hidden="true">
          <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>
        </span>
      </div>
      <div class="kpi-card">
        <div>
          <span class="kpi-label">Reunited / Resolved</span>
          <span class="kpi-value"><?php echo $board_stats['resolved']; ?></span>
        </div>
        <span class="kpi-icon resolved" aria-hidden="true">
          <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
        </span>
      </div>
    </section>

    <section class="layout">
      <div class="panel">
        <h3>Post an item</h3>
        <form method="POST" action="index.php" enctype="multipart/form-data">
          <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

          <label for="item_name">Item name</label>
          <input type="text" id="item_name" name="item_name" maxlength="100" placeholder="e.g. Black water bottle" required>

          <label for="status">Listing type</label>
          <select id="status" name="status" required>
            <option value="Lost">Lost</option>
            <option value="Found">Found</option>
          </select>

          <label for="category">Category</label>
          <select id="category" name="category" required>
            <?php foreach ($categories as $cat): ?>
              <option value="<?php echo e($cat); ?>"><?php echo e($cat); ?></option>
            <?php endforeach; ?>
          </select>

          <label for="location">Location</label>
          <input type="text" id="location" name="location" list="campusLocations" maxlength="100" placeholder="e.g. Library, Block A" required>
          <datalist id="campusLocations">
            <?php foreach ($locations as $loc): ?>
              <option value="<?php echo e($loc); ?>">
            <?php endforeach; ?>
          </datalist>

          <label for="description">Details (optional)</label>
          <textarea id="description" name="description" maxlength="255" placeholder="Color, brand, or distinguishing marks..."></textarea>

          <label for="item_image">Photo (optional, max 2 MB)</label>
          <input type="file" id="item_image" name="item_image" accept="image/jpeg,image/png,image/webp,image/gif">

          <label for="contact">Contact details</label>
          <input type="text" id="contact" name="contact" maxlength="100" value="<?php echo e($user['email']); ?>" placeholder="Email or phone number" required>

          <button class="primary-btn" type="submit" name="add_item">Post listing</button>
          <p class="hint">Contact details are visible to signed-in campus members.</p>
        </form>
      </div>

      <div class="panel">
        <div class="panel-header-row">
          <h3>Active listings (<?php echo $total_items; ?>)</h3>
          <div class="view-toggle" role="group" aria-label="View mode">
            <a class="view-btn <?php echo $view === 'table' ? 'active' : ''; ?>" href="index.php?<?php echo e(http_build_query(array_merge($base_params, ['view' => 'table', 'page' => 1]))); ?>">Table</a>
            <a class="view-btn <?php echo $view === 'cards' ? 'active' : ''; ?>" href="index.php?<?php echo e(http_build_query(array_merge($base_params, ['view' => 'cards', 'page' => 1]))); ?>">Cards</a>
          </div>
        </div>

        <form class="toolbar" method="GET" action="index.php">
          <input type="hidden" name="view" value="<?php echo e($view); ?>">
          <input type="search" id="liveSearchInput" name="q" value="<?php echo e($search); ?>" placeholder="Search item, location, or details...">
          <select name="status" aria-label="Filter by status" onchange="this.form.submit()">
            <option value="All" <?php echo $filter === 'All' ? 'selected' : ''; ?>>All types</option>
            <option value="Lost" <?php echo $filter === 'Lost' ? 'selected' : ''; ?>>Lost</option>
            <option value="Found" <?php echo $filter === 'Found' ? 'selected' : ''; ?>>Found</option>
          </select>
          <select name="category" aria-label="Filter by category" onchange="this.form.submit()">
            <option value="All" <?php echo $cat_filter === 'All' ? 'selected' : ''; ?>>All categories</option>
            <?php foreach ($categories as $cat): ?>
              <option value="<?php echo e($cat); ?>" <?php echo $cat_filter === $cat ? 'selected' : ''; ?>><?php echo e($cat); ?></option>
            <?php endforeach; ?>
          </select>
          <select name="sort" aria-label="Sort listings" onchange="this.form.submit()">
            <option value="newest" <?php echo $sort === 'newest' ? 'selected' : ''; ?>>Newest</option>
            <option value="oldest" <?php echo $sort === 'oldest' ? 'selected' : ''; ?>>Oldest</option>
            <option value="location" <?php echo $sort === 'location' ? 'selected' : ''; ?>>Location A-Z</option>
          </select>
          <button class="search-btn" type="submit">Search</button>
          <?php if ($has_filters): ?>
            <a class="reset-link" href="index.php?view=<?php echo e($view); ?>">Reset</a>
          <?php endif; ?>
        </form>

        <?php if ($view === 'cards'): ?>
          <?php if (count($items) > 0): ?>
            <div class="cards-grid" id="listingsContainer">
              <?php foreach ($items as $item): ?>
                <?php
                  $is_owner = ($item['user_id'] !== null && (int)$item['user_id'] === $user['id']);
                  $can_manage = ($item['user_id'] === null || $is_owner || is_admin($user));
                  $payload = json_encode([
                      'id' => (int)$item['id'],
                      'name' => $item['item_name'],
                      'category' => $item['category'] ?? 'Other',
                      'description' => $item['description'] ?? '',
                      'image' => $item['image_path'] ?? '',
                      'status' => $item['status'],
                      'location' => $item['location'],
                      'contact' => $item['contact'],
                      'owner' => $item['owner_name'] ?? 'Member',
                      'posted' => date('d M Y', strtotime($item['created_at'])),
                      'can_claim' => (!$is_owner && $item['user_id'] !== null),
                  ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
                ?>
                <article class="item-card searchable-item" data-search="<?php echo e(mb_strtolower($item['item_name'] . ' ' . $item['location'] . ' ' . ($item['description'] ?? '') . ' ' . ($item['category'] ?? ''))); ?>">
                  <div class="item-card-media">
                    <?php if (!empty($item['image_path'])): ?>
                      <img src="<?php echo e($item['image_path']); ?>" alt="<?php echo e($item['item_name']); ?>">
                    <?php else: ?>
                      <svg viewBox="0 0 24 24" width="32" height="32" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
                    <?php endif; ?>
                  </div>
                  <div class="item-card-body">
                    <div class="item-card-top">
                      <span class="status <?php echo strtolower(e($item['status'])); ?>"><?php echo e($item['status']); ?></span>
                      <span class="category-chip" style="margin-top:0;"><?php echo e($item['category'] ?? 'Other'); ?></span>
                    </div>
                    <button type="button" class="item-title-btn open-detail-btn" data-item="<?php echo e($payload); ?>"><?php echo e($item['item_name']); ?></button>
                    <?php if (!empty($item['description'])): ?>
                      <span class="item-desc" style="margin-top:0;"><?php echo e($item['description']); ?></span>
                    <?php endif; ?>
                    <div class="item-card-meta">
                      <span><strong>Location:</strong> <?php echo e($item['location']); ?></span>
                      <span><strong>Contact:</strong> <?php echo e($item['contact']); ?></span>
                      <span><strong>Posted:</strong> <?php echo e(date('d M Y', strtotime($item['created_at']))); ?> · By <?php echo e($item['owner_name'] ?? 'Member'); ?></span>
                    </div>
                    <div class="item-card-actions">
                      <button type="button" class="resolve-btn open-detail-btn" data-item="<?php echo e($payload); ?>">Details</button>
                      <?php if ($can_manage): ?>
                        <a class="edit-link" href="edit_item.php?id=<?php echo (int)$item['id']; ?>">Edit</a>
                        <form method="POST" action="index.php" class="inline-form" onsubmit="return confirm('Mark this listing as resolved? It will be moved to history.');">
                          <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                          <input type="hidden" name="item_id" value="<?php echo (int)$item['id']; ?>">
                          <button class="resolve-btn" type="submit" name="resolve_item">Resolved</button>
                        </form>
                      <?php else: ?>
                        <button type="button" class="claim-btn open-detail-btn" data-item="<?php echo e($payload); ?>">Claim / Contact</button>
                      <?php endif; ?>
                    </div>
                  </div>
                </article>
              <?php endforeach; ?>
            </div>
          <?php else: ?>
            <p class="empty"><?php echo $has_filters ? 'No active listings match your filters.' : 'No active listings yet. Be the first to post one!'; ?></p>
          <?php endif; ?>
        <?php else: ?>
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Item</th>
                  <th>Status</th>
                  <th>Location</th>
                  <th>Contact</th>
                  <th>Posted</th>
                  <th>Action</th>
                </tr>
              </thead>
              <tbody id="listingsContainer">
              <?php if (count($items) > 0): ?>
                <?php foreach ($items as $item): ?>
                  <?php
                    $is_owner = ($item['user_id'] !== null && (int)$item['user_id'] === $user['id']);
                    $can_manage = ($item['user_id'] === null || $is_owner || is_admin($user));
                    $payload = json_encode([
                        'id' => (int)$item['id'],
                        'name' => $item['item_name'],
                        'category' => $item['category'] ?? 'Other',
                        'description' => $item['description'] ?? '',
                        'image' => $item['image_path'] ?? '',
                        'status' => $item['status'],
                        'location' => $item['location'],
                        'contact' => $item['contact'],
                        'owner' => $item['owner_name'] ?? 'Member',
                        'posted' => date('d M Y', strtotime($item['created_at'])),
                        'can_claim' => (!$is_owner && $item['user_id'] !== null),
                    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
                  ?>
                  <tr class="searchable-item" data-search="<?php echo e(mb_strtolower($item['item_name'] . ' ' . $item['location'] . ' ' . ($item['description'] ?? '') . ' ' . ($item['category'] ?? ''))); ?>">
                    <td>
                      <div class="item-cell-wrap">
                        <?php if (!empty($item['image_path'])): ?>
                          <img class="item-thumb" src="<?php echo e($item['image_path']); ?>" alt="<?php echo e($item['item_name']); ?>">
                        <?php endif; ?>
                        <div>
                          <button type="button" class="item-title-btn open-detail-btn" data-item="<?php echo e($payload); ?>"><?php echo e($item['item_name']); ?></button>
                          <?php if (!empty($item['description'])): ?>
                            <span class="item-desc"><?php echo e($item['description']); ?></span>
                          <?php endif; ?>
                          <span class="category-chip"><?php echo e($item['category'] ?? 'Other'); ?></span>
                        </div>
                      </div>
                    </td>
                    <td><span class="status <?php echo strtolower(e($item['status'])); ?>"><?php echo e($item['status']); ?></span></td>
                    <td><?php echo e($item['location']); ?></td>
                    <td><?php echo e($item['contact']); ?></td>
                    <td><?php echo e(date('d M Y', strtotime($item['created_at']))); ?></td>
                    <td class="action-cell">
                      <?php if ($can_manage): ?>
                        <a class="edit-link" href="edit_item.php?id=<?php echo (int)$item['id']; ?>">Edit</a>
                        <form method="POST" action="index.php" class="inline-form" onsubmit="return confirm('Mark this listing as resolved? It will be moved to history.');">
                          <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                          <input type="hidden" name="item_id" value="<?php echo (int)$item['id']; ?>">
                          <button class="resolve-btn" type="submit" name="resolve_item">Resolved</button>
                        </form>
                      <?php else: ?>
                        <button type="button" class="claim-btn open-detail-btn" data-item="<?php echo e($payload); ?>">Claim / Details</button>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr>
                  <td colspan="6" class="empty">
                    <?php echo $has_filters ? 'No active listings match your filters.' : 'No active listings yet. Be the first to post one!'; ?>
                  </td>
                </tr>
              <?php endif; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>

        <?php render_pagination($page, $total_pages, 'index.php', $base_params); ?>
      </div>
    </section>
  <?php endif; ?>
</main>

<dialog class="item-modal" id="itemDetailModal" aria-labelledby="modalTitle">
  <div class="modal-head">
    <h3 id="modalTitle">Item Details</h3>
    <button type="button" class="modal-close" id="modalCloseBtn" aria-label="Close">&times;</button>
  </div>
  <div class="modal-body">
    <img id="modalImage" class="modal-image" src="" alt="" hidden>
    <div style="display:flex;gap:8px;align-items:center;margin-bottom:8px;">
      <span id="modalStatus" class="status"></span>
      <span id="modalCategory" class="category-chip" style="margin-top:0;"></span>
    </div>
    <p id="modalDesc" class="item-desc" style="font-size:14px;margin:0;"></p>
    <div class="modal-meta-grid">
      <div><span class="modal-meta-label">Location</span><span id="modalLocation"></span></div>
      <div><span class="modal-meta-label">Contact</span><span id="modalContact"></span></div>
      <div><span class="modal-meta-label">Posted By</span><span id="modalOwner"></span></div>
      <div><span class="modal-meta-label">Date Posted</span><span id="modalPosted"></span></div>
    </div>
    <form id="modalClaimForm" method="POST" action="index.php" class="section-divider" hidden>
      <h4>Claim or Contact Owner</h4>
      <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
      <input type="hidden" name="item_id" id="modalItemId" value="">
      <label for="claim_message">Message to owner</label>
      <textarea id="claim_message" name="claim_message" maxlength="300" placeholder="Describe where you found it or prove ownership, plus your contact info..." required></textarea>
      <button class="primary-btn" type="submit" name="submit_claim">Send Inquiry</button>
    </form>
  </div>
</dialog>

<script>
(function () {
  var searchInput = document.getElementById('liveSearchInput');
  if (searchInput) {
    searchInput.addEventListener('input', function () {
      var q = searchInput.value.trim().toLowerCase();
      var items = document.querySelectorAll('.searchable-item');
      items.forEach(function (el) {
        var hay = el.getAttribute('data-search') || '';
        el.style.display = (q === '' || hay.indexOf(q) !== -1) ? '' : 'none';
      });
    });
  }

  var modal = document.getElementById('itemDetailModal');
  var closeBtn = document.getElementById('modalCloseBtn');
  if (!modal) return;

  document.querySelectorAll('.open-detail-btn').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var data = JSON.parse(btn.getAttribute('data-item'));
      document.getElementById('modalTitle').textContent = data.name;
      var statusEl = document.getElementById('modalStatus');
      statusEl.textContent = data.status;
      statusEl.className = 'status ' + data.status.toLowerCase();
      document.getElementById('modalCategory').textContent = data.category;

      var descEl = document.getElementById('modalDesc');
      descEl.textContent = data.description || 'No extra details provided.';

      var imgEl = document.getElementById('modalImage');
      if (data.image) {
        imgEl.src = data.image;
        imgEl.alt = data.name;
        imgEl.hidden = false;
      } else {
        imgEl.hidden = true;
        imgEl.src = '';
      }

      document.getElementById('modalLocation').textContent = data.location;
      document.getElementById('modalContact').textContent = data.contact;
      document.getElementById('modalOwner').textContent = data.owner;
      document.getElementById('modalPosted').textContent = data.posted;

      var claimForm = document.getElementById('modalClaimForm');
      if (data.can_claim) {
        document.getElementById('modalItemId').value = data.id;
        claimForm.hidden = false;
      } else {
        claimForm.hidden = true;
      }

      if (typeof modal.showModal === 'function') {
        modal.showModal();
      }
    });
  });

  if (closeBtn) {
    closeBtn.addEventListener('click', function () { modal.close(); });
  }
  modal.addEventListener('click', function (e) {
    if (e.target === modal) modal.close();
  });
})();
</script>

<?php render_footer(); ?>
