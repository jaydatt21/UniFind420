<?php

function render_header(string $page_title, ?array $user = null): void {
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo e($page_title); ?> | UniFind</title>
<script>
(function () {
  try {
    var t = localStorage.getItem('unifind_theme');
    if (t === 'dark') {
      document.documentElement.setAttribute('data-theme', 'dark');
    }
  } catch (e) {}
})();
</script>
<link rel="stylesheet" href="styles.css?v=<?php echo filemtime(__DIR__ . '/styles.css'); ?>">
</head>
<body>
<header class="topbar">
  <div class="topbar-inner">
    <a class="brand-link" href="index.php">
      <span class="brand-mark" aria-hidden="true">
        <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
          <circle cx="11" cy="11" r="7"/>
          <path d="m21 21-4.35-4.35"/>
        </svg>
      </span>
      <span>
        <span class="brand">UniFind</span>
        <span class="tagline">Campus Lost &amp; Found Portal</span>
      </span>
    </a>
    <div class="topbar-actions">
      <?php if ($user !== null): ?>
        <?php $current_page = basename($_SERVER['PHP_SELF'] ?? ''); ?>
        <nav class="topbar-nav" aria-label="Main navigation">
          <a class="nav-link <?php echo $current_page === 'index.php' ? 'active' : ''; ?>" href="index.php">Board</a>
          <a class="nav-link <?php echo $current_page === 'profile.php' ? 'active' : ''; ?>" href="profile.php">Profile</a>
          <?php if (is_admin($user)): ?>
            <a class="nav-link <?php echo $current_page === 'admin.php' ? 'active' : ''; ?>" href="admin.php">All Records</a>
          <?php endif; ?>
        </nav>
      <?php endif; ?>

      <button class="theme-toggle" id="themeToggle" type="button" aria-label="Toggle dark mode" title="Toggle dark mode">
        <svg class="icon-moon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg>
        <svg class="icon-sun" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="5"/><line x1="12" y1="1" x2="12" y2="3"/><line x1="12" y1="21" x2="12" y2="23"/><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"/><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"/><line x1="1" y1="12" x2="3" y2="12"/><line x1="21" y1="12" x2="23" y2="12"/><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"/><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"/></svg>
      </button>

      <?php if ($user !== null): ?>
        <details class="profile-menu" id="profileMenu">
          <summary class="profile-trigger" aria-label="User profile">
            <span class="profile-avatar" aria-hidden="true">
              <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                <circle cx="12" cy="7" r="4"/>
              </svg>
            </span>
            <span class="profile-name"><?php echo e($user['name']); ?></span>
          </summary>
          <div class="profile-dropdown">
            <div class="profile-info">
              <div class="profile-info-top">
                <span class="profile-info-name"><?php echo e($user['name']); ?></span>
                <span class="role-badge <?php echo is_admin($user) ? 'role-admin' : 'role-student'; ?>">
                  <?php echo is_admin($user) ? 'Admin / Staff' : 'Student'; ?>
                </span>
              </div>
              <div class="profile-info-email"><?php echo e($user['email']); ?></div>
            </div>
            <div class="dropdown-links">
              <a class="dropdown-link" href="profile.php">My Profile &amp; History</a>
              <?php if (is_admin($user)): ?>
                <a class="dropdown-link" href="admin.php">All Records &amp; History</a>
              <?php endif; ?>
            </div>
            <form class="logout-form" method="POST" action="logout.php">
              <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
              <button class="dropdown-logout-btn" type="submit">Sign out</button>
            </form>
          </div>
        </details>
      <?php endif; ?>
    </div>
  </div>
</header>
    <?php
}

function render_flash(?array $flash): void {
    if ($flash === null) {
        return;
    }
    $is_success = ($flash['type'] ?? '') === 'success';
    ?>
    <div class="flash <?php echo e($flash['type']); ?>" role="status">
      <span class="flash-icon" aria-hidden="true">
        <?php if ($is_success): ?>
          <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
        <?php else: ?>
          <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
        <?php endif; ?>
      </span>
      <span><?php echo e($flash['message']); ?></span>
    </div>
    <?php
}

function render_pagination(int $page, int $total_pages, string $base_url, array $params = []): void {
    if ($total_pages <= 1) {
        return;
    }
    $build_url = static function (int $p) use ($base_url, $params): string {
        $params['page'] = $p;
        return $base_url . '?' . http_build_query($params);
    };
    ?>
    <nav class="pagination" aria-label="Pagination">
      <span class="page-info">Page <?php echo $page; ?> of <?php echo $total_pages; ?></span>
      <div class="page-links">
        <?php if ($page > 1): ?>
          <a class="page-link" href="<?php echo e($build_url($page - 1)); ?>">&laquo; Prev</a>
        <?php endif; ?>
        <?php
        $start = max(1, $page - 2);
        $end = min($total_pages, $page + 2);
        for ($i = $start; $i <= $end; $i++):
        ?>
          <a class="page-link <?php echo $i === $page ? 'active' : ''; ?>" href="<?php echo e($build_url($i)); ?>"><?php echo $i; ?></a>
        <?php endfor; ?>
        <?php if ($page < $total_pages): ?>
          <a class="page-link" href="<?php echo e($build_url($page + 1)); ?>">Next &raquo;</a>
        <?php endif; ?>
      </div>
    </nav>
    <?php
}

function render_db_error(string $db_error): void {
    ?>
    <div class="flash error">
      <div>
        <strong>Database connection failed.</strong><br>
        Start MySQL in XAMPP and check your database credentials.<br>
        <small><?php echo e($db_error); ?></small>
      </div>
    </div>
    <?php
}

function render_footer(): void {
    ?>
<footer>
  <div class="container footer-inner">
    <span>UniFind &copy; <?php echo date('Y'); ?> · Campus Lost &amp; Found Portal</span>
  </div>
</footer>
<script>
document.addEventListener('click', function (e) {
  var menu = document.getElementById('profileMenu');
  if (menu && menu.open && !menu.contains(e.target)) {
    menu.open = false;
  }
});

(function () {
  var btn = document.getElementById('themeToggle');
  if (!btn) return;
  btn.addEventListener('click', function () {
    var root = document.documentElement;
    var isDark = root.getAttribute('data-theme') === 'dark';
    if (isDark) {
      root.removeAttribute('data-theme');
      try { localStorage.setItem('unifind_theme', 'light'); } catch (e) {}
    } else {
      root.setAttribute('data-theme', 'dark');
      try { localStorage.setItem('unifind_theme', 'dark'); } catch (e) {}
    }
  });
})();
</script>
</body>
</html>
    <?php
}
