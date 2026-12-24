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

namespace Somethingwithproof\Billing\Tests\Quality;

/**
 * Enforces 100% AST-verified PHPDoc coverage across lib/, setup.php, and scripts/,
 * plus a zero cross-plugin import gate guaranteeing standalone boot isolation.
 */

function wm_test_php_doc_coverage_test_collectPhpFiles(string $dir) {
		$files    = [];
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));

		foreach ($iterator as $entry) {
			if ($entry instanceof \SplFileInfo && $entry->isFile() && $entry->getExtension() === 'php') {
				$files[] = $entry->getPathname();
			}
		}

		sort($files, SORT_STRING);

		return $files;
	}

function wm_test_php_doc_coverage_test_extractDeclaredSymbols(string $file) {
		$source = file_get_contents($file);
		expect($source)->toBeString();

		$tokens    = token_get_all($source);
		$namespace = '';
		$types     = [];
		$functions = [];
		$depth     = 0;
		$count     = count($tokens);

		for ($i = 0; $i < $count; $i++) {
			$tok = $tokens[$i];

			if ($tok === '{') {
				$depth++;

				continue;
			}

			if ($tok === '}') {
				$depth = max(0, $depth - 1);

				continue;
			}

			if (!is_array($tok)) {
				continue;
			}

			if ($tok[0] === T_NAMESPACE) {
				$nsParts = [];

				for ($j = $i + 1; $j < $count; $j++) {
					if ($tokens[$j] === ';' || $tokens[$j] === '{') {
						break;
					}

					if (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_STRING, T_NAME_QUALIFIED], true)) {
						$nsParts[] = $tokens[$j][1];
					}
				}

				$namespace = implode('\\', $nsParts);

				continue;
			}

			if (in_array($tok[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
				$prev = wm_test_php_doc_coverage_test_previousNonWhitespace($tokens, $i);

				if ($prev === T_NEW || $prev === T_DOUBLE_COLON) {
					continue;
				}

				$name = wm_test_php_doc_coverage_test_nextStringToken($tokens, $i);

				if ($name !== null) {
					$fqcn = $namespace !== '' ? $namespace . '\\' . $name : $name;

					if (class_exists($fqcn) || interface_exists($fqcn) || trait_exists($fqcn)) {
						/** @var class-string $fqcn */
						$types[] = $fqcn;
					}
				}

				continue;
			}

			if ($tok[0] === T_FUNCTION && $depth === 0) {
				$name = wm_test_php_doc_coverage_test_nextStringToken($tokens, $i);

				if ($name !== null) {
					$fqfn = $namespace !== '' ? $namespace . '\\' . $name : $name;

					if (function_exists($fqfn)) {
						$functions[] = $fqfn;
					}
				}
			}
		}

		return ['types' => $types, 'functions' => $functions];
	}

function wm_test_php_doc_coverage_test_previousNonWhitespace(array $tokens, int $index) {
		for ($j = $index - 1; $j >= 0; $j--) {
			if (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
				continue;
			}

			return is_array($tokens[$j]) ? $tokens[$j][0] : null;
		}

		return null;
	}

function wm_test_php_doc_coverage_test_nextStringToken(array $tokens, int $index) {
		$count = count($tokens);

		for ($j = $index + 1; $j < $count; $j++) {
			if ($tokens[$j] === '(' || $tokens[$j] === '{' || $tokens[$j] === ';') {
				return null;
			}

			if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
				return $tokens[$j][1];
			}
		}

		return null;
	}

function wm_test_php_doc_coverage_test_checkDocComment(string|false $doc, string $label, array &$violations) {
		if ($doc === false || trim($doc) === '') {
			$violations[] = 'Missing PHPDoc for ' . $label;
		}
	}

function wm_test_php_doc_coverage_test_checkCallableDoc(string|false $doc,
		array $parameters,
		string $label,
		bool $omitReturn,
		array &$violations,) {
		if ($doc === false || trim($doc) === '') {
			$violations[] = 'Missing PHPDoc for ' . $label;

			return;
		}

		foreach ($parameters as $param) {
			if (!preg_match('/@param\s+[^@]*\$' . preg_quote($param->getName(), '/') . '\b/s', $doc)) {
				$violations[] = sprintf('Missing @param $%s in PHPDoc for %s', $param->getName(), $label);
			}
		}

		if (!$omitReturn && !str_contains($doc, '@return')) {
			$violations[] = 'Missing @return in PHPDoc for ' . $label;
		}
	}

it('hundred percent php doc coverage', function () {
		$root       = dirname(__DIR__, 2);
		$violations = [];

		$files   = wm_test_php_doc_coverage_test_collectPhpFiles($root . '/lib');
		$files[] = $root . '/setup.php';
		$files   = array_merge($files, wm_test_php_doc_coverage_test_collectPhpFiles($root . '/scripts'));

		foreach ($files as $file) {
			require_once $file;
			$symbols = wm_test_php_doc_coverage_test_extractDeclaredSymbols($file);

			foreach ($symbols['types'] as $fqcn) {
				$ref = new \ReflectionClass($fqcn);
				wm_test_php_doc_coverage_test_checkDocComment($ref->getDocComment(), $fqcn, $violations);

				foreach ($ref->getReflectionConstants() as $constant) {
					if ($constant->getDeclaringClass()->getName() !== $fqcn) {
						continue;
					}

					wm_test_php_doc_coverage_test_checkDocComment(
						$constant->getDocComment(),
						$fqcn . '::' . $constant->getName(),
						$violations
					);
				}

				foreach ($ref->getProperties() as $property) {
					if ($property->getDeclaringClass()->getName() !== $fqcn) {
						continue;
					}

					$propLabel = $fqcn . '::$' . $property->getName();

					if ($property->isPromoted()) {
						$ctor    = $ref->getConstructor();
						$ctorDoc = $ctor !== null ? $ctor->getDocComment() : false;

						if (
							($property->getDocComment() === false || trim($property->getDocComment()) === '')
							&& ($ctorDoc === false || !str_contains($ctorDoc, '$' . $property->getName()))
						) {
							$violations[] = 'Missing PHPDoc for promoted property ' . $propLabel;
						}

						continue;
					}

					wm_test_php_doc_coverage_test_checkDocComment($property->getDocComment(), $propLabel, $violations);
				}

				foreach ($ref->getMethods() as $method) {
					if ($method->getDeclaringClass()->getName() !== $fqcn) {
						continue;
					}

					wm_test_php_doc_coverage_test_checkCallableDoc(
						$method->getDocComment(),
						$method->getParameters(),
						$fqcn . '::' . $method->getName() . '()',
						in_array($method->getName(), ['__construct', '__destruct'], true),
						$violations
					);
				}
			}

			foreach ($symbols['functions'] as $fnName) {
				$ref = new \ReflectionFunction($fnName);
				wm_test_php_doc_coverage_test_checkCallableDoc(
					$ref->getDocComment(),
					$ref->getParameters(),
					$fnName . '()',
					false,
					$violations
				);
			}
		}

		expect($violations)->toBe([], "PHPDoc coverage violations:\n" . implode("\n", $violations));
	});

it('zero cross plugin imports', function () {
		$root  = dirname(__DIR__, 2);
		$files = array_merge(
			wm_test_php_doc_coverage_test_collectPhpFiles($root . '/lib'),
			wm_test_php_doc_coverage_test_collectPhpFiles($root . '/scripts'),
			wm_test_php_doc_coverage_test_collectPhpFiles($root . '/include'),
			wm_test_php_doc_coverage_test_collectPhpFiles($root . '/cli'),
			[
				$root . '/setup.php',
				$root . '/billing_view.php',
				$root . '/billing_operator.php',
				$root . '/billing_admin.php',
				$root . '/poller_billing.php',
			]
		);

		$forbidden = [
			'Somethingwithproof\\Casc\\',
			'Somethingwithproof\\Doctor\\',
			'Somethingwithproof\\Mcp\\',
			'Somethingwithproof\\Api\\',
			'Somethingwithproof\\Cache\\',
			'Somethingwithproof\\Vault\\',
			'/plugins/casc/',
			'/plugins/doctor/',
			'/plugins/mcp/',
			'/plugins/rest/',
			'/plugins/api/',
			'/plugins/cache/',
			'/plugins/thold/',
		];

		$violations = [];

		foreach ($files as $file) {
			$content = file_get_contents($file);
			expect($content)->toBeString();

			foreach ($forbidden as $needle) {
				if (str_contains($content, $needle)) {
					$violations[] = sprintf('Forbidden cross-plugin reference "%s" in %s', $needle, $file);
				}
			}
		}

		expect($violations)->toBe([], "Cross-plugin import violations:\n" . implode("\n", $violations));
	});
