<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';

$user = require_login();
$categories = item_categories();
$locations = campus_locations();

$item_id = filter_var($_GET['id'] ?? $_POST['item_id'] ?? null, FILTER_VALIDATE_INT);
if (!$item_id || $item_id <= 0) {
    set_flash('error', 'Invalid listing selected.');
    redirect('index.php');
}

$item = null;
if ($conn !== null) {
    $stmt = $conn->prepare('SELECT * FROM items WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $item_id);
    $stmt->execute();
    $item = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$item) {
        set_flash('error', 'Listing not found.');
        redirect('index.php');
    }

    $can_edit = ($item['user_id'] === null || (int)$item['user_id'] === $user['id'] || is_admin($user));
    if (!$can_edit) {
        set_flash('error', 'You can only edit listings you posted.');
        redirect('index.php');
    }
}

$error = null;

if ($conn !== null && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        set_flash('error', 'Session expired. Please try again.');
        redirect('edit_item.php?id=' . $item_id);
    }

    $name = trim($_POST['item_name'] ?? '');
    $status = $_POST['status'] ?? '';
    $category = $_POST['category'] ?? 'Other';
    $location = trim($_POST['location'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $contact = trim($_POST['contact'] ?? '');
    $remove_image = isset($_POST['remove_image']);

    if ($name === '' || $location === '' || $contact === '' ||
        !in_array($status, ['Lost', 'Found'], true) ||
        !in_array($category, $categories, true)) {
        $error = 'Please complete all required fields correctly.';
    } elseif (mb_strlen($name) > 100 || mb_strlen($location) > 100 || mb_strlen($contact) > 100) {
        $error = 'Item name, location, and contact must be 100 characters or fewer.';
    } elseif (mb_strlen($description) > 255) {
        $error = 'Description must be 255 characters or fewer.';
    } else {
        $upload = handle_image_upload($_FILES['item_image'] ?? null);
        if (!$upload['ok']) {
            $error = $upload['error'];
        } else {
            $new_image_path = $item['image_path'] ?? null;
            if ($upload['path'] !== null) {
                delete_uploaded_image($new_image_path);
                $new_image_path = $upload['path'];
            } elseif ($remove_image) {
                delete_uploaded_image($new_image_path);
                $new_image_path = null;
            }

            $desc_param = $description !== '' ? $description : null;
            $upd = $conn->prepare(
                'UPDATE items
                 SET item_name = ?, category = ?, description = ?, image_path = ?, status = ?, location = ?, contact = ?
                 WHERE id = ?'
            );
            $upd->bind_param(
                'sssssssi',
                $name,
                $category,
                $desc_param,
                $new_image_path,
                $status,
                $location,
                $contact,
                $item_id
            );
            $upd->execute();
            $upd->close();

            set_flash('success', 'Listing updated successfully.');
            redirect('index.php');
        }
    }

    $item['item_name'] = $name;
    $item['status'] = $status;
    $item['category'] = $category;
    $item['location'] = $location;
    $item['description'] = $description;
    $item['contact'] = $contact;
}

render_header('Edit Listing', $user);
?>

<main class="container">
  <section class="hero hero-row">
    <div>
      <h2>Edit Listing</h2>
      <p>Update item details, location, contact info, or attached photo.</p>
    </div>
    <a class="back-btn" href="index.php">&larr; Back to Board</a>
  </section>

  <?php if ($db_error !== null): ?>
    <?php render_db_error($db_error); ?>
  <?php else: ?>
    <section class="auth-wrap" style="padding-top:10px;">
      <div class="panel auth-panel" style="max-width:540px;">
        <?php if ($error !== null): ?>
          <?php render_flash(['type' => 'error', 'message' => $error]); ?>
        <?php endif; ?>

        <form method="POST" action="edit_item.php?id=<?php echo (int)$item_id; ?>" enctype="multipart/form-data">
          <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
          <input type="hidden" name="item_id" value="<?php echo (int)$item_id; ?>">

          <label for="item_name">Item name</label>
          <input type="text" id="item_name" name="item_name" maxlength="100" value="<?php echo e($item['item_name']); ?>" required>

          <label for="status">Listing type</label>
          <select id="status" name="status" required>
            <option value="Lost" <?php echo $item['status'] === 'Lost' ? 'selected' : ''; ?>>Lost</option>
            <option value="Found" <?php echo $item['status'] === 'Found' ? 'selected' : ''; ?>>Found</option>
          </select>

          <label for="category">Category</label>
          <select id="category" name="category" required>
            <?php foreach ($categories as $cat): ?>
              <option value="<?php echo e($cat); ?>" <?php echo ($item['category'] ?? 'Other') === $cat ? 'selected' : ''; ?>><?php echo e($cat); ?></option>
            <?php endforeach; ?>
          </select>

          <label for="location">Location</label>
          <input type="text" id="location" name="location" list="campusLocations" maxlength="100" value="<?php echo e($item['location']); ?>" required>
          <datalist id="campusLocations">
            <?php foreach ($locations as $loc): ?>
              <option value="<?php echo e($loc); ?>">
            <?php endforeach; ?>
          </datalist>

          <label for="description">Details (optional)</label>
          <textarea id="description" name="description" maxlength="255"><?php echo e($item['description'] ?? ''); ?></textarea>

          <label for="contact">Contact details</label>
          <input type="text" id="contact" name="contact" maxlength="100" value="<?php echo e($item['contact']); ?>" required>

          <label for="item_image">Photo (optional, max 2 MB)</label>
          <input type="file" id="item_image" name="item_image" accept="image/jpeg,image/png,image/webp,image/gif">
          <?php if (!empty($item['image_path'])): ?>
            <div class="current-thumb-wrap">
              <img class="item-thumb" src="<?php echo e($item['image_path']); ?>" alt="Current item photo">
              <label class="checkbox-row">
                <input type="checkbox" name="remove_image" value="1">
                <span>Remove current photo</span>
              </label>
            </div>
          <?php endif; ?>

          <button class="primary-btn" type="submit">Save changes</button>
        </form>
      </div>
    </section>
  <?php endif; ?>
</main>

<?php render_footer(); ?>
