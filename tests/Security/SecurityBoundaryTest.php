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

namespace Somethingwithproof\Billing\Tests\Security;

use PHPUnit\Framework\TestCase;
use Somethingwithproof\Billing\Config\ConfigSchema;
use Somethingwithproof\Billing\Connector\ConnectorPayloadBuilder;
use Somethingwithproof\Billing\Connector\CsvStatementExporter;
use Somethingwithproof\Billing\Connector\WebhookDispatcher;
use Somethingwithproof\Billing\Db\PdoDbAdapter;
use Somethingwithproof\Billing\Ledger\BillingException;
use Somethingwithproof\Billing\Ledger\BillingRepository;
use Somethingwithproof\Billing\Log;
use Somethingwithproof\Billing\Security\OutboundGuard;
use Somethingwithproof\Billing\Security\SecretVault;

final class SecurityBoundaryTest extends TestCase {
	public function testOutboundGuardBlocksSsrfSchemesCredentialsAndPrivateIps(): void {
		$guard = new OutboundGuard(10, 65536, static fn (string $host): array => match ($host) {
			'public.example.net'   => ['93.184.216.34'],
			'pubv6.example.net'    => ['2606:2800:220:1:248:1893:25c8:1946'],
			'metadata.example.net' => ['169.254.169.254'],
			'private.example.net'  => ['10.20.30.40'],
			'cgnat.example.net'    => ['100.64.1.2'],
			'v6local.example.net'  => ['fe80::1'],
			'v6mapped.example.net' => ['::ffff:127.0.0.1'],
			'v6compat.example.net' => ['::10.0.0.1'],
			'ula.example.net'      => ['fd12:3456:789a::1'],
			default                => [],
		});

		$valid = $guard->validateUrl('https://public.example.net/hooks/billing');
		$this->assertSame('public.example.net', $valid['host']);
		$this->assertSame(443, $valid['port']);

		$curlOpts = $guard->buildCurlOptions($valid, ['Content-Type: application/json'], '{}');
		$this->assertFalse($curlOpts[CURLOPT_FOLLOWLOCATION]);
		$this->assertSame(0, $curlOpts[CURLOPT_MAXREDIRS]);
		$this->assertTrue($curlOpts[CURLOPT_SSL_VERIFYPEER]);
		$this->assertSame('', $curlOpts[CURLOPT_PROXY]);
		$this->assertSame(['public.example.net:443:93.184.216.34'], $curlOpts[CURLOPT_RESOLVE]);

		// Public IP literal skips CURLOPT_RESOLVE; public IPv6 host brackets the IP in CURLOPT_RESOLVE.
		$validLiteral = $guard->validateUrl('https://93.184.216.34/hooks/billing');
		$literalOpts  = $guard->buildCurlOptions($validLiteral, [], '{}');
		$this->assertArrayNotHasKey(CURLOPT_RESOLVE, $literalOpts);

		$validV6 = $guard->validateUrl('https://pubv6.example.net/hooks/billing');
		$v6Opts  = $guard->buildCurlOptions($validV6, [], '{}');
		$this->assertSame(['pubv6.example.net:443:[2606:2800:220:1:248:1893:25c8:1946]'], $v6Opts[CURLOPT_RESOLVE]);

		$blockedUrls = [
			'http://public.example.net/hook',
			'file:///etc/passwd',
			'https://user:pass@public.example.net/hook',
			'https://public.example.net:8080/hook',
			'https://public.example.net/hook#fragment',
			"https://public.example.net/hook\r\nX-Injected: 1",
			'https://127.0.0.1/hook',
			'https://[::1]/hook',
			'https://metadata.example.net/latest/meta-data/',
			'https://private.example.net/hook',
			'https://cgnat.example.net/hook',
			'https://v6local.example.net/hook',
			'https://v6mapped.example.net/hook',
			'https://v6compat.example.net/hook',
			'https://ula.example.net/hook',
			'https://192.168.1.1/hook',
			'https://172.16.0.1/hook',
		];

		foreach ($blockedUrls as $url) {
			try {
				$guard->validateUrl($url);
				$this->fail('Expected OutboundGuard to reject URL: ' . $url);
			} catch (BillingException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testSecretVaultAes256GcmAadBindingAndExternalKeyfile(): void {
		$rawKey  = random_bytes(32);
		$keyfile = tempnam(sys_get_temp_dir(), 'billing_key_');
		$this->assertIsString($keyfile);
		file_put_contents($keyfile, bin2hex($rawKey) . "\n");

		try {
			$vault = SecretVault::fromKeyfile($keyfile);
			$enc   = $vault->encrypt('sk_live_erp_token_xyz', 'ACME-01');
			$this->assertStringStartsWith('v1:', $enc);
			$this->assertSame('sk_live_erp_token_xyz', $vault->decrypt($enc, 'ACME-01'));

			// Transplanting ciphertext to another account's AAD must fail GCM authentication.
			try {
				$vault->decrypt($enc, 'OTHER-ACCT');
				$this->fail('Expected AAD mismatch to fail GCM authentication.');
			} catch (BillingException) {
				$this->addToAssertionCount(1);
			}

			// Bit-flipping ciphertext must fail GCM authentication.
			$raw = base64_decode(substr($enc, 3), true);
			$this->assertIsString($raw);
			$raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 0x01);
			$tampered              = 'v1:' . base64_encode($raw);

			try {
				$vault->decrypt($tampered, 'ACME-01');
				$this->fail('Expected tampered ciphertext to fail GCM authentication.');
			} catch (BillingException) {
				$this->addToAssertionCount(1);
			}
		} finally {
			@unlink($keyfile);
		}
	}

	public function testCsvFormulaNeutralizationAndCascStateSplit(): void {
		$vectors = [
			'=CMD()|A0',
			'+2+3',
			'-2+3',
			'@SUM(1,2)',
			"\t=HYPERLINK(\"http://evil\")",
			"\n=1+1",
			"\r+1+1",
			"  =1+1",
		];

		foreach ($vectors as $v) {
			$safe = CsvStatementExporter::neutralizeCell($v);
			$this->assertStringStartsWith("'", $safe, 'Formula vector was not neutralized: ' . $v);
		}

		// Plain numbers and negative decimals remain unquoted.
		$this->assertSame('-12.34', CsvStatementExporter::neutralizeCell('-12.34'));
		$this->assertSame('1600.00', CsvStatementExporter::neutralizeCell('1600.00'));

		// ConfigSchema rejects State tables and raw secrets in declarative CasC config.
		$errors = ConfigSchema::validate([
			'plugin_billing_sample'    => [],
			'plugin_billing_statement' => [],
			'secret_ciphertext'        => 'v1:abc',
			'billing_secret_keyfile'   => '/etc/../etc/shadow',
			'billing_burst_warning_pct'  => 90,
			'billing_burst_critical_pct' => 70,
		]);
		$this->assertGreaterThanOrEqual(5, count($errors));
	}

	public function testKeyfilePermissionsWebhookUrlRedactionAndLogSanitization(): void {
		// World-readable keyfile (0644) must be rejected by default.
		$keyfile = tempnam(sys_get_temp_dir(), 'billing_perm_');
		$this->assertIsString($keyfile);
		file_put_contents($keyfile, bin2hex(random_bytes(32)));
		chmod($keyfile, 0644);

		try {
			try {
				SecretVault::fromKeyfile($keyfile);
				$this->fail('Expected world-readable keyfile to be rejected.');
			} catch (BillingException) {
				$this->addToAssertionCount(1);
			}
		} finally {
			@unlink($keyfile);
		}

		// WebhookDispatcher redacts query tokens, userinfo, and fragments before writing export logs.
		$this->assertSame(
			'https://hooks.example.net/v1/billing',
			WebhookDispatcher::redactUrl('https://user:secret@hooks.example.net/v1/billing?api_key=sk_live_123#frag')
		);
		$this->assertSame('[REDACTED_INVALID_URL]', WebhookDispatcher::redactUrl('not-a-valid-url'));

		$repo = new BillingRepository(PdoDbAdapter::createSqliteMemory());
		$guard = new OutboundGuard(5, 8192, static fn (string $h): array => ['93.184.216.34']);
		$dispatcher = new WebhookDispatcher(
			$guard,
			$repo,
			new ConnectorPayloadBuilder(),
			static fn (array $v, array $h, string $b): array => ['status' => 200, 'body' => 'ok', 'error' => '']
		);
		$acct = [
			'account_code'   => 'SEC-1',
			'name'           => 'Sec Test',
			'connector_type' => 'webhook',
			'webhook_url'    => 'https://hooks.example.net/v1/billing?token=super_secret_token',
		];
		$stmt = [
			'id'                 => 1,
			'statement_code'     => 'STMT-SEC-1',
			'currency'           => 'USD',
			'total_amount_minor' => 500,
			'snapshot_json'      => '{"line_items":[]}',
		];
		$res = $dispatcher->dispatchStatement($acct, $stmt, 'whsec_test_123', 1735720000);
		$this->assertTrue($res['ok']);
		$logs = $repo->listExportLogs();
		$this->assertCount(1, $logs);
		$this->assertSame('https://hooks.example.net/v1/billing', $logs[0]['target_url']);
		$this->assertStringNotContainsString('super_secret_token', (string) $logs[0]['target_url']);

		// Log::sanitize removes control characters, Authorization headers, and embedded URL credentials.
		$sanitized = Log::sanitize("Failed\r\nAuthorization: Bearer tok_secret_999\thttps://admin:hunter2@erp.example.net/api");
		$this->assertStringNotContainsString("\n", $sanitized);
		$this->assertStringNotContainsString("\r", $sanitized);
		$this->assertStringNotContainsString('tok_secret_999', $sanitized);
		$this->assertStringNotContainsString('hunter2', $sanitized);
		$this->assertStringContainsString('Authorization: [REDACTED]', $sanitized);
		$this->assertStringContainsString('https://[REDACTED]@erp.example.net/api', $sanitized);
	}
}
