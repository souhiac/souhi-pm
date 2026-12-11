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

namespace SouhiPM\Build\Support;

use function fclose;
use function is_resource;
use function proc_close;
use function proc_open;
use function rewind;
use function stream_get_contents;
use function tmpfile;

/**
 * Runs child processes while keeping stdout and stderr available to callers.
 */
final class ProcessRunner
{
	/** @param list<string> $command */
	public function run(array $command, ?string $workingDirectory = null) : ProcessResult
	{
		$errorOutput = tmpfile();
		if ($errorOutput === false) {
			return new ProcessResult(1, '', 'Unable to capture process errors.');
		}

		$descriptors = [1 => ['pipe', 'w'], 2 => $errorOutput];
		$pipes = [];
		$process = proc_open($command, $descriptors, $pipes, $workingDirectory);

		if (!is_resource($process)) {
			fclose($errorOutput);
			return new ProcessResult(1, '', 'Unable to start process.');
		}

		$stdout = stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		$exitCode = proc_close($process);
		rewind($errorOutput);
		$stderr = stream_get_contents($errorOutput);
		fclose($errorOutput);

		return new ProcessResult(
			$exitCode,
			(string) $stdout,
			(string) $stderr
		);
	}
}
