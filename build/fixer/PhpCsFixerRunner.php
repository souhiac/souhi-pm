<?php

/*
 * This file is part of SouhiPM <https://github.com/souhiac/souhi-pm>.
 */

declare(strict_types=1);

/*
 * This file is part of the Iridia Core package.
 *
 * (C) Iridia Project <https://github.com/Iridia-Bedrock>
 *
 * @author Zwuiix <https://github.com/Zwuiix-cmd>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 *
 * This project is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 */

namespace SouhiPM\Build\Fixer;

use SouhiPM\Build\Support\ProcessRunner;
use function is_array;
use function is_file;
use function json_decode;
use function strpos;
use function substr;
use const PHP_BINARY;

final class PhpCsFixerRunner
{
	public function __construct(
		private readonly ProcessRunner $processRunner,
		private readonly string        $projectRoot,
	) {
	}

	/**
	 * @return array{exitCode: int, files: array<int, mixed>, time: float, stderr: string}
	 */
	public function run(string $configPath, bool $dryRun) : array
	{
		$binary = $this->projectRoot . '/vendor/bin/php-cs-fixer';
		if (!is_file($binary)) {
			return ['exitCode' => 1, 'files' => [], 'time' => 0.0, 'stderr' => 'PHP-CS-Fixer executable not found: ' . $binary];
		}

		$command = [
			PHP_BINARY,
			$binary,
			'fix',
			'--config=' . $configPath,
			'--allow-risky=yes',
			'--using-cache=no',
			'--show-progress=none',
			'--format=json',
			'--diff',
		];
		if ($dryRun) {
			$command[] = '--dry-run';
		}

		$result = $this->processRunner->run($command, $this->projectRoot);
		$jsonStart = strpos($result->stdout, '{');
		$data = $jsonStart === false ? null : json_decode(substr($result->stdout, $jsonStart), true);

		return [
			'exitCode' => $result->exitCode,
			'files' => is_array($data) && isset($data['files']) && is_array($data['files']) ? $data['files'] : [],
			'time' => is_array($data) ? (float) ($data['time']['total'] ?? 0.0) : 0.0,
			'stderr' => $result->stderr,
		];
	}
}
