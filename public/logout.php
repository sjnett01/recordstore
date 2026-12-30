<?php
require __DIR__.'/app-bootstrap.php';

$logoutUserId = empty($_SESSION['user_id']) ? null : (int)$_SESSION['user_id'];
set_admin_device_cookie('', time() - 3600);
revoke_user_session();
audit_event('logout', $logoutUserId);
$_SESSION = [];
session_destroy();
redirect('index.php');
