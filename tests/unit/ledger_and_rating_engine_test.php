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

use Somethingwithproof\Billing\Db\PdoDbAdapter;
use Somethingwithproof\Billing\Ledger\BillingException;
use Somethingwithproof\Billing\Ledger\BillingRepository;
use Somethingwithproof\Billing\Ledger\SampleIngestor;
use Somethingwithproof\Billing\Rating\BurstForecaster;
use Somethingwithproof\Billing\Rating\PercentileCalculator;
use Somethingwithproof\Billing\Rating\TariffRater;
use Somethingwithproof\Billing\Rating\TariffTier;

it('interface rrd requires complete native samples and keeps the first measurement', function () {
		$repo = new BillingRepository(PdoDbAdapter::createSqliteMemory());
		$account = $repo->upsertAccount(['account_code' => 'R', 'name' => 'Test']);
		$contract = $repo->upsertContract(['account_id' => $account, 'contract_code' => 'C']);
		$id = $repo->addCircuit(['contract_id' => $contract, 'label' => 'WAN']);
		$ingest = new SampleIngestor($repo);
		$rates = array_fill_keys(range(600, 1200, 60), 120);
		$rrd = ['data_source_names' => ['traffic_out', 'traffic_in'], 'values' => [$rates, array_map(static fn () => 15, $rates)]];
		$rrd['values'][1][1020] = 'U';
		$ingest->ingestInterfaceHistory($id, 0, 60, 600, 1200, $rrd);
		$rrd['values'][1][720] = 2000;
		$ingest->ingestInterfaceHistory($id, 0, 60, 600, 1200, $rrd);
		$coarse = [1200 => 10, 1800 => 10];
		$ingest->ingestInterfaceHistory($id, 0, 300, 900, 1200, ['data_source_names' => $rrd['data_source_names'], 'values' => [$coarse, $coarse]]);
		$rows = $repo->fetchSamplesByCircuit([$id], 600, 1200)[$id];
		expect($rows)->toHaveCount(1);
		expect($rows[0]['bucket_ts'])->toBe(600);
		expect($rows[0]['in_bps'])->toBe(120);
		expect($rows[0]['out_bps'])->toBe(960);
	});

it('interface history recovers the longest available native window', function () {
		$start = 86400;
		$end = $start + 86400;
		$nativeStart = $end - 36000;
		$requests = [];
		$fetch = static function (int $from) use ($nativeStart, $end, &$requests): array {
			$requests[] = $from;
			$resolution = $from >= $nativeStart ? 60 : 300;
			$rates = array_fill_keys(range($from, $end, $resolution), 12);
			return ['data_source_names' => ['traffic_in', 'traffic_out'], 'values' => [$rates, $rates]];
		};
		$rrd = SampleIngestor::fetchNativeInterfaceHistory($start, $end, 60, $fetch);
		expect(array_key_first($rrd['values'][0]))->toBe($nativeStart);
		expect(count($requests))->toBeLessThanOrEqual(10);
		$requests = [];
		expect(SampleIngestor::fetchNativeInterfaceHistory($nativeStart, $end, 60, $fetch))->toBe($rrd);
		expect($requests)->toBe([$nativeStart]);
		expect(SampleIngestor::fetchNativeInterfaceHistory($start, $nativeStart, 60, $fetch))->toBe([]);
	});

it('sample ingestor64 bit wrap spike cap and append only immutability', function () {
		$repo     = new BillingRepository(PdoDbAdapter::createSqliteMemory());
		$ingestor = new SampleIngestor($repo, 1.5);

		$acctId     = $repo->upsertAccount(['account_code' => 'ACME-01', 'name' => 'Acme Transit']);
		$contractId = $repo->upsertContract(['account_id' => $acctId, 'contract_code' => 'CTR-01', 'name' => '10G Transit']);
		$circuitId  = $repo->addCircuit(['contract_id' => $contractId, 'local_data_id' => 101, 'label' => 'et-0/0/1', 'port_speed_bps' => 10000000000]);

		// Exact unsigned 64-bit counter wraparound: prev = 2^64 - 375000000, curr = 375000000 -> delta = 750,000,000 octets in 300s = 20,000,000 bps (20 Mbps).
		$wrap = SampleIngestor::computeCounterRate('18446744073334551616', '375000000', 300, 10000000000, 1.5, true);
		expect($wrap['wrapped'])->toBeTrue();
		expect($wrap['clamped'])->toBeFalse();
		expect($wrap['deltaOctets'])->toBe(750000000);
		expect($wrap['bps'])->toBe(20000000);

		// 32-bit wraparound: prev = 2^32 - 300, curr = 700 -> delta = 1000 octets in 10s = 800 bps.
		$wrap32 = SampleIngestor::computeCounterRate(4294966996, 700, 10, 0, 1.5, false);
		expect($wrap32['wrapped'])->toBeTrue();
		expect($wrap32['bps'])->toBe(800);

		// Spike sanity cap: 1G port with 1.5x multiplier caps a 5G spike to 1.5G.
		$clamped = SampleIngestor::computeCounterRate(0, 187500000000, 300, 1000000000, 1.5, true);
		expect($clamped['clamped'])->toBeTrue();
		expect($clamped['bps'])->toBe(1500000000);

		// Append-only ledger immutability: second write to same (circuit, 300s bucket) must NOT overwrite.
		$first = $ingestor->ingestCounterDelta($circuitId, 1735689645, '18446744073334551616', '375000000', 0, 375000000, 300, 10000000000);
		expect($first['inserted'])->toBeTrue();
		expect($first['bucketTs'])->toBe(1735689600);
		expect($first['delta']->qualityFlag)->toBe('wrap');

		$duplicate = $ingestor->ingestCounterDelta($circuitId, 1735689710, 0, 99999999999, 0, 99999999999, 300, 10000000000);
		expect($duplicate['inserted'])->toBeFalse();

		$samples = $repo->fetchSamplesByCircuit([$circuitId], 1735689600, 1735690200);
		expect($samples[$circuitId])->toHaveCount(1);
		expect($samples[$circuitId][0]['in_bps'])->toBe(20000000);

		// Generic metered resources (power watts -> kWh micro-units, storage TiB-hours, GPU-hours).
		$wattsMicro = SampleIngestor::toResourceMicroUnits(1200.0, 'watts', 300); // 1.2 kW * (300/3600) h = 0.1 kWh = 100,000 micro-kWh
		expect($wattsMicro)->toBe(100000);
		expect(SampleIngestor::toResourceMicroUnits(2.5, 'tib_hours'))->toBe(2500000);
		expect(SampleIngestor::toResourceMicroUnits(8.0, 'gpu_hours'))->toBe(8000000);

		$direct = $ingestor->ingestDirectSample($circuitId, 1735689900, 0, 0, $wattsMicro, 'ok');
		expect($direct['inserted'])->toBeTrue();
		$latest = $repo->latestSampleBefore($circuitId, 1735690200);
		expect($latest)->not->toBeNull();
		expect((int) $latest['resource_units'])->toBe(100000);
	});

it('multi circuit lag aggregate95th is not sum of per port95ths', function () {
		$calc  = new PercentileCalculator();
		$start = 1735689600;
		$end   = $start + (100 * 300);

		// Two 10G LAG member ports whose peaks occur at DIFFERENT 5-minute buckets.
		// Port A peaks at 900 Mbps on buckets 0..9 (10 buckets), 100 Mbps otherwise -> per-port 95th = 900 Mbps.
		// Port B peaks at 900 Mbps on buckets 10..19 (10 buckets), 100 Mbps otherwise -> per-port 95th = 900 Mbps.
		// Sum of per-port 95ths = 1,800 Mbps.
		// True timestamp-aligned LAG aggregate: every bucket 0..19 has 900 + 100 = 1,000 Mbps, all others 200 Mbps -> aggregate 95th = 1,000 Mbps!
		$portA = [];
		$portB = [];

		for ($i = 0; $i < 100; $i++) {
			$ts      = $start + ($i * 300);
			$portA[] = ['bucket_ts' => $ts, 'in_bps' => $i < 10 ? 900_000_000 : 100_000_000, 'out_bps' => 50_000_000];
			$portB[] = ['bucket_ts' => $ts, 'in_bps' => ($i >= 10 && $i < 20) ? 900_000_000 : 100_000_000, 'out_bps' => 50_000_000];
		}

		$pA   = $calc->compute([1 => $portA], $start, $end, 95.0);
		$pB   = $calc->compute([2 => $portB], $start, $end, 95.0);
		$agg  = $calc->compute([1 => $portA, 2 => $portB], $start, $end, 95.0);
		$sort = $calc->computeWithFullSort([1 => $portA, 2 => $portB], $start, $end, 95.0);

		expect($pA->billableValue)->toBe(900_000_000);
		expect($pB->billableValue)->toBe(900_000_000);
		expect($agg->billableValue)->toBe(1_000_000_000);
		expect($agg->billableValue)->not->toBe($pA->billableValue + $pB->billableValue);

		// Quickselect and Full-Sort reference must match bit-for-bit on billable value and dropped peaks.
		expect($agg->billableValue)->toBe($sort->billableValue);
		expect($agg->droppedPeaks)->toBe($sort->droppedPeaks);
		expect($agg->droppedCount)->toBe(5);
	});

it('direction modes drop rounding gap policies maint and pro rata', function () {
		$calc  = new PercentileCalculator();
		$start = 1735689600;
		$end   = $start + (20 * 300); // 20 expected buckets

		$samples = [];

		for ($i = 0; $i < 18; $i++) {
			// Skip buckets 18 and 19 to test gap policies.
			$samples[] = [
				'bucket_ts' => $start + ($i * 300),
				'in_bps'    => ($i + 1) * 10_000_000,
				'out_bps'   => (18 - $i) * 10_000_000,
			];
		}

		// Direction modes on identical input.
		$maxMode = $calc->compute([1 => $samples], $start, $end, 95.0, 'max_in_out', 'floor', 'exclude');
		$sumMode = $calc->compute([1 => $samples], $start, $end, 95.0, 'sum_in_out', 'floor', 'exclude');
		$sepMode = $calc->compute([1 => $samples], $start, $end, 95.0, 'separate_in_out', 'floor', 'exclude');
		$inMode  = $calc->compute([1 => $samples], $start, $end, 95.0, 'in_only', 'floor', 'exclude');
		$outMode = $calc->compute([1 => $samples], $start, $end, 95.0, 'out_only', 'floor', 'exclude');

		// 18 samples at 95% floor -> drop 0 (floor(0.9) = 0), so max of series is returned.
		expect($maxMode->droppedCount)->toBe(0);
		expect($maxMode->billableValue)->toBe(180_000_000);
		expect($sumMode->billableValue)->toBe(190_000_000);
		expect($sepMode->inBillableValue)->toBe(180_000_000);
		expect($sepMode->outBillableValue)->toBe(180_000_000);
		expect($inMode->billableValue)->toBe(180_000_000);
		expect($outMode->billableValue)->toBe(180_000_000);

		// Drop-count rounding: 18 samples at 95% -> raw drop = 0.9: floor=0, ceil=1, nearest=1.
		$ceilMode    = $calc->compute([1 => $samples], $start, $end, 95.0, 'in_only', 'ceil', 'exclude');
		$nearestMode = $calc->compute([1 => $samples], $start, $end, 95.0, 'in_only', 'nearest', 'exclude');
		expect($ceilMode->droppedCount)->toBe(1);
		expect($ceilMode->billableValue)->toBe(170_000_000);
		expect($nearestMode->droppedCount)->toBe(1);
		expect($nearestMode->billableValue)->toBe(170_000_000);

		// Gap policies: zero_fill adds 2 zeros (20 samples -> floor(1.0)=1 drop -> 170M); carry_forward repeats 180M twice -> 180M.
		$zeroFill     = $calc->compute([1 => $samples], $start, $end, 95.0, 'in_only', 'floor', 'zero_fill');
		$carryForward = $calc->compute([1 => $samples], $start, $end, 95.0, 'in_only', 'floor', 'carry_forward');
		expect($zeroFill->effectiveSamples)->toBe(20);
		expect($zeroFill->billableValue)->toBe(170_000_000);
		expect($carryForward->effectiveSamples)->toBe(20);
		expect($carryForward->billableValue)->toBe(180_000_000);

		// Cacti Maint window exclusion drops buckets 16 & 17 (170M and 180M peaks).
		$maintWindows = [['start' => $start + (16 * 300), 'end' => $start + (18 * 300)]];
		$withMaint    = $calc->compute([1 => $samples], $start, $end, 95.0, 'in_only', 'floor', 'exclude', $maintWindows);
		expect($withMaint->maintExcludedCount)->toBe(2);
		expect($withMaint->billableValue)->toBe(160_000_000);

		// Mid-month pro-rata active contract window restricts evaluation to first 10 buckets.
		$proRata = $calc->compute([1 => $samples], $start, $end, 95.0, 'in_only', 'floor', 'exclude', [], [], $start, $start + (10 * 300));
		expect($proRata->effectiveSamples)->toBe(10);
		expect($proRata->billableValue)->toBe(100_000_000);
	});

it('integer minor unit tariff rater and burst forecaster', function () {
		$rater  = new TariffRater();
		$calc   = new PercentileCalculator();
		$start  = 1735689600;
		$end    = $start + (30 * 86400); // 30-day cycle = 8,640 5-min slots

		// Simulate 1,500 Mbps 95th-percentile over a 1,000 Mbps commit (500 Mbps overage) and 15 TB transfer over 10 TB cap.
		$pctResult = new \Somethingwithproof\Billing\Rating\PercentileResult(
			1_500_000_000,
			1_500_000_000,
			500_000_000,
			8640,
			8640,
			432,
			0,
			15_000_000_000_000,
			[],
			'quickselect'
		);

		// Flat tariff with half-month pro-rata base fee ($1,000.00 -> $500.00) + $2.50/Mbps overage (500 * 250 = $1,250.00) + $5.00/TB (5 * 500 = $25.00).
		$flatContract = [
			'currency'              => 'USD',
			'tariff_model'          => 'flat',
			'commit_units'          => 1_000_000_000,
			'unit_divisor'          => 1_000_000,
			'base_fee_minor'        => 100000,
			'overage_rate_minor'    => 250,
			'tb_cap_bytes'          => 10_000_000_000_000,
			'tb_overage_rate_minor' => 500,
			'starts_at'             => $start + (15 * 86400),
			'ends_at'               => 0,
		];
		$flatRated = $rater->rate($flatContract, $pctResult, $start, $end);
		expect($flatRated['base_amount_minor'])->toBe(50000);
		expect($flatRated['overage_amount_minor'])->toBe(125000);
		expect($flatRated['transfer_amount_minor'])->toBe(2500);
		expect($flatRated['total_amount_minor'])->toBe(177500);

		// Stepped tiers: first 200 Mbps @ $3.00 (60,000c) + next 300 Mbps @ $2.00 (60,000c) = 120,000c ($1,200.00).
		$tiersJson       = json_encode([
			['up_to_units' => 200_000_000, 'rate_minor' => 300],
			['up_to_units' => null, 'rate_minor' => 200],
		]);
		$steppedContract = array_merge($flatContract, ['tariff_model' => 'stepped', 'tiers_json' => $tiersJson, 'starts_at' => 0, 'tb_cap_bytes' => 0]);
		$steppedRated    = $rater->rate($steppedContract, $pctResult, $start, $end);
		expect($steppedRated['base_amount_minor'])->toBe(100000);
		expect($steppedRated['overage_amount_minor'])->toBe(120000);

		// Volume tiers: total 500 Mbps falls in top bracket ($2.00) -> all 500 Mbps @ $2.00 = 100,000c ($1,000.00).
		$volumeContract = array_merge($steppedContract, ['tariff_model' => 'volume']);
		$volumeRated    = $rater->rate($volumeContract, $pctResult, $start, $end);
		expect($volumeRated['overage_amount_minor'])->toBe(100000);

		// BurstForecaster: 30-day cycle = 8,640 slots, 5% burst budget = 432 slots = 36 hours (2,160 min).
		$forecaster = new BurstForecaster($calc, $rater, 70, 90);
		$burstSamples = [];

		// 350 burst slots (~81% of 432) -> warning severity.
		for ($i = 0; $i < 350; $i++) {
			$burstSamples[] = ['bucket_ts' => $start + ($i * 300), 'in_bps' => 1_400_000_000, 'out_bps' => 100_000_000];
		}

		$warn = $forecaster->forecast($steppedContract, [1 => $burstSamples], $start, $end, $start + (350 * 300));
		expect($warn['total_period_slots'])->toBe(8640);
		expect($warn['burst_budget_slots'])->toBe(432);
		expect($warn['burst_budget_minutes'])->toBe(2160);
		expect($warn['consumed_burst_slots'])->toBe(350);
		expect($warn['remaining_burst_slots'])->toBe(82);
		expect($warn['severity'])->toBe('warning');
		expect($warn['over_commit'])->toBeFalse();

		// Push past 432 slots -> 450 slots consumed -> breached severity with locked-in overage.
		for ($i = 350; $i < 450; $i++) {
			$burstSamples[] = ['bucket_ts' => $start + ($i * 300), 'in_bps' => 1_400_000_000, 'out_bps' => 100_000_000];
		}

		$breached = $forecaster->forecast($steppedContract, [1 => $burstSamples], $start, $end, $start + (450 * 300));
		expect($breached['severity'])->toBe('breached');
		expect($breached['over_commit'])->toBeTrue();
		expect($breached['remaining_burst_slots'])->toBe(0);
		expect($breached['projected_overage_minor'])->toBeGreaterThan(0);
	});

it('quickselect matches full sort on duplicate heavy and edge inputs', function () {
		$calc  = new PercentileCalculator();
		$start = 1735689600;
		$end   = $start + (500 * 300);

		// Heavy duplicate values (0, 500M, 1000M) that break naive 2-way Quickselect.
		$samples = [];

		for ($i = 0; $i < 500; $i++) {
			$v         = ($i % 10 === 0) ? 1_000_000_000 : (($i % 3 === 0) ? 500_000_000 : 0);
			$samples[] = ['bucket_ts' => $start + ($i * 300), 'in_bps' => $v, 'out_bps' => 0];
		}

		$qs   = $calc->compute([1 => $samples], $start, $end, 95.0);
		$sort = $calc->computeWithFullSort([1 => $samples], $start, $end, 95.0);

		expect($qs->billableValue)->toBe($sort->billableValue);
		expect($qs->droppedPeaks)->toBe($sort->droppedPeaks);
		expect($qs->algorithm)->toBe('quickselect');
		expect($sort->algorithm)->toBe('sort');

		// Empty period returns zeros cleanly.
		$empty = $calc->compute([], $start, $end);
		expect($empty->billableValue)->toBe(0);

		expect(static function () use ($calc, $end, $start): void {
			$calc->compute([], $end, $start);
		})->toThrow(BillingException::class);
	});

it('rating boundary maint per member carry forward overflow and forecast edge cases', function () {
		$calc  = new PercentileCalculator();
		$rater = new TariffRater();
		$start = 1735689600;
		$end   = $start + (10 * 300);

		// Out-of-period samples before $start and at/after $end must be excluded even when huge.
		$boundedSamples = [
			['bucket_ts' => $start - 300, 'in_bps' => 9_999_999_999, 'out_bps' => 0],
			['bucket_ts' => $start, 'in_bps' => 100_000_000, 'out_bps' => 0],
			['bucket_ts' => $start + 300, 'in_bps' => 200_000_000, 'out_bps' => 0],
			['bucket_ts' => $end, 'in_bps' => 9_999_999_999, 'out_bps' => 0],
		];
		$bounded = $calc->compute([1 => $boundedSamples], $start, $end, 95.0, 'in_only', 'floor', 'exclude');
		expect($bounded->effectiveSamples)->toBe(2);
		expect($bounded->billableValue)->toBe(200_000_000);

		// Maint-flagged buckets must stay excluded under zero_fill and carry_forward.
		$maintSamples = [
			['bucket_ts' => $start, 'in_bps' => 100_000_000, 'out_bps' => 0, 'quality_flag' => 'ok'],
			['bucket_ts' => $start + 300, 'in_bps' => 900_000_000, 'out_bps' => 0, 'quality_flag' => 'maint'],
		];
		$zMaint  = $calc->compute([1 => $maintSamples], $start, $start + (3 * 300), 95.0, 'in_only', 'floor', 'zero_fill');
		$cfMaint = $calc->compute([1 => $maintSamples], $start, $start + (3 * 300), 95.0, 'in_only', 'floor', 'carry_forward');
		expect($zMaint->maintExcludedCount)->toBe(1);
		expect($zMaint->effectiveSamples)->toBe(2);
		expect($zMaint->billableValue)->toBe(100_000_000);
		expect($cfMaint->maintExcludedCount)->toBe(1);
		expect($cfMaint->effectiveSamples)->toBe(2);
		expect($cfMaint->billableValue)->toBe(100_000_000);

		// Per-member carry_forward stops carrying an expired member circuit while continuing an active circuit.
		$c1 = [['bucket_ts' => $start, 'in_bps' => 500_000_000, 'out_bps' => 0]];
		$c2 = [['bucket_ts' => $start, 'in_bps' => 200_000_000, 'out_bps' => 0]];
		$windows = [
			1 => ['active_from' => $start, 'active_until' => $start + 300],
			2 => ['active_from' => $start, 'active_until' => $start + (4 * 300)],
		];
		$cfPerMember = $calc->compute([1 => $c1, 2 => $c2], $start, $start + (4 * 300), 50.0, 'in_only', 'floor', 'carry_forward', [], $windows);
		// Bucket 0 = 700M, Buckets 1..3 = 200M only (circuit 1 expired) -> 50th percentile (drop 2) = 200M.
		expect($cfPerMember->effectiveSamples)->toBe(4);
		expect($cfPerMember->billableValue)->toBe(200_000_000);

		// BurstForecaster: separate_in_out, future samples after $asOfTs excluded, maint excluded from budget denominator.
		$forecaster = new BurstForecaster($calc, $rater, 70, 90);
		$sepContract = [
			'currency'           => 'USD',
			'tariff_model'       => 'flat',
			'direction_mode'     => 'separate_in_out',
			'percentile'         => 95.0,
			'commit_units'       => 500_000_000,
			'unit_divisor'       => 1_000_000,
			'base_fee_minor'     => 10000,
			'overage_rate_minor' => 100,
		];
		$sepSamples = [
			// Ingress bursts above 500M while egress stays low; bucket 1 is maint; bucket 5 is after $asOfTs.
			['bucket_ts' => $start, 'in_bps' => 700_000_000, 'out_bps' => 100_000_000],
			['bucket_ts' => $start + 300, 'in_bps' => 900_000_000, 'out_bps' => 900_000_000, 'quality_flag' => 'maint'],
			['bucket_ts' => $start + 600, 'in_bps' => 100_000_000, 'out_bps' => 800_000_000],
			['bucket_ts' => $start + 1500, 'in_bps' => 999_000_000, 'out_bps' => 999_000_000],
		];
		$fc = $forecaster->forecast($sepContract, [1 => $sepSamples], $start, $start + (20 * 300), $start + 900);
		expect($fc['total_period_slots'])->toBe(19);
		// In separate_in_out, ingress bursts in 1 bucket and egress bursts in 1 bucket independently -> max(1, 1) = 1 (vs 2 under max_in_out).
		expect($fc['consumed_burst_slots'])->toBe(1);
		expect($fc['current_percentile_units'])->toBe(800_000_000);
		$fcMax = $forecaster->forecast(array_merge($sepContract, ['direction_mode' => 'max_in_out']), [1 => $sepSamples], $start, $start + (20 * 300), $start + 900);
		expect($fcMax['consumed_burst_slots'])->toBe(2);

		// TariffRater overflow-safe gcd===1 scaling & tier breakdown metadata.
		expect(TariffRater::scaleMinorUnits(1_000_000_000_001, 2_000_000_000_000, 1_000_000_000_001))->toBe(2_000_000_000_000);
		$steppedTiers = json_encode([
			['up_to_units' => 200_000_000, 'rate_minor' => 300],
			['up_to_units' => null, 'rate_minor' => 200],
		]);
		$pct = new \Somethingwithproof\Billing\Rating\PercentileResult(1_500_000_000, 1_500_000_000, 0, 100, 100, 5, 0, 0, []);
		$stepped = $rater->rate([
			'currency'       => 'USD',
			'tariff_model'   => 'stepped',
			'commit_units'   => 1_000_000_000,
			'unit_divisor'   => 1_000_000,
			'base_fee_minor' => 100000,
			'tiers_json'     => $steppedTiers,
		], $pct, $start, $end);
		expect($stepped['line_items'][1]['tier_breakdown'])->toHaveCount(2);

		$volume = $rater->rate([
			'currency'       => 'USD',
			'tariff_model'   => 'volume',
			'commit_units'   => 1_000_000_000,
			'unit_divisor'   => 1_000_000,
			'base_fee_minor' => 100000,
			'tiers_json'     => $steppedTiers,
		], $pct, $start, $end);
		expect($volume['line_items'][1]['unit_rate_minor'])->toBe(200);

		// Bounded last stepped tier extends in one slice and rounds once (not twice).
		$singleBounded = $rater->rate([
			'currency'       => 'USD',
			'tariff_model'   => 'stepped',
			'commit_units'   => 0,
			'unit_divisor'   => 2,
			'base_fee_minor' => 0,
			'tiers_json'     => json_encode([['up_to_units' => 1, 'rate_minor' => 1]]),
		], new \Somethingwithproof\Billing\Rating\PercentileResult(2, 2, 0, 1, 1, 0, 0, 0, []), $start, $end);
		expect($singleBounded['overage_amount_minor'])->toBe(1);

		// Per-circuit maintenance under carry_forward skips the marked circuit without dropping healthy members or losing history.
		$cfMaintC1 = [
			['bucket_ts' => $start, 'in_bps' => 700_000_000, 'out_bps' => 0],
			['bucket_ts' => $start + 300, 'in_bps' => 700_000_000, 'out_bps' => 0, 'quality_flag' => 'maint'],
		];
		$cfMaintC2 = [
			['bucket_ts' => $start, 'in_bps' => 100_000_000, 'out_bps' => 0],
			['bucket_ts' => $start + 300, 'in_bps' => 100_000_000, 'out_bps' => 0],
		];
		$cfMixed = $calc->compute([1 => $cfMaintC1, 2 => $cfMaintC2], $start, $start + (2 * 300), 50.0, 'in_only', 'floor', 'carry_forward');
		expect($cfMixed->billableValue)->toBe(100_000_000);

		// BurstForecaster honors circuit active_until and contract gap_policy='exclude' on completed periods.
		$exclContract = [
			'currency'           => 'USD',
			'tariff_model'       => 'flat',
			'gap_policy'         => 'exclude',
			'percentile'         => 95.0,
			'commit_units'       => 500_000_000,
			'unit_divisor'       => 1_000_000,
			'base_fee_minor'     => 0,
			'overage_rate_minor' => 100,
		];
		$completedFc = $forecaster->forecast(
			$exclContract,
			[1 => [['bucket_ts' => $start, 'in_bps' => 900_000_000, 'out_bps' => 0]]],
			$start,
			$start + (20 * 300),
			$start + (20 * 300)
		);
		expect($completedFc['total_period_slots'])->toBe(1);
		expect($completedFc['burst_budget_slots'])->toBe(0);
		expect($completedFc['over_commit'])->toBeTrue();
		expect($completedFc['projected_overage_minor'])->toBe(40000);

		$windowedFc = $forecaster->forecast(
			$exclContract,
			[1 => [['bucket_ts' => $start + 600, 'in_bps' => 900_000_000, 'out_bps' => 0]]],
			$start,
			$start + (10 * 300),
			$start + (10 * 300),
			[],
			300,
			[1 => ['active_from' => $start, 'active_until' => $start + 600]]
		);
		expect($windowedFc['consumed_burst_slots'])->toBe(0);
		expect($windowedFc['over_commit'])->toBeFalse();

		// Validation error branches: non-finite percentile, invalid stepSeconds, malformed TariffTier, watts interval<=0, invoice total overflow.
		foreach ([
			static fn (): mixed => $calc->compute([], $start, $end, NAN),
			static fn (): mixed => $calc->compute([], $start, $end, INF),
			static fn (): mixed => $forecaster->forecast($sepContract, [], $start, $end, $end, [], 0),
			static fn (): mixed => TariffTier::parseList([['up_to_units' => 'bad', 'rate_minor' => 100]]),
			static fn (): mixed => TariffTier::parseList([['up_to_units' => 100, 'rate_minor' => '100.5']]),
			static fn (): mixed => TariffTier::parseList([['up_to_units' => 100]]),
			static fn (): mixed => SampleIngestor::toResourceMicroUnits(100.0, 'watts', 0),
			static fn (): mixed => SampleIngestor::toResourceMicroUnits(INF, 'kwh'),
			static fn (): mixed => $rater->rate([
				'currency'           => 'USD',
				'tariff_model'       => 'flat',
				'commit_units'       => 0,
				'unit_divisor'       => 1,
				'base_fee_minor'     => PHP_INT_MAX,
				'overage_rate_minor' => 1,
			], new \Somethingwithproof\Billing\Rating\PercentileResult(1, 1, 0, 1, 1, 0, 0, 0, []), $start, $end),
		] as $fn) {
			try {
				$fn();
				$this->fail('Expected BillingException.');
			} catch (BillingException) {
				$this->addToAssertionCount(1);
			}
		}
	});
