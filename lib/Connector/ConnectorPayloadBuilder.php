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

namespace Somethingwithproof\Billing\Connector;

use Somethingwithproof\Billing\Ledger\BillingException;

/**
 * Builds structured ERP billing payloads for WHMCS, HostBill, Blesta,
 * UISP/UCRM, Kill Bill, Stripe Billing, generic signed webhooks, and
 * FOCUS 1.0-aligned JSON usage exports.
 */
final class ConnectorPayloadBuilder {
	/**
	 * Supported ERP connector adapter identifiers.
	 */
	public const CONNECTORS = ['webhook', 'whmcs', 'hostbill', 'blesta', 'uisp', 'killbill', 'stripe'];

	/**
	 * Build a connector-specific payload for a finalized billing statement.
	 *
	 * @param string $connectorType Adapter slug (whmcs, hostbill, blesta, uisp, killbill, stripe, webhook).
	 * @param array<string, mixed> $account Billing account row.
	 * @param array<string, mixed> $statement Finalized statement row.
	 * @return array<string, mixed>
	 */
	public function build(string $connectorType, array $account, array $statement): array {
		$type = strtolower(trim($connectorType));

		if (!in_array($type, self::CONNECTORS, true)) {
			throw new BillingException('Unsupported ERP connector type: ' . $connectorType);
		}

		$snapshot   = self::decodeSnapshot($statement);
		$contract   = is_array($snapshot['contract'] ?? null) ? $snapshot['contract'] : [];
		$lineItems  = is_array($snapshot['line_items'] ?? null) ? $snapshot['line_items'] : [];
		$currency   = strtoupper(self::asString($statement['currency'] ?? 'USD'));
		$totalMin   = self::asInt($statement['total_amount_minor'] ?? 0);
		$rawExtRef  = trim(self::asString($account['external_ref'] ?? ''));
		$extRef     = $rawExtRef !== '' ? $rawExtRef : trim(self::asString($account['account_code'] ?? ''));
		$stmtCode   = self::asString($statement['statement_code'] ?? '');
		$proof      = self::asString($statement['proof_sha256'] ?? '');
		$startIso   = gmdate('Y-m-d\TH:i:s\Z', self::asInt($statement['period_start'] ?? 0));
		$endIso     = gmdate('Y-m-d\TH:i:s\Z', self::asInt($statement['period_end'] ?? 0));
		$metricType = strtolower(self::asString($contract['metric_type'] ?? 'bandwidth'));
		$kbUnitMap  = [
			'bandwidth' => ['unit' => 'mbps_95th', 'amount' => self::asInt($statement['billable_mbps_x1000'] ?? 0)],
			'power'     => ['unit' => 'kwh_micro', 'amount' => self::asInt($statement['billable_units'] ?? 0)],
			'storage'   => ['unit' => 'tib_hours_micro', 'amount' => self::asInt($statement['billable_units'] ?? 0)],
			'gpu'       => ['unit' => 'gpu_hours_micro', 'amount' => self::asInt($statement['billable_units'] ?? 0)],
		];

		if ($type === 'killbill' && !isset($kbUnitMap[$metricType])) {
			throw new BillingException('Unsupported Kill Bill metric_type: ' . $metricType);
		}

		$kbUsage = $kbUnitMap[$metricType] ?? $kbUnitMap['bandwidth'];

		return match ($type) {
			'whmcs' => [
				'action'       => 'CreateInvoice',
				'userid'       => $extRef,
				'currency'     => $currency,
				'date'         => gmdate('Y-m-d', self::asInt($statement['finalized_at'] ?? time())),
				'notes'        => sprintf('Statement %s | Proof SHA-256: %s', $stmtCode, $proof),
				'items'        => array_map(
					static fn (array $item): array => [
						'description' => self::asString($item['description'] ?? 'Transit usage'),
						'amount'      => self::formatDecimalMajor(self::asInt($item['amount_minor'] ?? 0), $currency),
						'taxed'       => false,
					],
					self::filterArrayItems($lineItems)
				),
				'total_minor'  => $totalMin,
				'proof_sha256' => $proof,
			],
			'hostbill' => [
				'call'         => 'addInvoice',
				'client_id'    => $extRef,
				'currency'     => $currency,
				'external_id'  => $stmtCode,
				'period_start' => $startIso,
				'period_end'   => $endIso,
				'items'        => array_map(
					static fn (array $item): array => [
						'description' => self::asString($item['description'] ?? 'Metered usage'),
						'amount'      => self::formatDecimalMajor(self::asInt($item['amount_minor'] ?? 0), $currency),
						'qty'         => 1,
					],
					self::filterArrayItems($lineItems)
				),
				'proof_sha256' => $proof,
			],
			'blesta' => [
				'model'        => 'Invoices',
				'method'       => 'add',
				'vars'         => [
					'client_id' => $extRef,
					'currency'  => $currency,
					'note_public' => sprintf('Statement %s (%s to %s)', $stmtCode, $startIso, $endIso),
					'lines'     => array_map(
						static fn (array $item): array => [
							'description' => self::asString($item['description'] ?? 'Usage charge'),
							'qty'         => 1,
							'amount'      => self::formatDecimalMajor(self::asInt($item['amount_minor'] ?? 0), $currency),
						],
						self::filterArrayItems($lineItems)
					),
				],
				'proof_sha256' => $proof,
			],
			'uisp' => [
				'clientId'     => $extRef,
				'currencyCode' => $currency,
				'invoiceNumber' => $stmtCode,
				'items'        => array_map(
					static fn (array $item): array => [
						'label'    => self::asString($item['description'] ?? 'Burstable transit'),
						'quantity' => 1,
						'price'    => self::formatDecimalMajor(self::asInt($item['amount_minor'] ?? 0), $currency),
						'unit'     => 'period',
					],
					self::filterArrayItems($lineItems)
				),
				'attributes'   => [
					'proof_sha256' => $proof,
					'period_start' => $startIso,
					'period_end'   => $endIso,
				],
			],
			'killbill' => [
				'accountExternalKey' => $extRef,
				'currency'           => $currency,
				'trackingId'         => $stmtCode,
				'unitUsageRecords'   => [
					[
						'unitType'     => $kbUsage['unit'],
						'usageRecords' => [
							[
								'recordDate' => gmdate('Y-m-d', self::asInt($statement['period_end'] ?? time())),
								'amount'     => $kbUsage['amount'],
							],
						],
					],
				],
				'charges' => array_map(
					static fn (array $item): array => [
						'description'  => self::asString($item['description'] ?? 'Usage charge'),
						'amount_minor' => self::asInt($item['amount_minor'] ?? 0),
						'currency'     => $currency,
					],
					self::filterArrayItems($lineItems)
				),
				'proof_sha256' => $proof,
			],
			'stripe' => [
				'object'       => 'billing.invoice_bundle',
				'customer'     => $extRef,
				'currency'     => strtolower($currency),
				'idempotency'  => $stmtCode,
				'invoice_items' => array_map(
					static fn (array $item): array => [
						'amount'      => self::asInt($item['amount_minor'] ?? 0),
						'currency'    => strtolower($currency),
						'description' => self::asString($item['description'] ?? 'Usage charge'),
						'metadata'    => [
							'statement_code' => $stmtCode,
							'item_code'      => self::asString($item['code'] ?? 'usage'),
						],
					],
					self::filterArrayItems($lineItems)
				),
				'metadata' => [
					'statement_code' => $stmtCode,
					'period_start'   => $startIso,
					'period_end'     => $endIso,
					'proof_sha256'   => $proof,
				],
			],
			default => [
				'event'        => 'billing.statement.finalized',
				'statement_code' => $stmtCode,
				'account_code' => self::asString($account['account_code'] ?? ''),
				'external_ref' => $extRef,
				'currency'     => $currency,
				'period_start' => $startIso,
				'period_end'   => $endIso,
				'billable_units' => self::asInt($statement['billable_units'] ?? 0),
				'billable_mbps_x1000' => self::asInt($statement['billable_mbps_x1000'] ?? 0),
				'total_amount_minor' => $totalMin,
				'line_items'   => self::filterArrayItems($lineItems),
				'proof_sha256' => $proof,
			],
		};
	}

	/**
	 * Build a FinOps FOCUS 1.0-aligned JSON usage export record for a finalized statement.
	 *
	 * @param array<string, mixed> $account Billing account row.
	 * @param array<string, mixed> $statement Finalized statement row.
	 * @return list<array<string, mixed>> FOCUS 1.0 line records.
	 */
	public function buildFocusExport(array $account, array $statement): array {
		$snapshot  = self::decodeSnapshot($statement);
		$contract  = is_array($snapshot['contract'] ?? null) ? $snapshot['contract'] : [];
		$lineItems = self::filterArrayItems(is_array($snapshot['line_items'] ?? null) ? $snapshot['line_items'] : []);

		$accountCode = self::asString($account['account_code'] ?? '');
		$accountName = self::asString($account['name'] ?? $accountCode);
		$currency    = strtoupper(self::asString($statement['currency'] ?? 'USD'));
		$startIso    = gmdate('Y-m-d\TH:i:s\Z', self::asInt($statement['period_start'] ?? 0));
		$endIso      = gmdate('Y-m-d\TH:i:s\Z', self::asInt($statement['period_end'] ?? 0));
		$metricType  = self::asString($contract['metric_type'] ?? 'bandwidth');
		$contractCd  = self::asString($contract['contract_code'] ?? '');
		$stmtCode    = self::asString($statement['statement_code'] ?? '');
		$proof       = self::asString($statement['proof_sha256'] ?? '');

		$serviceCategory = match ($metricType) {
			'power'   => 'Colocation Power',
			'storage' => 'Storage',
			'gpu'     => 'AI and Machine Learning',
			default   => 'Networking',
		};

		$consumedUnit = match ($metricType) {
			'power'   => 'kWh',
			'storage' => 'TiB-Hours',
			'gpu'     => 'GPU-Hours',
			default   => 'Mbps-95th',
		};

		$records = [];

		foreach ($lineItems as $item) {
			$minor   = self::asInt($item['amount_minor'] ?? 0);
			$qtyRaw  = self::asInt($item['quantity_units'] ?? 0);
			$divisor = max(1, self::asInt($item['unit_divisor'] ?? 1000000));
			$code    = self::asString($item['code'] ?? '');
			$pricing = round($qtyRaw / $divisor, 6);
			$measuredRaw = $code === 'transfer_overage'
				? self::asInt($statement['total_transfer_bytes'] ?? $qtyRaw)
				: self::asInt($statement['billable_units'] ?? $qtyRaw);

			$records[] = [
				'FocusVersion'       => '1.0',
				'BillingAccountId'   => $accountCode,
				'BillingAccountName' => $accountName,
				'BillingCurrency'    => $currency,
				'BillingPeriodStart' => $startIso,
				'BillingPeriodEnd'   => $endIso,
				'ChargeCategory'     => 'Usage',
				'ChargeDescription'  => self::asString($item['description'] ?? 'Usage charge'),
				'PricingQuantity'    => $pricing,
				'ConsumedQuantity'   => round($measuredRaw / $divisor, 6),
				'ConsumedUnit'       => $code === 'transfer_overage' ? 'TB' : $consumedUnit,
				'BilledCost'         => self::formatDecimalMajor($minor, $currency),
				'ListCost'           => self::formatDecimalMajor($minor, $currency),
				'ResourceId'         => $contractCd,
				'ServiceCategory'    => $serviceCategory,
				'ServiceName'        => 'Cacti Metered Billing',
				'x_StatementCode'    => $stmtCode,
				'x_BilledCostMinor'  => $minor,
				'x_ProofSha256'      => $proof,
			];
		}

		return $records;
	}

	/**
	 * Return ISO 4217 minor-unit decimal places for a currency code (0, 2, or 3).
	 *
	 * @param string $currency Uppercase 3-letter ISO 4217 code.
	 * @return int Decimal exponent (0, 2, or 3).
	 */
	public static function currencyDecimals(string $currency): int {
		$code = strtoupper(trim($currency));

		if (in_array($code, ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'], true)) {
			return 0;
		}

		if (in_array($code, ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'], true)) {
			return 3;
		}

		return 2;
	}

	/**
	 * Format integer minor units as an exact decimal string using the currency's ISO 4217
	 * minor-unit exponent without floating-point arithmetic or PHP_INT_MIN abs() overflow.
	 *
	 * @param int $minor Minor-unit integer amount.
	 * @param string $currency ISO 4217 currency code (default USD, 2 decimals).
	 * @return string Exact decimal string (for example, 12345 USD -> "123.45", 500 JPY -> "500").
	 */
	public static function formatDecimalMajor(int $minor, string $currency = 'USD'): string {
		$decimals = self::currencyDecimals($currency);

		if ($decimals === 0) {
			return (string) $minor;
		}

		$scale = $decimals === 3 ? 1000 : 100;
		$sign  = $minor < 0 ? '-' : '';
		$whole = abs(intdiv($minor, $scale));
		$frac  = abs($minor % $scale);

		return sprintf('%s%d.%0' . $decimals . 'd', $sign, $whole, $frac);
	}

	/**
	 * Decode a statement's snapshot_json safely.
	 *
	 * @param array<string, mixed> $statement Statement row.
	 * @return array<string, mixed>
	 */
	private static function decodeSnapshot(array $statement): array {
		$json = self::asString($statement['snapshot_json'] ?? '');
		$data = json_decode($json, true);

		return is_array($data) ? $data : [];
	}

	/**
	 * Filter raw list items down to associative arrays.
	 *
	 * @param array<mixed> $items Raw list.
	 * @return list<array<string, mixed>>
	 */
	private static function filterArrayItems(array $items): array {
		$out = [];

		foreach ($items as $item) {
			if (!is_array($item)) {
				continue;
			}

			$norm = [];

			foreach ($item as $k => $v) {
				$norm[(string) $k] = $v;
			}

			$out[] = $norm;
		}

		return $out;
	}

	/**
	 * Coerce mixed value to integer.
	 *
	 * @param mixed $value Raw value.
	 * @return int
	 */
	private static function asInt(mixed $value): int {
		return is_numeric($value) ? (int) $value : 0;
	}

	/**
	 * Coerce mixed value to string.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function asString(mixed $value): string {
		return is_scalar($value) ? (string) $value : '';
	}
}
