<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';

if (current_user() !== null) {
    redirect('index.php');
}

$email = '';
$error = null;

if ($conn !== null && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        set_flash('error', 'Session expired. Please try again.');
        redirect('login.php');
    }

    $email = mb_strtolower(trim($_POST['email'] ?? ''));
    $password = $_POST['password'] ?? '';

    if ($email === '' || $password === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address and password.';
    } else {
        $stmt = $conn->prepare('SELECT id, name, email, password_hash, role FROM users WHERE email = ? LIMIT 1');
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $result = $stmt->get_result();
        $user = $result->fetch_assoc();
        $stmt->close();

        if ($user && password_verify($password, $user['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            $_SESSION['user'] = [
                'id' => (int)$user['id'],
                'name' => $user['name'],
                'email' => $user['email'],
                'role' => $user['role'] ?: 'student',
            ];
            set_flash('success', 'Welcome back, ' . $user['name'] . '!');
            redirect('index.php');
        }

        $error = 'Invalid email or password.';
    }
}

$flash = get_flash();
render_header('Sign in');
?>

<main class="container">
  <section class="auth-wrap">
    <div class="panel auth-panel">
      <h2 class="auth-title">Sign in to UniFind</h2>
      <p class="auth-subtitle">Access campus lost and found listings with your student account.</p>

      <?php if ($db_error !== null): ?>
        <?php render_db_error($db_error); ?>
      <?php else: ?>
        <?php render_flash($flash); ?>
        <?php if ($error !== null): ?>
          <?php render_flash(['type' => 'error', 'message' => $error]); ?>
        <?php endif; ?>

        <form method="POST" action="login.php">
          <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

          <label for="email">Email address</label>
          <input
            type="email"
            id="email"
            name="email"
            maxlength="150"
            value="<?php echo e($email); ?>"
            placeholder="e.g. alex@campus.edu"
            autocomplete="email"
            required
          >

          <label for="password">Password</label>
          <input
            type="password"
            id="password"
            name="password"
            placeholder="Enter your password"
            autocomplete="current-password"
            required
          >

          <button class="primary-btn" type="submit">Sign in</button>
        </form>

        <p class="auth-switch">
          New to UniFind? <a href="register.php">Create an account</a>
        </p>
      <?php endif; ?>
    </div>
  </section>
</main>

<?php render_footer(); ?>
