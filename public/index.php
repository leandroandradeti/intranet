<?php
require_once dirname(__DIR__) . '/app/bootstrap.php';

if (!isset($_SESSION['user_id'])) {
	require APP_ROOT . '/app/Http/Shared/intranet_login.php';
	exit;
}

require APP_ROOT . '/app/Http/Intranet/index.php';
