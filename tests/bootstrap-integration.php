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

$bootstrapCompleted = false;
register_shutdown_function(static function () use (&$bootstrapCompleted): void {
	if (!$bootstrapCompleted) {
		fwrite(STDERR, "Integration bootstrap aborted prematurely before completing Cacti initialization.\n");
		exit(1);
	}
});

$called_by_script_server = true;

require_once $cactiRoot . '/include/cli_check.php';
require_once dirname(__DIR__) . '/setup.php';
require_once dirname(__DIR__) . '/scripts/ss_billing_stats.php';
billing_boot();
$bootstrapCompleted = true;

if (is_string($previousCwd)) {
	chdir($previousCwd);
}
