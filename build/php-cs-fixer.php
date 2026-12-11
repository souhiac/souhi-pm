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

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/support/ConsoleStyle.php';
require_once __DIR__ . '/support/Logger.php';
require_once __DIR__ . '/support/CliArguments.php';
require_once __DIR__ . '/support/ProcessResult.php';
require_once __DIR__ . '/support/ProcessRunner.php';
require_once __DIR__ . '/support/PhpFileScanner.php';
require_once __DIR__ . '/fixer/PhpCsFixerRules.php';
require_once __DIR__ . '/fixer/PhpCsFixerConfig.php';
require_once __DIR__ . '/fixer/PhpCsFixerRunner.php';
require_once __DIR__ . '/fixer/PhpCsFixerReport.php';

use SouhiPM\Build\Fixer\PhpCsFixerConfig;
use SouhiPM\Build\Fixer\PhpCsFixerReport;
use SouhiPM\Build\Fixer\PhpCsFixerRunner;
use SouhiPM\Build\Support\CliArguments;
use SouhiPM\Build\Support\Logger;
use SouhiPM\Build\Support\PhpFileScanner;
use SouhiPM\Build\Support\ProcessRunner;

$projectRoot = dirname(__DIR__);
chdir($projectRoot);

$options = CliArguments::paths(array_slice($argv, 1), ['src', 'tests', 'build']);
$paths = $options['paths'];
$dryRun = $options['dryRun'];
$logger = Logger::auto();
$report = new PhpCsFixerReport($logger);
$scanner = new PhpFileScanner();
$configPath = tempnam(sys_get_temp_dir(), 'souhi-pm-cs-');
if ($configPath === false) {
	throw new RuntimeException('Unable to allocate the PHP-CS-Fixer configuration.');
}

$report->header($paths, $dryRun);
$scannedFiles = $scanner->count($paths);
$logger->progress($dryRun ? '  » Inspecting codebase & license headers...' : '  » Formatting codebase & applying headers...');

try {
	(new PhpCsFixerConfig())->write($paths, $configPath);
	$result = (new PhpCsFixerRunner(new ProcessRunner(), $projectRoot))->run($configPath, $dryRun);
} finally {
	if (is_file($configPath)) {
		@unlink($configPath);
	}
}

$logger->clearProgress(60);
if ($result['stderr'] !== '' && $result['exitCode'] !== 0) {
	$logger->error($result['stderr']);
}

if ($result['exitCode'] !== 0 && (!$dryRun || $result['exitCode'] !== 8)) {
	$logger->error('PHP-CS-Fixer exited with code ' . $result['exitCode'] . '.');
	exit($result['exitCode']);
}

$report->changes($result['files']);
$report->summary($scannedFiles, count($result['files']), $result['time'], $dryRun);

exit($dryRun && ($result['files'] !== [] || $result['exitCode'] === 8) ? 1 : 0);
