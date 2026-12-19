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

declare(strict_types=1);

namespace Somethingwithproof\Billing\Tests\Unit;

use Somethingwithproof\Billing\Cli\CliRunner;
use Somethingwithproof\Billing\Config\ConfigSchema;
use Somethingwithproof\Billing\Connector\ConnectorPayloadBuilder;
use Somethingwithproof\Billing\Connector\CsvStatementExporter;
use Somethingwithproof\Billing\Connector\WebhookDispatcher;
use Somethingwithproof\Billing\Db\CactiDbAdapter;
use Somethingwithproof\Billing\Db\PdoDbAdapter;
use Somethingwithproof\Billing\Integration\ApiResources;
use Somethingwithproof\Billing\Integration\CascProvider;
use Somethingwithproof\Billing\Integration\DoctorChecks;
use Somethingwithproof\Billing\Integration\McpAbilities;
use Somethingwithproof\Billing\Ledger\BillingException;
use Somethingwithproof\Billing\Ledger\BillingRepository;
use Somethingwithproof\Billing\Ledger\SampleIngestor;
use Somethingwithproof\Billing\Log;
use Somethingwithproof\Billing\Pages;
use Somethingwithproof\Billing\Rating\BurstForecaster;
use Somethingwithproof\Billing\Rating\PercentileCalculator;
use Somethingwithproof\Billing\Rating\PercentileResult;
use Somethingwithproof\Billing\Rating\TariffRater;
use Somethingwithproof\Billing\Rating\TariffTier;
use Somethingwithproof\Billing\Schema;
use Somethingwithproof\Billing\Security\OutboundGuard;
use Somethingwithproof\Billing\Security\SecretVault;
use Somethingwithproof\Billing\Settings;
use Somethingwithproof\Billing\Statement\StatementProof;
use Somethingwithproof\Billing\Statement\StatementService;
use Somethingwithproof\Billing\Ui\PagesRenderer;

afterEach(function () {
		$GLOBALS['__billing_db_mock']        = null;
		$GLOBALS['__billing_options']        = [];
		$GLOBALS['__billing_enabled']        = true;
		$GLOBALS['__billing_allowed_realms'] = [];
		$GLOBALS['__billing_current_page']   = 'index.php';
		$GLOBALS['__billing_hooks']          = [];
		$GLOBALS['__billing_realms']         = [];
		$GLOBALS['__billing_tables']         = [];
		billing_reset_runtime();
	});

it('schema lifecycle cacti db adapter and setup hooks', function () {
		$state = [
			'schema_version' => 0,
			'plugin_version' => '0.0.1',
			'plugin_status'  => 1,
			'hooks_count'    => 0,
			'realms_count'   => 0,
			'table_exists'   => 1,
			'direct_realm'   => 0,
			'group_realm'    => 1,
		];

		$GLOBALS['__billing_db_mock'] = static function (string $op, string $sql, array $params) use (&$state): mixed {
			if ($op === 'execute') {
				if (str_contains($sql, 'REPLACE INTO settings') && ($params[0] ?? '') === 'billing_schema_version') {
					$state['schema_version'] = (int) ($params[1] ?? 0);
				}

				if (str_contains($sql, 'UPDATE plugin_config')) {
					$state['plugin_version'] = (string) ($params[0] ?? '');
				}

				return true;
			}

			if ($op === 'cell') {
				if (str_contains($sql, 'FROM settings')) {
					return $state['schema_version'];
				}

				if (str_contains($sql, 'SELECT version FROM plugin_config')) {
					return $state['plugin_version'];
				}

				if (str_contains($sql, 'SELECT status FROM plugin_config')) {
					return $state['plugin_status'];
				}

				if (str_contains($sql, 'FROM plugin_hooks')) {
					return $state['hooks_count'];
				}

				if (str_contains($sql, 'SELECT COUNT(*) FROM plugin_realms')) {
					return $state['realms_count'];
				}

				if (str_contains($sql, 'information_schema.TABLES')) {
					return $state['table_exists'];
				}

				if (str_contains($sql, 'SELECT id FROM plugin_realms')) {
					return 5;
				}

				if (str_contains($sql, 'FROM user_auth_realm')) {
					return $state['direct_realm'];
				}

				if (str_contains($sql, 'FROM user_auth_group_realm')) {
					return $state['group_realm'];
				}

				return 1;
			}

			if ($op === 'row') {
				return ['id' => 1, 'account_code' => 'A1'];
			}

			if ($op === 'assoc') {
				return [['id' => 1, 'account_code' => 'A1']];
			}

			if ($op === 'insert_id') {
				return 42;
			}

			if ($op === 'affected') {
				return 3;
			}

			return null;
		};

		// Fresh install & upgrade lifecycle.
		plugin_billing_install();
		expect($GLOBALS['__billing_tables'])->toHaveCount(6);
		expect($GLOBALS['__billing_hooks'])->toHaveCount(count(Schema::HOOKS));
		expect($GLOBALS['__billing_realms'])->toHaveCount(count(Pages::realms()));
		expect(plugin_billing_check_config())->toBeTrue();

		// Already current shortcut.
		$state['hooks_count']  = count(Schema::HOOKS);
		$state['realms_count'] = count(Pages::realms());
		expect(plugin_billing_upgrade())->toBeTrue();

		// Downgrade refusal.
		$state['schema_version'] = 99;
		$schema                  = new Schema(false);
		expect($schema->migrate())->toBeFalse();

		// Table creation failure path.
		$state['schema_version'] = 0;
		$state['table_exists']   = 0;
		expect($schema->migrate())->toBeFalse();

		// Uninstall keep vs forget.
		$GLOBALS['__billing_options']['billing_uninstall_keep_tables'] = 'on';
		plugin_billing_uninstall();
		$GLOBALS['__billing_options']['billing_uninstall_keep_tables'] = '';
		plugin_billing_uninstall();

		// CactiDbAdapter methods.
		$adapter = new CactiDbAdapter(false);
		expect($adapter->execute('UPDATE x SET a = ?', [1]))->toBeTrue();
		expect($adapter->affectedRows())->toBe(3);
		expect($adapter->lastInsertId())->toBe(42);
		expect($adapter->fetchRow('SELECT * FROM x'))->toBe(['id' => 1, 'account_code' => 'A1']);
		expect($adapter->fetchAssoc('SELECT * FROM x'))->toHaveCount(1);
		expect($adapter->fetchCell('SELECT 1'))->toBe(1);

		// Save settings & Console hooks (updates both CLI and web session settings caches).
		$GLOBALS['config']['config_options_array'] = ['billing_default_currency' => 'USD'];
		$_SESSION['sess_config_array']             = ['billing_default_currency' => 'USD'];
		expect(billing_save_settings(Settings::fromRow(['billing_default_currency' => 'CAD'])))->toBeTrue();
		expect($GLOBALS['config']['config_options_array']['billing_default_currency'])->toBe('CAD');
		expect($_SESSION['sess_config_array']['billing_default_currency'])->toBe('CAD');
		$GLOBALS['menu']                   = [];
		$GLOBALS['tabs']                   = [];
		$GLOBALS['settings']               = [];
		$GLOBALS['current_user']           = ['enabled' => 'on'];
		$GLOBALS['__billing_current_page'] = 'settings.php';
		billing_config_arrays();
		billing_config_settings();
		$nav = billing_draw_navigation_text([]);
		expect($nav)->toHaveKey('billing_view.php:');
		expect($GLOBALS['tabs'])->toHaveKey('billing');

		// Realm permission via group realm and direct realm.
		expect(McpAbilities::userHasViewRealm(7))->toBeTrue();
		$state['direct_realm'] = 1;
		expect(McpAbilities::userHasViewRealm(7))->toBeTrue();
		expect(McpAbilities::userHasViewRealm(0))->toBeFalse();

		// Page guard when plugin is disabled renders notice cleanly.
		$GLOBALS['__billing_enabled'] = false;
		ob_start();
		$allowed = billing_page_start();
		$out     = (string) ob_get_clean();
		expect($allowed)->toBeFalse();
		expect($out)->toContain('not enabled');

		// Log methods.
		Log::info('test info');
		Log::warning('test warn');
		Log::error('test err');
		expect($GLOBALS['__billing_log'])->not->toBeEmpty();
	});

it('non bandwidth metrics error paths and poller pass', function () {
		$repo     = new BillingRepository(PdoDbAdapter::createSqliteMemory());
		$ingestor = new SampleIngestor($repo);
		$calc     = new PercentileCalculator();
		billing_reset_runtime($repo);

		$acctId     = $repo->upsertAccount(['account_code' => 'COLO-1', 'name' => 'Colocation Power', 'currency' => 'EUR']);
		$contractId = $repo->upsertContract([
			'account_id'         => $acctId,
			'contract_code'      => 'PWR-RACK-1',
			'name'               => 'Rack Power Metering',
			'metric_type'        => 'power',
			'direction_mode'     => 'max_in_out',
			'percentile'         => 95.0,
			'commit_units'       => 50000,
			'unit_divisor'       => 1000000,
			'base_fee_minor'     => 50000,
			'overage_rate_minor' => 15,
			'currency'           => 'EUR',
		]);
		$cid = $repo->addCircuit(['contract_id' => $contractId, 'local_data_id' => 900, 'label' => 'pdu-a']);

		$now        = time();
		$monthStart = (int) gmmktime(0, 0, 0, (int) gmdate('n', $now), 1, (int) gmdate('Y', $now));

		for ($i = 0; $i < 25; $i++) {
			$ingestor->ingestDirectSample($cid, $monthStart + ($i * 300), 0, 0, 120000, 'ok');
		}

		// Power metric with exclude, zero_fill, carry_forward, and circuit active windows.
		$samples = $repo->fetchSamplesByCircuit([$cid], $monthStart, $monthStart + (30 * 300));
		$resEx   = $calc->compute($samples, $monthStart, $monthStart + (30 * 300), 95.0, 'max_in_out', 'floor', 'exclude', [], [$cid => ['active_from' => $monthStart, 'active_until' => $monthStart + (20 * 300)]], 0, 0, 'power');
		$resZero = $calc->compute($samples, $monthStart, $monthStart + (30 * 300), 95.0, 'max_in_out', 'floor', 'zero_fill', [], [], 0, 0, 'power');
		$resCf   = $calc->compute($samples, $monthStart, $monthStart + (30 * 300), 95.0, 'max_in_out', 'floor', 'carry_forward', [], [], 0, 0, 'power');
		expect($resEx->effectiveSamples)->toBe(20);
		expect($resZero->effectiveSamples)->toBe(30);
		expect($resCf->billableValue)->toBe(120000);

		// Poller bottom runs burst check cleanly.
		billing_poller_bottom();
		expect(ss_billing_stats())->toContain('accounts_active:1');

		// Upsert existing account and contract updates cleanly.
		expect($repo->upsertAccount(['account_code' => 'COLO-1', 'name' => 'Colocation Power Updated', 'currency' => 'EUR']))->toBe($acctId);
		expect($repo->upsertContract(['account_id' => $acctId, 'contract_code' => 'PWR-RACK-1', 'name' => 'Rack Power Updated', 'metric_type' => 'power', 'currency' => 'EUR']))->toBe($contractId);
		expect($repo->findCircuitById($cid))->not->toBeNull();

		// TariffTier & TariffRater edge cases (empty tiers fallback, large remainder GCD path, multiple tiers).
		$tiers = TariffTier::parseList([
			['up_to_units' => null, 'rate_minor' => 100],
			['up_to_units' => 500, 'rate_minor' => 200],
			['up_to_units' => 100, 'rate_minor' => 300],
		]);
		expect($tiers[0]->upToUnits)->toBe(100);
		expect($tiers[2]->upToUnits)->toBeNull();
		expect(TariffRater::scaleMinorUnits(0, 100, 10))->toBe(0);
		expect(TariffRater::scaleMinorUnits(-50, 5, 10))->toBe(-25);

		$rater = new TariffRater();
		$pct   = new PercentileResult(500, 0, 0, 10, 10, 0, 0, 0, []);
		$fb    = $rater->rate(['tariff_model' => 'stepped', 'commit_units' => 0, 'unit_divisor' => 100, 'overage_rate_minor' => 20, 'tiers_json' => '[]'], $pct, 100, 200);
		expect($fb['overage_amount_minor'])->toBe(100);
		$fbVol = $rater->rate(['tariff_model' => 'volume', 'commit_units' => 0, 'unit_divisor' => 100, 'overage_rate_minor' => 20, 'tiers_json' => '[]'], $pct, 100, 200);
		expect($fbVol['overage_amount_minor'])->toBe(100);
	});

it('connectors integrations and error branches', function () {
		$repo     = new BillingRepository(PdoDbAdapter::createSqliteMemory());
		$guard    = new OutboundGuard(5, 4096, static fn (string $h): array => ['127.0.0.1']);
		$disp     = new WebhookDispatcher($guard, $repo);
		$acct     = ['account_code' => 'A1', 'connector_type' => 'webhook', 'webhook_url' => 'https://127.0.0.1/hook'];
		$stmt     = ['id' => 1, 'statement_code' => 'S1', 'currency' => 'USD', 'total_amount_minor' => 100, 'snapshot_json' => '{"line_items":[]}'];
		$blocked  = $disp->dispatchStatement($acct, $stmt, 'secret_key_123', 1735700000);
		expect($blocked['ok'])->toBeFalse();
		expect($blocked['error'])->toContain('blocked');

		// DoctorChecks warning (1 failed export) & critical (missing keyfile) & ok (valid keyfile).
		$keyfile = tempnam(sys_get_temp_dir(), 'billing_kf_');
		expect($keyfile)->toBeString();
		file_put_contents($keyfile, random_bytes(32));

		try {
			$checksOk = DoctorChecks::buildChecks(
				static fn (): BillingRepository => $repo,
				static fn (): Settings => new Settings(secretKeyfile: $keyfile),
				'run'
			);
			expect($checksOk[1]['status'])->toBe('warn');
			expect($checksOk[2]['status'])->toBe('ok');

			$checksMissing = DoctorChecks::buildChecks(
				static fn (): BillingRepository => $repo,
				static fn (): Settings => new Settings(secretKeyfile: '/nonexistent/path/key.bin'),
				'run'
			);
			expect($checksMissing[2]['status'])->toBe('fail');

			$vault = SecretVault::fromKeyfile($keyfile);
			expect($vault->decrypt($vault->encrypt('hello')))->toBe('hello');
		} finally {
			@unlink($keyfile);
		}

		// CasC provider plan/apply error and valid branches.
		$live = Settings::fromRow([]);
		$desc = CascProvider::descriptor(
			static function () use (&$live): Settings {
				return $live;
			},
			static function (Settings $s) use (&$live): bool {
				$live = $s;

				return true;
			}
		);
		$badPlan = ($desc['plan'])(['unknown_key' => 1], []);
		expect($badPlan[0]['operation'])->toBe('error');
		$goodPlan = ($desc['plan'])(['billing_default_currency' => 'JPY'], []);
		expect($goodPlan[0]['operation'])->toBe('update');
		$badApply = ($desc['apply'])(['unknown_key' => 1], 'hash', []);
		expect($badApply['ok'])->toBeFalse();
		$goodApply = ($desc['apply'])(['billing_default_currency' => 'JPY'], 'hash', []);
		expect($goodApply['ok'])->toBeTrue();
		expect($live->defaultCurrency)->toBe('JPY');

		// CasC plan/apply validate merged cross-field warning/critical thresholds.
		$badMergedPlan = ($desc['plan'])(['billing_burst_warning_pct' => 95], []);
		expect($badMergedPlan[0]['operation'])->toBe('error');
		$badMergedApply = ($desc['apply'])(['billing_burst_warning_pct' => 95], 'hash', []);
		expect($badMergedApply['ok'])->toBeFalse();

		// ConfigSchema rejects non-finite floats and treats int/float equivalent values as no-op in plan().
		expect(ConfigSchema::validate([
			'billing_default_percentile' => INF,
			'billing_spike_multiplier'   => NAN,
		]))->not->toBeEmpty();
		$noOpPlan = ConfigSchema::plan(
			Settings::fromRow([])->toConfigArray(),
			['billing_default_percentile' => 95]
		);
		expect($noOpPlan['actions'])->toBe([]);

		// Empty string for billing_uninstall_keep_tables parses as false; missing key defaults to true.
		expect(Settings::fromRow(['billing_uninstall_keep_tables' => ''])->uninstallKeepTables)->toBeFalse();
		expect(Settings::fromRow([])->uninstallKeepTables)->toBeTrue();

		// ApiResources get() for missing records returns null.
		$resources = ApiResources::build(static fn (): BillingRepository => $repo);
		expect(($resources[0]['handlers']['get'])('NO-SUCH'))->toBeNull();
		expect(($resources[1]['handlers']['get'])('NO-SUCH'))->toBeNull();
		expect(($resources[2]['handlers']['get'])('NO-SUCH'))->toBeNull();

		// StatementProof malformed cases.
		$badDigest = StatementProof::verify(['proof_sha256' => 'short', 'snapshot_json' => '{}']);
		expect($badDigest['valid'])->toBeFalse();
		$badSnap = StatementProof::verify(['proof_sha256' => str_repeat('a', 64), 'snapshot_json' => '{not-json']);
		expect($badSnap['valid'])->toBeFalse();
		$svc     = new StatementService($repo);
		$missing = $svc->verifyIntegrityByCode('NO-STMT');
		expect($missing['valid'])->toBeFalse();

		// CSV quoting for commas & quotes.
		$encoded = CsvStatementExporter::encodeRow(['normal', 'a,b', 'say "hi"', '']);
		expect($encoded)->toBe('normal,"a,b","say ""hi""",');

		// PagesRenderer with banners and non-empty rows.
		$html = PagesRenderer::renderViewDashboard(
			[['contract_code' => 'C1', 'commit_units' => 100, 'current_percentile_units' => 90, 'consumed_burst_slots' => 5, 'burst_budget_slots' => 432, 'remaining_burst_minutes' => 2135, 'currency' => 'USD', 'projected_overage_minor' => 0, 'severity' => 'ok']],
			$repo->operationalCounts()
		);
		expect($html)->toContain('C1');

		// Settings coercion edge cases.
		$coerced = Settings::fromRow([
			'billing_default_drop_rounding' => 'invalid',
			'billing_default_gap_policy'    => 'invalid',
			'billing_default_currency'      => '123',
			'billing_burst_warning_pct'     => 95,
			'billing_burst_critical_pct'    => 50,
			'billing_uninstall_keep_tables' => false,
		]);
		expect($coerced->defaultDropRounding)->toBe('floor');
		expect($coerced->defaultGapPolicy)->toBe('exclude');
		expect($coerced->defaultCurrency)->toBe('USD');
		expect($coerced->uninstallKeepTables)->toBeFalse();

		// Validation error checks across SampleIngestor, SecretVault, ConfigSchema, CliRunner.
		expect(ConfigSchema::validate([
			'billing_default_percentile'    => 10.0,
			'billing_default_drop_rounding' => 'bad',
			'billing_default_gap_policy'    => 'bad',
			'billing_default_currency'      => 'us',
			'billing_spike_multiplier'      => 99.0,
			'billing_outbound_timeout'      => 999,
			'billing_max_response_bytes'    => 10,
			'billing_burst_warning_pct'     => 5,
			'billing_burst_critical_pct'    => 5,
			'billing_uninstall_keep_tables' => 'yes',
		]))->not->toBeEmpty();

		$runner = new CliRunner(
			$repo,
			$svc,
			new BurstForecaster(),
			new ConnectorPayloadBuilder(),
			static fn (): Settings => Settings::fromRow([]),
			static fn (Settings $s): bool => true
		);
		expect($runner->run(['rate', '--contract=NOPE', '--start=100', '--end=200'])['exitCode'])->toBe(1);
		expect($runner->run(['validate', '--file=/nonexistent/cfg.json'])['exitCode'])->toBe(1);

		// ISO timestamp without timezone offset parses consistently as UTC regardless of default timezone.
		$tzAcct = $repo->upsertAccount(['account_code' => 'TZ-1', 'name' => 'TZ Test', 'currency' => 'USD']);
		$repo->upsertContract(['account_id' => $tzAcct, 'contract_code' => 'TZ-CTR', 'name' => 'TZ Contract', 'currency' => 'USD']);
		$prevTz = date_default_timezone_get();
		date_default_timezone_set('America/New_York');

		try {
			$isoRate = $runner->run(['rate', '--contract=TZ-CTR', '--start=2025-01-01T00:00:00', '--end=2025-01-01T01:00:00']);
			expect($isoRate['exitCode'])->toBe(0);
			$isoDecoded = json_decode($isoRate['stdout'], true);
			expect($isoDecoded)->toBeArray();
			expect($isoDecoded['period_start'])->toBe(1735689600);
			expect($isoDecoded['period_end'])->toBe(1735693200);
		} finally {
			date_default_timezone_set($prevTz);
		}

		// Exception branches.
		foreach ([
			static fn (): mixed => SampleIngestor::alignBucket(-1),
			static fn (): mixed => SampleIngestor::alignBucket(100, 0),
			static fn (): mixed => SampleIngestor::computeCounterRate(0, 10, 0),
			static fn (): mixed => SampleIngestor::computeCounterRate(-1, 10, 300),
			static fn (): mixed => SampleIngestor::computeCounterRate('not-a-number', 10, 300),
			static fn (): mixed => SampleIngestor::computeCounterRate('99999999999999999999', 10, 300),
			static fn (): mixed => SampleIngestor::computeCounterRate(4294967296, 10, 300, 0, 1.5, false),
			static fn (): mixed => SampleIngestor::toResourceMicroUnits(-1.0, 'kwh'),
			static fn (): mixed => SampleIngestor::toResourceMicroUnits(1.0, 'unknown'),
			static fn (): mixed => new SecretVault('too-short'),
			static fn (): mixed => SecretVault::fromKeyfile('/does/not/exist'),
			static fn (): mixed => (new ConnectorPayloadBuilder())->build('invalid', [], []),
			static fn (): mixed => WebhookDispatcher::sign('{}', '', 100),
			static fn (): mixed => new TariffTier(0, 100),
			static fn (): mixed => new TariffTier(100, -1),
		] as $fn) {
			try {
				$fn();
				$this->fail('Expected BillingException to be thrown.');
			} catch (BillingException) {
				$this->addToAssertionCount(1);
			}
		}
	});
