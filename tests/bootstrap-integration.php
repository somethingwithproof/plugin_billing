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

// PHPUnit loads bootstrap scripts inside a method scope; declare Cacti core globals
// beforehand so include/global.php, global_arrays.php, global_languages.php, and
// global_settings.php populate $GLOBALS cleanly.
global $config, $cnn_id, $db_conn, $local_db_cnn_id, $remote_db_cnn_id,
	$database_type, $database_default, $database_hostname, $database_username, $database_password,
	$database_port, $database_retries, $database_ssl, $database_ssl_key, $database_ssl_cert,
	$database_ssl_ca, $database_ssl_capath, $database_ssl_verify_server_cert, $database_persist,
	$database_sessions, $database_log, $database_total_queries, $database_last_error, $database_details,
	$rdatabase_default, $rdatabase_hostname, $rdatabase_password,
	$cacti_locale, $cacti_country, $cacti_textdomains, $cacti_version_codes, $lang2locale,
	$i18n, $i18n_modes, $i18n_supported_languages, $i18n_date_placeholders,
	$plugins, $plugins_integrated, $plugin_hooks, $menu, $tabs, $settings, $settings_user,
	$user_auth_realm_filenames, $user_auth_realms, $messages, $colors, $navigation,
	$poller_intervals, $poller_options, $poller_sync_intervals, $cron_intervals,
	$logfile_actions, $logfile_expansion, $logfile_options, $logfile_validation, $logfile_verbosity,
	$logrotate_frequency, $log_tail_lines, $themes, $auth_methods, $availability_options,
	$ping_methods, $reindex_types, $snmp_versions, $snmp_auth_protocols, $snmp_priv_protocols,
	$snmp_security_levels, $rrdtool_versions, $rrdcheck_intervals, $timespans, $daily_timespans,
	$weekly_timespans, $monthly_timespans, $yearly_timespans, $datechar, $dateformats,
	$graph_views, $graph_timespans, $graph_timeshifts, $graph_weekdays, $graphs_per_page,
	$graph_color_alpha, $item_rows, $image_types, $attach_types, $attachment_sizes,
	$automation_log_levels, $boost_max_memory, $boost_max_rows_per_select, $boost_max_runtime,
	$boost_refresh_interval, $dsstats_hourly_avg, $dsstats_max_memory, $dsstats_refresh_interval,
	$page_refresh_interval, $realtime_refresh, $realtime_window, $copyrights,
	$path2calendar, $path2colorpicker, $path2ms, $path2msfilter, $path2timepicker,
	$called_by_script_server, $no_http_headers, $is_request_ajax;

$called_by_script_server = true;

require_once $cactiRoot . '/include/cli_check.php';
require_once dirname(__DIR__) . '/setup.php';
require_once dirname(__DIR__) . '/scripts/ss_billing_stats.php';
billing_boot();
$bootstrapCompleted = true;

if (is_string($previousCwd)) {
	chdir($previousCwd);
}
