<?php
/*
 * SPDX-FileCopyrightText: 2026 Thomas Vincent <thomasvincent@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * This file is part of plugin_billing, a plugin for Cacti.
 * https://github.com/somethingwithproof/plugin_billing
 *
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the Free
 * Software Foundation; either version 2 of the License, or (at your option)
 * any later version.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
 * FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for
 * more details.
 */

$rawCactiRoot = rtrim((string) getenv('CACTI_PATH'), '/');
$cactiRoot    = $rawCactiRoot !== '' ? (realpath($rawCactiRoot) ?: '') : '';

if ($cactiRoot === '' || !is_file($cactiRoot . '/include/cli_check.php')) {
	fwrite(STDERR, "Set CACTI_PATH to a configured Cacti checkout for integration tests.\n");
	exit(2);
}

$previousCwd = getcwd();
chdir($cactiRoot);

global $config, $database_type, $database_default, $database_hostname, $database_username, $database_password, $database_port, $database_retries, $database_ssl, $database_ssl_key, $database_ssl_cert, $database_ssl_ca, $database_ssl_capath, $database_ssl_verify_server_cert, $database_persist, $database_sessions, $db_conn, $local_db_cnn_id, $cnn_id, $plugins, $menu, $tabs, $settings, $user_auth_realm_filenames;

$called_by_script_server = true;

require_once $cactiRoot . '/include/cli_check.php';
require_once dirname(__DIR__) . '/setup.php';
require_once dirname(__DIR__) . '/scripts/ss_billing_stats.php';
billing_boot();

if (is_string($previousCwd)) {
	chdir($previousCwd);
}
