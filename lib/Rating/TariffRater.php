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

namespace Somethingwithproof\Billing\Rating;

use Somethingwithproof\Billing\Ledger\BillingException;

/**
 * Pure integer minor-unit (cents / micro-dollars) tariff rater with zero
 * floating-point currency rounding drift. Supports pro-rata base fees,
 * flat/stepped/volume burstable overage tiers, and TB data-transfer caps.
 */
final class TariffRater {
	/**
	 * Decimal bytes per terabyte (1e12 bytes) for transfer cap overage rating.
	 */
	public const BYTES_PER_TB = 1000000000000;

	/**
	 * Rate a contract period purely in integer minor currency units.
	 *
	 * @param array<string, mixed> $contract Contract configuration row.
	 * @param PercentileResult $percentileResult Evaluated Nth-percentile result.
	 * @param int $periodStart Billing period start Unix timestamp.
	 * @param int $periodEnd Billing period end Unix timestamp.
	 * @return array{
	 *   currency: string,
	 *   base_amount_minor: int,
	 *   overage_amount_minor: int,
	 *   transfer_amount_minor: int,
	 *   total_amount_minor: int,
	 *   overage_units: int,
	 *   excess_transfer_bytes: int,
	 *   prorata_active_seconds: int,
	 *   prorata_period_seconds: int,
	 *   line_items: list<array<string, mixed>>
	 * }
	 */
	public function rate(
		array $contract,
		PercentileResult $percentileResult,
		int $periodStart,
		int $periodEnd,
	): array {
		if ($periodEnd <= $periodStart) {
			throw new BillingException('Billing period_end must be strictly greater than period_start.');
		}

		$currency       = is_string($contract['currency'] ?? null) ? strtoupper(trim($contract['currency'])) : 'USD';
		$tariffModel    = is_string($contract['tariff_model'] ?? null) ? strtolower(trim($contract['tariff_model'])) : 'flat';
		$commitUnits    = is_numeric($contract['commit_units'] ?? null) ? max(0, (int) $contract['commit_units']) : 0;
		$unitDivisor    = is_numeric($contract['unit_divisor'] ?? null) ? max(1, (int) $contract['unit_divisor']) : 1000000;
		$baseFeeMinor   = is_numeric($contract['base_fee_minor'] ?? null) ? (int) $contract['base_fee_minor'] : 0;
		$overageRate    = is_numeric($contract['overage_rate_minor'] ?? null) ? (int) $contract['overage_rate_minor'] : 0;
		$tbCapBytes     = is_numeric($contract['tb_cap_bytes'] ?? null) ? max(0, (int) $contract['tb_cap_bytes']) : 0;
		$tbOverageRate  = is_numeric($contract['tb_overage_rate_minor'] ?? null) ? (int) $contract['tb_overage_rate_minor'] : 0;
		$contractStart  = is_numeric($contract['starts_at'] ?? null) ? (int) $contract['starts_at'] : 0;
		$contractEnd    = is_numeric($contract['ends_at'] ?? null) ? (int) $contract['ends_at'] : 0;
		$tiersRaw       = is_string($contract['tiers_json'] ?? null) ? $contract['tiers_json'] : '[]';
		$tiers          = TariffTier::parseList($tiersRaw);

		// Pro-rata fixed commit/base fee using exact integer half-up arithmetic.
		$periodSeconds = $periodEnd - $periodStart;
		$effStart      = $contractStart > 0 ? max($periodStart, $contractStart) : $periodStart;
		$effEnd        = $contractEnd > 0 ? min($periodEnd, $contractEnd) : $periodEnd;
		$activeSeconds = max(0, $effEnd - $effStart);
		$baseMinor     = self::scaleMinorUnits($baseFeeMinor, $activeSeconds, $periodSeconds);

		// Burstable overage above commit.
		$overageUnits        = max(0, $percentileResult->billableValue - $commitUnits);
		$overageMinor        = 0;
		$effectiveOverageRate = $overageRate;
		$tierBreakdown       = [];

		if ($overageUnits > 0) {
			if ($tariffModel === 'stepped') {
				$stepped       = self::rateSteppedDetailed($overageUnits, $unitDivisor, $tiers, $overageRate);
				$overageMinor  = $stepped['amount_minor'];
				$tierBreakdown = $stepped['tiers'];

				if (count($tierBreakdown) === 1) {
					$effectiveOverageRate = $tierBreakdown[0]['unit_rate_minor'];
				}
			} elseif ($tariffModel === 'volume') {
				$volume               = self::rateVolumeDetailed($overageUnits, $unitDivisor, $tiers, $overageRate);
				$overageMinor         = $volume['amount_minor'];
				$effectiveOverageRate = $volume['unit_rate_minor'];
			} else {
				$overageMinor = self::scaleMinorUnits($overageRate, $overageUnits, $unitDivisor);
			}
		}

		// Optional TB data-transfer cap overage.
		$excessTransferBytes = 0;
		$transferMinor       = 0;

		if ($tbCapBytes > 0 && $percentileResult->totalTransferBytes > $tbCapBytes && $tbOverageRate > 0) {
			$excessTransferBytes = $percentileResult->totalTransferBytes - $tbCapBytes;
			$transferMinor       = self::scaleMinorUnits($tbOverageRate, $excessTransferBytes, self::BYTES_PER_TB);
		}

		$lineItems = [];

		if ($baseMinor > 0 || $baseFeeMinor > 0) {
			$lineItems[] = [
				'code'            => 'commit_base',
				'description'     => $activeSeconds < $periodSeconds ? 'Pro-rata commit fee' : 'Monthly commit fee',
				'quantity_units'  => $commitUnits,
				'unit_divisor'    => $unitDivisor,
				'unit_rate_minor' => $baseFeeMinor,
				'amount_minor'    => $baseMinor,
			];
		}

		if ($overageUnits > 0) {
			$overageItem = [
				'code'            => 'burst_overage',
				'description'     => sprintf('Burstable overage (%s tariff)', $tariffModel),
				'quantity_units'  => $overageUnits,
				'unit_divisor'    => $unitDivisor,
				'unit_rate_minor' => $effectiveOverageRate,
				'amount_minor'    => $overageMinor,
			];

			if ($tierBreakdown !== []) {
				$overageItem['tier_breakdown'] = $tierBreakdown;
			}

			$lineItems[] = $overageItem;
		}

		if ($excessTransferBytes > 0) {
			$lineItems[] = [
				'code'            => 'transfer_overage',
				'description'     => 'Data transfer cap overage (TB)',
				'quantity_units'  => $excessTransferBytes,
				'unit_divisor'    => self::BYTES_PER_TB,
				'unit_rate_minor' => $tbOverageRate,
				'amount_minor'    => $transferMinor,
			];
		}

		$totalMinor = self::checkedAdd(self::checkedAdd($baseMinor, $overageMinor), $transferMinor);

		return [
			'currency'               => $currency,
			'base_amount_minor'      => $baseMinor,
			'overage_amount_minor'   => $overageMinor,
			'transfer_amount_minor'  => $transferMinor,
			'total_amount_minor'     => $totalMinor,
			'overage_units'          => $overageUnits,
			'excess_transfer_bytes'  => $excessTransferBytes,
			'prorata_active_seconds' => $activeSeconds,
			'prorata_period_seconds' => $periodSeconds,
			'line_items'             => $lineItems,
		];
	}

	/**
	 * Overflow-safe exact integer calculation of round_half_up((rateMinor * quantity) / divisor).
	 *
	 * @param int $rateMinor Integer minor-unit rate.
	 * @param int $quantity Non-negative integer quantity.
	 * @param int $divisor Positive integer divisor.
	 * @return int Exact integer minor-unit amount.
	 */
	public static function scaleMinorUnits(int $rateMinor, int $quantity, int $divisor): int {
		if ($divisor <= 0) {
			throw new BillingException('Divisor must be positive.');
		}

		if ($rateMinor === 0 || $quantity <= 0) {
			return 0;
		}

		if ($rateMinor === PHP_INT_MIN) {
			throw new BillingException('Minor-unit rate out of supported integer range.');
		}

		$sign      = $rateMinor < 0 ? -1 : 1;
		$absRate   = abs($rateMinor);
		$whole     = intdiv($quantity, $divisor);
		$remainder = $quantity % $divisor;

		if ($whole > 0 && $absRate > intdiv(PHP_INT_MAX, $whole)) {
			throw new BillingException('Scaled minor-unit amount exceeds supported 64-bit integer range.');
		}

		$wholePart = $whole * $absRate;
		$frac      = 0;

		if ($remainder > 0) {
			if ($absRate <= intdiv(PHP_INT_MAX - $divisor, $remainder)) {
				$frac = intdiv($remainder * $absRate + intdiv($divisor, 2), $divisor);
			} else {
				// Exact binary long-division of (remainder * absRate + floor(divisor/2)) / divisor without overflow.
				$frac = self::mulDivHalfUp($remainder, $absRate, $divisor);
			}
		}

		if ($frac > PHP_INT_MAX - $wholePart) {
			throw new BillingException('Scaled minor-unit amount exceeds supported 64-bit integer range.');
		}

		return $sign * ($wholePart + $frac);
	}

	/**
	 * Exact overflow-safe integer computation of floor((a * b + floor(d / 2)) / d) for positive a, b, d
	 * using base-2^30 decomposition and exact integer division (zero float drift, works when gcd(a, d) = 1).
	 *
	 * @param int $a First positive integer factor.
	 * @param int $b Second positive integer factor.
	 * @param int $d Positive integer divisor.
	 * @return int Exact rounded quotient.
	 */
	private static function mulDivHalfUp(int $a, int $b, int $d): int {
		$g = self::gcd($a, $d);
		$a = intdiv($a, $g);
		$d = intdiv($d, $g);

		$g2 = self::gcd($b, $d);
		$b  = intdiv($b, $g2);
		$d  = intdiv($d, $g2);

		if ($a <= intdiv(PHP_INT_MAX - $d, $b)) {
			return intdiv($a * $b + intdiv($d, 2), $d);
		}

		// Accumulate (a * b) via Egyptian binary doubling modulo d: tracks exact (quotient, remainder).
		$qTotal = 0;
		$rTotal = intdiv($d, 2);
		$curQ   = intdiv($b, $d);
		$curR   = $b % $d;
		$mult   = $a;

		while ($mult > 0) {
			if (($mult & 1) === 1) {
				if ($curQ > PHP_INT_MAX - $qTotal) {
					throw new BillingException('Scaled minor-unit amount exceeds supported 64-bit integer range.');
				}

				$qTotal += $curQ;
				$rSum    = $rTotal + $curR;

				if ($rSum >= $d || $rSum < 0) {
					// Handle unsigned wrap or >= d safely.
					$carry   = 1;
					$rTotal  = ($rTotal - $d) + $curR;

					if ($qTotal > PHP_INT_MAX - $carry) {
						throw new BillingException('Scaled minor-unit amount exceeds supported 64-bit integer range.');
					}

					$qTotal += $carry;
				} else {
					$rTotal = $rSum;
				}
			}

			$mult >>= 1;

			if ($mult > 0) {
				if ($curQ > intdiv(PHP_INT_MAX, 2)) {
					throw new BillingException('Scaled minor-unit amount exceeds supported 64-bit integer range.');
				}

				$curQ *= 2;

				if ($curR >= $d - $curR) {
					$curR  = ($curR - $d) + $curR;
					$curQ += 1;
				} else {
					$curR *= 2;
				}
			}
		}

		return $qTotal;
	}

	/**
	 * Rate graduated stepped tiers and return total plus per-tier breakdown.
	 *
	 * @param int $overageUnits Total overage raw units.
	 * @param int $unitDivisor Raw units per billing unit.
	 * @param list<TariffTier> $tiers Sorted tier brackets.
	 * @param int $fallbackRate Fallback minor-unit rate when no tiers are configured.
	 * @return array{amount_minor: int, tiers: list<array{quantity_units: int, unit_rate_minor: int, amount_minor: int}>}
	 */
	private static function rateSteppedDetailed(int $overageUnits, int $unitDivisor, array $tiers, int $fallbackRate): array {
		if ($tiers === []) {
			$amt = self::scaleMinorUnits($fallbackRate, $overageUnits, $unitDivisor);

			return [
				'amount_minor' => $amt,
				'tiers'        => [['quantity_units' => $overageUnits, 'unit_rate_minor' => $fallbackRate, 'amount_minor' => $amt]],
			];
		}

		$totalMinor = 0;
		$prevBound  = 0;
		$breakdown  = [];
		$lastIdx    = count($tiers) - 1;

		foreach ($tiers as $idx => $tier) {
			if ($overageUnits <= $prevBound) {
				break;
			}

			// Extend the final tier to cover all remaining usage so its charge is rounded only once.
			$upper      = ($idx === $lastIdx || $tier->upToUnits === null) ? $overageUnits : $tier->upToUnits;
			$sliceUnits = min($overageUnits, $upper) - $prevBound;

			if ($sliceUnits > 0) {
				$sliceAmt    = self::scaleMinorUnits($tier->rateMinor, $sliceUnits, $unitDivisor);
				$totalMinor  = self::checkedAdd($totalMinor, $sliceAmt);
				$prevBound   = min($overageUnits, $upper);
				$breakdown[] = [
					'quantity_units'  => $sliceUnits,
					'unit_rate_minor' => $tier->rateMinor,
					'amount_minor'    => $sliceAmt,
				];
			}
		}

		return ['amount_minor' => $totalMinor, 'tiers' => $breakdown];
	}

	/**
	 * Overflow-checked signed 64-bit integer addition for minor-unit invoice totals.
	 *
	 * @param int $a First addend.
	 * @param int $b Second addend.
	 * @return int Exact integer sum.
	 */
	private static function checkedAdd(int $a, int $b): int {
		if (($b > 0 && $a > PHP_INT_MAX - $b) || ($b < 0 && $a < PHP_INT_MIN - $b)) {
			throw new BillingException('Invoice minor-unit total exceeds supported 64-bit integer range.');
		}

		return $a + $b;
	}

	/**
	 * Rate volume (all-units) tiers and return both the billed minor amount and selected tier rate.
	 *
	 * @param int $overageUnits Total overage raw units.
	 * @param int $unitDivisor Raw units per billing unit.
	 * @param list<TariffTier> $tiers Sorted tier brackets.
	 * @param int $fallbackRate Fallback minor-unit rate when no tiers are configured.
	 * @return array{amount_minor: int, unit_rate_minor: int}
	 */
	private static function rateVolumeDetailed(int $overageUnits, int $unitDivisor, array $tiers, int $fallbackRate): array {
		if ($tiers === []) {
			return [
				'amount_minor'    => self::scaleMinorUnits($fallbackRate, $overageUnits, $unitDivisor),
				'unit_rate_minor' => $fallbackRate,
			];
		}

		$selectedRate = $tiers[count($tiers) - 1]->rateMinor;

		foreach ($tiers as $tier) {
			if ($tier->upToUnits === null || $overageUnits <= $tier->upToUnits) {
				$selectedRate = $tier->rateMinor;

				break;
			}
		}

		return [
			'amount_minor'    => self::scaleMinorUnits($selectedRate, $overageUnits, $unitDivisor),
			'unit_rate_minor' => $selectedRate,
		];
	}

	/**
	 * Compute Euclidean greatest common divisor of two positive integers.
	 *
	 * @param int $a First integer.
	 * @param int $b Second integer.
	 * @return int
	 */
	private static function gcd(int $a, int $b): int {
		while ($b !== 0) {
			$t = $a % $b;
			$a = $b;
			$b = $t;
		}

		return max(1, $a);
	}
}
