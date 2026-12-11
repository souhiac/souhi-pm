<?php

/*
 * This file is part of SouhiPM <https://github.com/souhiac/souhi-pm>.
 */

declare(strict_types=1);

$projectRoot = dirname(__DIR__);
$process = proc_open(
	[
		PHP_BINARY,
		$projectRoot . '/vendor/bin/phpstan',
		'analyze',
		'--configuration=phpstan.neon.dist',
		'--no-progress',
		'--memory-limit=2G',
		...array_slice($argv, 1),
	],
	[STDIN, STDOUT, STDERR],
	$pipes,
	$projectRoot,
);

exit(is_resource($process) ? proc_close($process) : 1);
