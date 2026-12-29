<?php
require_once dirname(__DIR__) . '/app/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
	$query = [];
	if (($_GET['timeout'] ?? '') === 'true') {
		$query['timeout'] = 'true';
	}
	if (is_string($_GET['return'] ?? null)) {
		$query['return'] = $_GET['return'];
	}

	$location = rtrim(appBaseUrl(), '/') . '/';
	if ($query !== []) {
		$location .= '?' . http_build_query($query);
	}
	header('Location: ' . $location, true, 302);
	exit;
}

require APP_ROOT . '/app/Http/Shared/intranet_login.php';
