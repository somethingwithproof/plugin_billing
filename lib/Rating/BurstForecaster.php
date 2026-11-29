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
 * Mid-cycle burst budget forecaster projecting 95th-percentile overage risk by
 * tracking consumed vs. remaining allowable peak slots (for example, 432
 * 5-minute intervals = 36 hours in a 30-day billing cycle at 95th percentile).
 */
final class BurstForecaster {
	/**
	 * Construct a BurstForecaster with configurable alert thresholds.
	 *
	 * @param PercentileCalculator $calculator Percentile engine.
	 * @param TariffRater $rater Minor-unit tariff rater.
	 * @param int $warningPct Burst budget consumption percentage triggering warning severity.
	 * @param int $criticalPct Burst budget consumption percentage triggering critical severity.
	 */
	public function __construct(
		private readonly PercentileCalculator $calculator = new PercentileCalculator(),
		private readonly TariffRater $rater = new TariffRater(),
		private readonly int $warningPct = 70,
		private readonly int $criticalPct = 90,
	) {
	}

	/**
	 * Build a per-circuit active window map from BillingRepository circuit rows.
	 *
	 * @param list<array<string, mixed>> $circuits Circuit rows from listCircuitsForContract().
	 * @return array<int, array{active_from: int, active_until: int}>
	 */
	public static function buildCircuitWindows(array $circuits): array {
		$windows = [];

		foreach ($circuits as $circuit) {
			if (!is_numeric($circuit['id'] ?? null)) {
				continue;
			}

			$cid           = (int) $circuit['id'];
			$windows[$cid] = [
				'active_from'  => is_numeric($circuit['active_from'] ?? null) ? (int) $circuit['active_from'] : 0,
				'active_until' => is_numeric($circuit['active_until'] ?? null) ? (int) $circuit['active_until'] : 0,
			];
		}

		return $windows;
	}

	/**
	 * Produce a mid-cycle burst budget and overage projection for a contract.
	 *
	 * @param array<string, mixed> $contract Contract row.
	 * @param array<int, list<array{bucket_ts: int, in_bps: int, out_bps: int, resource_units?: int, quality_flag?: string}>> $circuitSamples Samples grouped by circuit ID.
	 * @param int $periodStart Billing cycle start Unix timestamp.
	 * @param int $periodEnd Billing cycle end Unix timestamp.
	 * @param int $asOfTs Evaluation timestamp within the cycle.
	 * @param list<array{start: int, end: int}> $maintWindows Optional Cacti maintenance windows.
	 * @param int $stepSeconds Bucket width in seconds (default 300).
	 * @param array<int, array{active_from?: int, active_until?: int}> $circuitWindows Optional per-circuit active windows.
	 * @return array{
	 *   contract_code: string,
	 *   currency: string,
	 *   commit_units: int,
	 *   total_period_slots: int,
	 *   burst_budget_slots: int,
	 *   burst_budget_minutes: int,
	 *   consumed_burst_slots: int,
	 *   remaining_burst_slots: int,
	 *   remaining_burst_minutes: int,
	 *   budget_consumed_pct: float,
	 *   over_commit: bool,
	 *   current_percentile_units: int,
	 *   projected_overage_minor: int,
	 *   severity: string
	 * }
	 */
	public function forecast(
		array $contract,
		array $circuitSamples,
		int $periodStart,
		int $periodEnd,
		int $asOfTs,
		array $maintWindows = [],
		int $stepSeconds = PercentileCalculator::STEP_SECONDS,
		array $circuitWindows = [],
	): array {
		if ($stepSeconds <= 0) {
			throw new BillingException('Bucket step seconds must be positive.');
		}

		if ($periodEnd <= $periodStart) {
			throw new BillingException('Billing period_end must be strictly greater than period_start.');
		}

		$percentile    = is_numeric($contract['percentile'] ?? null) ? (float) $contract['percentile'] : 95.0;
		$dropRounding  = is_string($contract['drop_rounding'] ?? null) ? $contract['drop_rounding'] : 'floor';
		$gapPolicy     = is_string($contract['gap_policy'] ?? null) ? $contract['gap_policy'] : 'exclude';
		$directionMode = is_string($contract['direction_mode'] ?? null) ? $contract['direction_mode'] : 'max_in_out';
		$metricType    = is_string($contract['metric_type'] ?? null) ? $contract['metric_type'] : 'bandwidth';
		$commitUnits   = is_numeric($contract['commit_units'] ?? null) ? max(0, (int) $contract['commit_units']) : 0;
		$currency      = is_string($contract['currency'] ?? null) ? strtoupper($contract['currency']) : 'USD';
		$contractCode  = is_string($contract['contract_code'] ?? null) ? $contract['contract_code'] : '';
		$contractStart = is_numeric($contract['starts_at'] ?? null) ? (int) $contract['starts_at'] : 0;
		$contractEnd   = is_numeric($contract['ends_at'] ?? null) ? (int) $contract['ends_at'] : 0;

		$effStart = $contractStart > 0 ? max($periodStart, $contractStart) : $periodStart;
		$effEnd   = $contractEnd > 0 ? min($periodEnd, $contractEnd) : $periodEnd;

		// Filter samples strictly to observations before $asOfTs within both contract and circuit active windows.
		$observedEnd     = min($effEnd, max($effStart, $asOfTs));
		$observedSamples = [];
		$aggregated      = [];

		foreach ($circuitSamples as $circuitId => $samples) {
			$cWin   = $circuitWindows[$circuitId] ?? [];
			$cStart = isset($cWin['active_from']) && $cWin['active_from'] > 0 ? max($effStart, $cWin['active_from']) : $effStart;
			$cEnd   = isset($cWin['active_until']) && $cWin['active_until'] > 0 ? min($observedEnd, $cWin['active_until']) : $observedEnd;
			$filtered = [];

			foreach ($samples as $sample) {
				$rawTs = $sample['bucket_ts'];
				$ts    = ($rawTs % $stepSeconds === 0) ? $rawTs : intdiv($rawTs, $stepSeconds) * $stepSeconds;

				if ($ts < $cStart || $ts >= $cEnd) {
					continue;
				}

				$filtered[] = $sample;

				if (($sample['quality_flag'] ?? 'ok') === 'maint' || self::inMaintenance($ts, $maintWindows)) {
					continue;
				}

				if (!isset($aggregated[$ts])) {
					$aggregated[$ts] = ['in' => 0, 'out' => 0, 'res' => 0];
				}

				$aggregated[$ts]['in']  += max(0, $sample['in_bps']);
				$aggregated[$ts]['out'] += max(0, $sample['out_bps']);
				$aggregated[$ts]['res'] += max(0, $sample['resource_units'] ?? 0);
			}

			$observedSamples[$circuitId] = $filtered;
		}

		// Honor the contract gap policy on elapsed slots [effStart, observedEnd), while projecting
		// only future unobserved slots [observedEnd, effEnd) as idle (0) so completed periods match
		// StatementService::rateDryRun() exactly.
		$projectedSamples = $observedSamples;
		/** @var array<int, array{active_from: int, active_until: int}> $projectedWindows */
		$projectedWindows = [];

		foreach ($circuitWindows as $cid => $win) {
			$projectedWindows[$cid] = [
				'active_from'  => $win['active_from'] ?? 0,
				'active_until' => $win['active_until'] ?? 0,
			];
		}

		if ($observedEnd < $effEnd && $gapPolicy !== 'zero_fill') {
			$futureGridStart = ($observedEnd % $stepSeconds === 0)
				? $observedEnd
				: (intdiv($observedEnd, $stepSeconds) + 1) * $stepSeconds;
			$futureZeros     = [];

			for ($ts = $futureGridStart; $ts < $effEnd; $ts += $stepSeconds) {
				if (self::inMaintenance($ts, $maintWindows)) {
					continue;
				}

				$futureZeros[] = ['bucket_ts' => $ts, 'in_bps' => 0, 'out_bps' => 0, 'resource_units' => 0, 'quality_flag' => 'ok'];
			}

			if ($gapPolicy === 'carry_forward') {
				// Stop carrying elapsed member usage across unobserved future slots.
				foreach (array_keys($observedSamples) as $cid) {
					$existingWin            = $projectedWindows[$cid] ?? [];
					$existingUntil          = $existingWin['active_until'] ?? 0;
					$projectedWindows[$cid] = [
						'active_from'  => $existingWin['active_from'] ?? 0,
						'active_until' => $existingUntil > 0 ? min($existingUntil, $observedEnd) : $observedEnd,
					];
				}
			}

			if ($futureZeros !== []) {
				$syntheticCid                    = ($projectedSamples !== [] ? max(array_keys($projectedSamples)) : 0) + 1;
				$projectedSamples[$syntheticCid] = $futureZeros;
				$projectedWindows[$syntheticCid] = [
					'active_from'  => $futureGridStart,
					'active_until' => $effEnd,
				];
			}
		}

		$currentResult = $this->calculator->compute(
			$projectedSamples,
			$periodStart,
			$periodEnd,
			$percentile,
			$directionMode,
			$dropRounding,
			$gapPolicy,
			$maintWindows,
			$projectedWindows,
			$contractStart,
			$contractEnd,
			$metricType,
			$stepSeconds
		);

		$totalPeriodSlots = $currentResult->effectiveSamples;
		$burstBudgetSlots = $currentResult->droppedCount;

		if ($metricType === 'bandwidth' && $directionMode === 'separate_in_out') {
			$consumedIn  = 0;
			$consumedOut = 0;

			foreach ($aggregated as $bucket) {
				if ($bucket['in'] > $commitUnits) {
					$consumedIn++;
				}

				if ($bucket['out'] > $commitUnits) {
					$consumedOut++;
				}
			}

			$consumedBurstSlots = max($consumedIn, $consumedOut);
		} else {
			$consumedBurstSlots = 0;

			foreach ($aggregated as $bucket) {
				$val = $metricType === 'bandwidth'
					? match ($directionMode) {
						'sum_in_out' => $bucket['in'] + $bucket['out'],
						'in_only'    => $bucket['in'],
						'out_only'   => $bucket['out'],
						default      => max($bucket['in'], $bucket['out']),
					}
					: $bucket['res'];

				if ($val > $commitUnits) {
					$consumedBurstSlots++;
				}
			}
		}

		$remainingSlots = max(0, $burstBudgetSlots - $consumedBurstSlots);
		$consumedPct    = $burstBudgetSlots > 0
			? round(($consumedBurstSlots / $burstBudgetSlots) * 100.0, 2)
			: ($consumedBurstSlots > 0 ? 100.0 : 0.0);

		$rating      = $this->rater->rate($contract, $currentResult, $periodStart, $periodEnd);
		$overCommit  = $consumedBurstSlots > $burstBudgetSlots || $currentResult->billableValue > $commitUnits;
		$slotMinutes = intdiv($stepSeconds, 60);

		$severity = 'ok';

		if ($overCommit) {
			$severity = 'breached';
		} elseif ($consumedPct >= (float) $this->criticalPct) {
			$severity = 'critical';
		} elseif ($consumedPct >= (float) $this->warningPct) {
			$severity = 'warning';
		}

		return [
			'contract_code'            => $contractCode,
			'currency'                 => $currency,
			'commit_units'             => $commitUnits,
			'total_period_slots'       => $totalPeriodSlots,
			'burst_budget_slots'       => $burstBudgetSlots,
			'burst_budget_minutes'     => $burstBudgetSlots * $slotMinutes,
			'consumed_burst_slots'     => $consumedBurstSlots,
			'remaining_burst_slots'    => $remainingSlots,
			'remaining_burst_minutes'  => $remainingSlots * $slotMinutes,
			'budget_consumed_pct'      => $consumedPct,
			'over_commit'              => $overCommit,
			'current_percentile_units' => $currentResult->billableValue,
			'projected_overage_minor'  => $rating['overage_amount_minor'],
			'severity'                 => $severity,
		];
	}

	/**
	 * Test whether a bucket timestamp falls within any maintenance exclusion window [start, end).
	 *
	 * @param int $ts Aligned bucket Unix timestamp.
	 * @param list<array{start: int, end: int}> $maintWindows Maintenance exclusion windows.
	 * @return bool
	 */
	private static function inMaintenance(int $ts, array $maintWindows): bool {
		foreach ($maintWindows as $window) {
			if ($window['end'] > $window['start'] && $ts >= $window['start'] && $ts < $window['end']) {
				return true;
			}
		}

		return false;
	}
}
