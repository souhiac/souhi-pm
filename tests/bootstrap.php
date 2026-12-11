<?php

/*
 * This file is part of SouhiPM <https://github.com/souhiac/souhi-pm>.
 */

declare(strict_types=1);

require $argv[1] ?? __DIR__ . '/../vendor/autoload.php';

spl_autoload_register(static function (string $class) : void {
	$prefix = 'souhi\pm\\';
	if (str_starts_with($class, $prefix)) {
		$relativeClass = substr($class, strlen($prefix));
		require __DIR__ . '/../src/' . str_replace('\\', '/', $relativeClass) . '.php';
	}
});
