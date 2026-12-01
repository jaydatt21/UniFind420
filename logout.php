<?php
require_once __DIR__ . '/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(current_user() ? 'index.php' : 'login.php');
}

if (!verify_csrf($_POST['csrf_token'] ?? null)) {
    set_flash('error', 'Session expired. Please try again.');
    redirect('index.php');
}

$_SESSION = [];
session_regenerate_id(true);
csrf_token();
set_flash('success', 'You have been signed out.');
redirect('login.php');
