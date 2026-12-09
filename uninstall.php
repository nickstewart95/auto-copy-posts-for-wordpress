<?php

if (!defined('WP_UNINSTALL_PLUGIN')) {
	exit();
}

if (file_exists(__DIR__ . '/src/vendor/autoload.php')) {
	require_once __DIR__ . '/src/vendor/autoload.php';
}

use Nickstewart\AutoCopy\AutoCopy;

$auto_copy = AutoCopy::getInstance();
$auto_copy->delete();
