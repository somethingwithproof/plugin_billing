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
use Somethingwithproof\Billing\Db\PdoDbAdapter;
use Somethingwithproof\Billing\Ledger\BillingException;
use Somethingwithproof\Billing\Ledger\BillingRepository;
use Somethingwithproof\Billing\Ledger\SampleIngestor;
use Somethingwithproof\Billing\Pages;
use Somethingwithproof\Billing\Rating\BurstForecaster;
use Somethingwithproof\Billing\Schema;
use Somethingwithproof\Billing\Security\OutboundGuard;
use Somethingwithproof\Billing\Settings;
use Somethingwithproof\Billing\Statement\StatementService;
use Somethingwithproof\Billing\Ui\CsrfGuard;
use Somethingwithproof\Billing\Ui\PagesRenderer;

function wm_test_statement_connector_cli_integration_test_assertSchemaClosedAndBounded(array $schema, string $path) {
		$type = is_array($schema['type'] ?? null) ? ($schema['type'][0] ?? null) : ($schema['type'] ?? null);

		if ($type === 'object') {
			expect($schema)->toHaveKey('properties');
			expect($schema['additionalProperties'] ?? null)->toBeFalse();
			$props = is_array($schema['properties']) ? $schema['properties'] : (array) $schema['properties'];

			foreach ((array) ($schema['required'] ?? []) as $req) {
				expect($props)->toHaveKey((string) $req);
			}

			foreach ($props as $k => $prop) {
				if (is_array($prop)) {
					wm_test_statement_connector_cli_integration_test_assertSchemaClosedAndBounded($prop, $path . '.' . $k);
				}
			}
		}

		if ($type === 'array') {
			expect($schema)->toHaveKey('items');
			expect($schema)->toHaveKey('maxItems');
			expect($schema['maxItems'])->toBeInt();

			if (is_array($schema['items'])) {
				wm_test_statement_connector_cli_integration_test_assertSchemaClosedAndBounded($schema['items'], $path . '[]');
			}
		}
	}

beforeEach(function () {
		$this->periodStart = 1735689600;
		$this->periodEnd   = 1735719600;
		$this->repo        = new BillingRepository(PdoDbAdapter::createSqliteMemory());
		$this->statements = new StatementService($this->repo);
		billing_reset_runtime($this->repo);

		$acctId = $this->repo->upsertAccount([
			'account_code'   => 'ISP-CUST-1',
			'name'           => 'Northwind Fiber',
			'external_ref'   => 'cus_991122',
			'currency'       => 'USD',
			'connector_type' => 'stripe',
			'webhook_url'    => 'https://billing.example.net/webhooks/cacti',
		]);
		$contractId = $this->repo->upsertContract([
			'account_id'         => $acctId,
			'contract_code'      => 'TRANSIT-10G',
			'name'               => '10G Burstable Transit',
			'percentile'         => 95.0,
			'commit_units'       => 500_000_000,
			'unit_divisor'       => 1_000_000,
			'base_fee_minor'     => 100000,
			'overage_rate_minor' => 200,
			'currency'           => 'USD',
		]);
		$circuitId = $this->repo->addCircuit([
			'contract_id'    => $contractId,
			'local_data_id'  => 55,
			'label'          => 'xe-0/0/0',
			'port_speed_bps' => 10_000_000_000,
		]);

		$ingestor = new SampleIngestor($this->repo);

		for ($i = 0; $i < 100; $i++) {
			$bps = $i >= 90 ? 800_000_000 : 400_000_000;
			$ingestor->ingestDirectSample($circuitId, $this->periodStart + ($i * 300), $bps, 100_000_000);
		}
	});

it('statement finalization proof verification and tamper detection', function () {
		$stmt = $this->statements->finalize('TRANSIT-10G', $this->periodStart, $this->periodEnd, 'operator1');

		expect($stmt['statement_code'])->toBe('STMT-TRANSIT-10G-202501');
		expect((int) $stmt['billable_units'])->toBe(800_000_000);
		// Commit 500 Mbps, billable 800 Mbps -> 300 Mbps overage @ 200 minor = 60,000 minor + 100,000 base = 160,000 minor ($1,600.00).
		expect((int) $stmt['total_amount_minor'])->toBe(160000);
		expect(strlen((string) $stmt['proof_sha256']))->toBe(64);

		$ok = $this->statements->verifyIntegrityByCode('STMT-TRANSIT-10G-202501');
		expect($ok['valid'])->toBeTrue();

		// Tampering with even 1 minor unit must fail SHA-256 verification.
		$tampered                       = $stmt;
		$tampered['total_amount_minor'] = 159999;
		$bad                            = $this->statements->verifyIntegrity($tampered);
		expect($bad['valid'])->toBeFalse();
		expect($bad['reason'])->toContain('mismatch');

		// Re-finalizing same contract & period must be refused.
		try {
			$this->statements->finalize('TRANSIT-10G', $this->periodStart, $this->periodEnd, 'operator1');
			$this->fail('Expected re-finalization of identical period to throw.');
		} catch (BillingException) {
			$this->addToAssertionCount(1);
		}

		// Tampering with finalized_by or omitting snapshot sections must fail proof verification.
		$tamperedActor                 = $stmt;
		$tamperedActor['finalized_by'] = 'other-actor';
		expect($this->statements->verifyIntegrity($tamperedActor)['valid'])->toBeFalse();

		$missingSections                  = $stmt;
		$missingSections['snapshot_json'] = json_encode(['contract' => []]);
		expect($this->statements->verifyIntegrity($missingSections)['valid'])->toBeFalse();

		// Malformed float value inside dropped_peaks must fail verification instead of silently casting to int.
		$decodedSnap                        = json_decode((string) $stmt['snapshot_json'], true);
		expect($decodedSnap)->toBeArray();
		$decodedSnap['dropped_peaks'][0]['value'] = ((int) $decodedSnap['dropped_peaks'][0]['value']) + 0.5;
		$floatPeakStmt                      = $stmt;
		$floatPeakStmt['snapshot_json']     = json_encode($decodedSnap);
		expect($this->statements->verifyIntegrity($floatPeakStmt)['valid'])->toBeFalse();

		// Multiple sub-day disjoint periods on the same UTC date get distinct exact-timestamp fallback statement codes.
		$secondStart = $this->periodEnd;
		$secondEnd   = $secondStart + (10 * 300);
		$thirdStart  = $secondEnd;
		$thirdEnd    = $thirdStart + (10 * 300);
		$stmt2       = $this->statements->finalize('TRANSIT-10G', $secondStart, $secondEnd, 'operator1');
		$stmt3       = $this->statements->finalize('TRANSIT-10G', $thirdStart, $thirdEnd, 'operator1');
		expect($stmt2['statement_code'])->not->toBe($stmt['statement_code']);
		expect($stmt3['statement_code'])->not->toBe($stmt2['statement_code']);
		expect($this->statements->verifyIntegrityByCode((string) $stmt2['statement_code'])['valid'])->toBeTrue();
		expect($this->statements->verifyIntegrityByCode((string) $stmt3['statement_code'])['valid'])->toBeTrue();

		// Finalizing a future periodEnd must be refused.
		expect(function (): void {
			$this->statements->finalize('TRANSIT-10G', time() - 300, time() + 86400, 'operator1');
		})->toThrow(BillingException::class);
	});

it('all six erp adapters focus export csv and signed webhooks', function () {
		$stmt    = $this->statements->finalize('TRANSIT-10G', $this->periodStart, $this->periodEnd, 'cli');
		$account = $this->repo->findAccountByCode('ISP-CUST-1');
		expect($account)->not->toBeNull();

		$builder = new ConnectorPayloadBuilder();

		foreach (ConnectorPayloadBuilder::CONNECTORS as $type) {
			$payload = $builder->build($type, $account, $stmt);
			expect($payload)->not->toBeEmpty();
		}

		$stripe = $builder->build('stripe', $account, $stmt);
		expect($stripe['currency'])->toBe('usd');
		expect($stripe['invoice_items'])->toHaveCount(2);

		$focus = $builder->buildFocusExport($account, $stmt);
		expect($focus)->toHaveCount(2);
		expect($focus[0]['FocusVersion'])->toBe('1.0');
		expect($focus[0]['x_ProofSha256'])->toBe($stmt['proof_sha256']);
		expect($focus[1]['PricingQuantity'])->toBe(300.0);
		expect($focus[1]['ConsumedQuantity'])->toBe(800.0);

		// Blank external_ref falls back to account_code; currency decimals & PHP_INT_MIN formatting; Kill Bill metric mapping.
		$blankRefAcct = array_merge($account, ['external_ref' => '   ']);
		$stripeFallback = $builder->build('stripe', $blankRefAcct, $stmt);
		expect($stripeFallback['customer'])->toBe('ISP-CUST-1');
		expect(ConnectorPayloadBuilder::formatDecimalMajor(1500, 'JPY'))->toBe('1500');
		expect(ConnectorPayloadBuilder::formatDecimalMajor(1500, 'KWD'))->toBe('1.500');
		expect(ConnectorPayloadBuilder::formatDecimalMajor(PHP_INT_MIN, 'USD'))->toBe('-92233720368547758.08');

		$powerStmt = array_merge($stmt, [
			'snapshot_json' => json_encode([
				'contract'   => ['metric_type' => 'power', 'unit_divisor' => 1000000],
				'line_items' => [['code' => 'overage', 'description' => 'Power', 'quantity' => 10.0, 'unit_rate_minor' => 15, 'amount_minor' => 150]],
			]),
		]);
		$kbPower = $builder->build('killbill', $account, $powerStmt);
		expect($kbPower['unitUsageRecords'][0]['unitType'])->toBe('kwh_micro');

		$csv = CsvStatementExporter::exportStatements([
			array_merge($stmt, ['account_code' => $account['account_code'], 'account_name' => $account['name']]),
		]);
		expect($csv)->toContain('STMT-TRANSIT-10G-202501');
		expect($csv)->toContain('1600.00');

		// Signed HTTPS webhook delivery with injectable resolver and transport.
		$guard      = new OutboundGuard(5, 8192, static fn (string $h): array => ['93.184.216.34']);
		$captured   = [];
		$dispatcher = new WebhookDispatcher(
			$guard,
			$this->repo,
			$builder,
			static function (array $validated, array $headers, string $body) use (&$captured): array {
				$captured = ['validated' => $validated, 'headers' => $headers, 'body' => $body];

				return ['status' => 202, 'body' => '{"accepted":true}', 'error' => ''];
			}
		);

		$ts     = 1735720000;
		$secret = 'whsec_test_signing_key_256bit';
		$res    = $dispatcher->dispatchStatement($account, $stmt, $secret, $ts);

		expect($res['ok'])->toBeTrue();
		expect($res['http_status'])->toBe(202);
		expect(WebhookDispatcher::verifySignature($captured['body'], $secret, $res['signature'], $ts, 300, $ts + 10))->toBeTrue();
		expect(WebhookDispatcher::verifySignature($captured['body'], $secret, $res['signature'], $ts, 300, $ts + 600))->toBeFalse();
		expect($this->repo->listExportLogs())->toHaveCount(1);
	});

it('cli runner all commands and apply confirm plan hash', function () {
		$current = Settings::fromRow([]);
		$runner  = new CliRunner(
			$this->repo,
			$this->statements,
			new BurstForecaster(),
			new ConnectorPayloadBuilder(),
			static function () use (&$current): Settings {
				return $current;
			},
			static function (Settings $next) use (&$current): bool {
				$current = $next;

				return true;
			}
		);

		$health = $runner->run(['health', '--format=json']);
		expect($health['exitCode'])->toBe(0);
		expect($health['stdout'])->toContain('"accounts_active": 1');

		$rate = $runner->run(['rate', '--contract=TRANSIT-10G', '--start=' . $this->periodStart, '--end=' . $this->periodEnd]);
		expect($rate['exitCode'])->toBe(0);
		expect($rate['stdout'])->toContain('"total_amount_minor": 160000');

		$fin = $runner->run(['finalize', '--contract=TRANSIT-10G', '--start=' . $this->periodStart, '--end=' . $this->periodEnd, '--actor=cli-test']);
		expect($fin['exitCode'])->toBe(0);

		$ver = $runner->run(['verify', '--statement=STMT-TRANSIT-10G-202501', '--format=text']);
		expect($ver['exitCode'])->toBe(0);
		expect($ver['stdout'])->toContain('valid: 1');

		$fc = $runner->run(['forecast', '--contract=TRANSIT-10G', '--start=' . $this->periodStart, '--end=' . $this->periodEnd, '--as-of=' . $this->periodEnd]);
		expect($fc['exitCode'])->toBe(0);
		expect($fc['stdout'])->toContain('"severity": "breached"');

		$expCsv   = $runner->run(['export-usage', '--statement=STMT-TRANSIT-10G-202501', '--format=csv']);
		$expFocus = $runner->run(['export-usage', '--statement=STMT-TRANSIT-10G-202501', '--format=focus']);
		expect($expCsv['exitCode'])->toBe(0);
		expect($expFocus['exitCode'])->toBe(0);
		expect($expFocus['stdout'])->toContain('FocusVersion');

		$expCfg = $runner->run(['export', '--format=json']);
		expect($expCfg['exitCode'])->toBe(0);
		expect($expCfg['stdout'])->toContain('billing_default_percentile');

		// Validate -> Plan -> Apply with --confirm=<PLAN_HASH>.
		$tmpFile = tempnam(sys_get_temp_dir(), 'billing_cfg_');
		expect($tmpFile)->toBeString();
		file_put_contents($tmpFile, json_encode(['billing_default_currency' => 'EUR', 'billing_outbound_timeout' => 15]));

		try {
			$val = $runner->run(['validate', '--file=' . $tmpFile]);
			expect($val['exitCode'])->toBe(0);

			$plan     = $runner->run(['plan', '--file=' . $tmpFile]);
			$planData = json_decode($plan['stdout'], true);
			expect($planData)->toBeArray();
			$hash     = (string) $planData['plan_hash'];

			$badApply = $runner->run(['apply', '--file=' . $tmpFile, '--confirm=wronghash']);
			expect($badApply['exitCode'])->toBe(2);

			$goodApply = $runner->run(['apply', '--file=' . $tmpFile, '--confirm=' . $hash]);
			expect($goodApply['exitCode'])->toBe(0);
			expect($current->defaultCurrency)->toBe('EUR');
			expect($current->outboundTimeout)->toBe(15);
		} finally {
			@unlink($tmpFile);
		}

		$help    = $runner->run(['help']);
		$unknown = $runner->run(['nonexistent']);
		expect($help['exitCode'])->toBe(0);
		expect($unknown['exitCode'])->toBe(2);
	});

it('setup hooks realms integrations ui and script server', function () {
		expect(billing_php_supported())->toBeTrue();
		expect(billing_boot())->toBeTrue();
		expect(plugin_billing_version()['name'] ?? '')->toBe('billing');
		expect(Schema::tables())->toHaveCount(6);
		expect(Pages::realms())->toHaveCount(3);
		expect(Settings::form())->not->toBeEmpty();

		// 3-tier realm inheritance: Admin > Operator > View.
		global $user_auth_realm_filenames;
		$user_auth_realm_filenames = [
			'billing_view.php'     => 101,
			'billing_operator.php' => 102,
			'billing_admin.php'    => 103,
		];
		$_SESSION['sess_user_id']          = 1;
		$GLOBALS['__billing_allowed_realms'] = [103];
		$GLOBALS['__billing_current_page']   = 'billing_view.php';
		expect(billing_page_allowed())->toBeTrue();
		expect($user_auth_realm_filenames['billing_view.php'])->toBe(103);

		// Decoupled ecosystem hooks (CasC, Doctor, MCP Abilities, API Resources).
		$cascReg = new class() {
			/** @var list<array<string, mixed>> */
			public array $registered = [];
			public function register(array $descriptor): void {
				$this->registered[] = $descriptor;
			}
		};
		billing_casc_register_providers($cascReg);
		expect($cascReg->registered)->toHaveCount(1);
		expect($cascReg->registered[0]['slug'])->toBe('billing');
		expect(($cascReg->registered[0]['export'])([]))->toBeArray();
		expect(($cascReg->registered[0]['validate'])(['billing_default_currency' => 'USD']))->toBe([]);

		$checks = billing_doctor_register_checks(['mode' => 'run', 'plugin' => 'billing']);
		expect($checks)->toHaveCount(3);

		foreach ($checks as $check) {
			expect($check['plugin'])->toBe('billing');
			expect((string) $check['id'])->toStartWith('billing.');
			expect($check['status'])->toBe('ok');
		}

		$listChecks = billing_doctor_register_checks(['mode' => 'list', 'plugin' => 'billing']);
		expect($listChecks)->toHaveCount(3);
		expect($listChecks[0]['status'])->toBe('info');

		$debug = billing_doctor_register_debug_info(['plugin' => 'billing']);
		expect($debug)->toHaveCount(1);
		expect($debug[0]['id'])->toBe('billing.overview');
		expect($debug[0]['fields']['secret_keyfile_value']['value'])->toBe('[REDACTED]');

		$mcpReg = new class() {
			/** @var list<string> */
			public array $events = [];
			/** @var array<string, array<string, mixed>> */
			public array $abilities = [];
			public function registerCategory(string $id, string $label): void {
				$this->events[] = 'category:' . $id . ':' . $label;
			}
			/** @param array<string, mixed> $spec */
			public function register(string $name, array $spec): void {
				$this->events[]         = 'ability:' . $name;
				$this->abilities[$name] = $spec;
			}
		};
		billing_abilities_register($mcpReg);
		expect($mcpReg->events[0] ?? null)->toBe('category:billing:Billing');
		expect($mcpReg->events[1] ?? null)->toBe('ability:billing-list-accounts');
		expect($mcpReg->abilities)->toHaveKey('billing-list-accounts');
		expect($mcpReg->abilities)->toHaveKey('billing-get-forecast');
		expect($mcpReg->abilities)->toHaveKey('billing-verify-statement');
		expect($mcpReg->abilities['billing-list-accounts']['output_schema']['properties']['accounts']['maxItems'])->toBe(1000);

		foreach ($mcpReg->abilities as $abilityId => $spec) {
			wm_test_statement_connector_cli_integration_test_assertSchemaClosedAndBounded($spec['input_schema'], $abilityId . '.input_schema');
			wm_test_statement_connector_cli_integration_test_assertSchemaClosedAndBounded($spec['output_schema'], $abilityId . '.output_schema');
		}

		// Duplicate category LogicException must not abort ability registration.
		$dupMcpReg = new class() {
			/** @var array<string, array<string, mixed>> */
			public array $abilities = [];
			public function registerCategory(string $id, string $label): void {
				throw new \LogicException('Duplicate category');
			}
			/** @param array<string, mixed> $spec */
			public function register(string $name, array $spec): void {
				$this->abilities[$name] = $spec;
			}
		};
		billing_abilities_register($dupMcpReg);
		expect($dupMcpReg->abilities)->toHaveCount(3);

		$acctList = ($mcpReg->abilities['billing-list-accounts']['execute'])(1, new \stdClass());
		expect($acctList['accounts'])->toHaveCount(1);

		$resources = billing_api_register_resources([]);
		expect($resources)->toHaveCount(3);
		expect($resources[0]['collection'])->toBe('billingAccounts');
		expect($resources[0]['realm_read'])->toBe('billing_view.php');
		$apiAccts = ($resources[0]['handlers']['list'])();
		expect($apiAccts[0])->not->toHaveKey('secret_ciphertext');

		// Script server output contains all 8 required Cacti fields.
		$statsOut = ss_billing_stats();
		foreach (['accounts_active:', 'contracts_active:', 'circuits_total:', 'statements_finalized:', 'accounts_over_commit:', 'burst_warning_count:', 'exports_failed:', 'samples_24h:'] as $field) {
			expect($statsOut)->toContain($field);
		}

		// UI renderers and CSRF guard.
		$session = [];
		$field   = CsrfGuard::hiddenField($session);
		$token   = CsrfGuard::token($session);
		expect(CsrfGuard::verify($session, $token))->toBeTrue();
		expect(CsrfGuard::verify($session, 'invalid'))->toBeFalse();
		expect(PagesRenderer::renderViewDashboard([], $this->repo->operationalCounts()))->toContain('Active Accounts');
		expect(PagesRenderer::renderOperatorConsole($field, [], $this->repo->listContracts(), ['ok'], []))->toContain('Finalized Statements');
		expect(PagesRenderer::renderAdminConsole($field, Settings::fromRow([]), $this->repo->listAccounts(), $this->repo->listContracts(), [], []))->toContain('Save Account');

		// ConfigSchema plan hash determinism.
		$p1 = ConfigSchema::plan(Settings::fromRow([])->toConfigArray(), ['billing_default_currency' => 'GBP']);
		$p2 = ConfigSchema::plan(Settings::fromRow([])->toConfigArray(), ['billing_default_currency' => 'GBP']);
		expect($p2['plan_hash'])->toBe($p1['plan_hash']);
	});
