<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';

if (current_user() !== null) {
    redirect('index.php');
}

$name = '';
$email = '';
$role = 'student';
$error = null;

if ($conn !== null && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        set_flash('error', 'Session expired. Please try again.');
        redirect('register.php');
    }

    $name = trim($_POST['name'] ?? '');
    $email = mb_strtolower(trim($_POST['email'] ?? ''));
    $role = $_POST['role'] ?? 'student';
    $password = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    if ($name === '' || $email === '' || $password === '' || $confirm_password === '') {
        $error = 'Please complete all fields.';
    } elseif (!in_array($role, ['student', 'admin'], true)) {
        $error = 'Please select a valid account role.';
    } elseif (mb_strlen($name) > 100) {
        $error = 'Full name must be 100 characters or fewer.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150) {
        $error = 'Please enter a valid email address.';
    } elseif (mb_strlen($password) < 6) {
        $error = 'Password must be at least 6 characters long.';
    } elseif ($password !== $confirm_password) {
        $error = 'Passwords do not match.';
    } else {
        $check = $conn->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $check->bind_param('s', $email);
        $check->execute();
        $exists = $check->get_result()->fetch_assoc();
        $check->close();

        if ($exists) {
            $error = 'An account with this email already exists.';
        } else {
            $password_hash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $conn->prepare('INSERT INTO users (name, email, password_hash, role) VALUES (?, ?, ?, ?)');
            $stmt->bind_param('ssss', $name, $email, $password_hash, $role);
            $stmt->execute();
            $stmt->close();

            set_flash('success', 'Account created! You can now sign in.');
            redirect('login.php');
        }
    }
}

$flash = get_flash();
render_header('Create account');
?>

<main class="container">
  <section class="auth-wrap">
    <div class="panel auth-panel">
      <h2 class="auth-title">Create your account</h2>
      <p class="auth-subtitle">Join UniFind to post and manage campus lost &amp; found items.</p>

      <?php if ($db_error !== null): ?>
        <?php render_db_error($db_error); ?>
      <?php else: ?>
        <?php render_flash($flash); ?>
        <?php if ($error !== null): ?>
          <?php render_flash(['type' => 'error', 'message' => $error]); ?>
        <?php endif; ?>

        <form method="POST" action="register.php">
          <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

          <label for="name">Full name</label>
          <input
            type="text"
            id="name"
            name="name"
            maxlength="100"
            value="<?php echo e($name); ?>"
            placeholder="e.g. Alex Rivera"
            autocomplete="name"
            required
          >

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

          <label for="role">I am a</label>
          <select id="role" name="role" required>
            <option value="student" <?php echo $role === 'student' ? 'selected' : ''; ?>>Student</option>
            <option value="admin" <?php echo $role === 'admin' ? 'selected' : ''; ?>>Admin / Staff</option>
          </select>

          <label for="password">Password</label>
          <input
            type="password"
            id="password"
            name="password"
            minlength="6"
            placeholder="At least 6 characters"
            autocomplete="new-password"
            required
          >

          <label for="confirm_password">Confirm password</label>
          <input
            type="password"
            id="confirm_password"
            name="confirm_password"
            minlength="6"
            placeholder="Re-enter your password"
            autocomplete="new-password"
            required
          >

          <button class="primary-btn" type="submit">Create account</button>
        </form>

        <p class="auth-switch">
          Already have an account? <a href="login.php">Sign in</a>
        </p>
      <?php endif; ?>
    </div>
  </section>
</main>

<?php render_footer(); ?>
