<?php

declare(strict_types=1);

$projectRoot = dirname(__DIR__);
$outputPath = $projectRoot . DIRECTORY_SEPARATOR . 'build' . DIRECTORY_SEPARATOR . 'souhi-pm.phar';

if (!is_dir(dirname($outputPath)) && !mkdir(dirname($outputPath), 0o777, true) && !is_dir(dirname($outputPath))) {
    throw new RuntimeException('Unable to create build directory');
}

if (!Phar::canWrite()) {
    fwrite(STDERR, "phar.readonly must be disabled; run PHP with -d phar.readonly=0.\n");
    exit(1);
}

$temporaryPath = dirname($outputPath) . DIRECTORY_SEPARATOR . '.souhi-pm-' . bin2hex(random_bytes(8)) . '.phar';
try {
    $phar = new Phar($temporaryPath, 0, 'souhi-pm.phar');
    $phar->startBuffering();
    $phar->setSignatureAlgorithm(Phar::SHA256);
    $phar->setStub($phar->createDefaultStub('plugin.yml'));
    $files = 0;
    foreach (['src', 'resources'] as $directory) {
        $sourcePath = $projectRoot . DIRECTORY_SEPARATOR . $directory;
        if (!is_dir($sourcePath)) {
            continue;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourcePath, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $relativePath = substr($file->getPathname(), strlen($projectRoot) + 1);
                $phar->addFile($file->getPathname(), str_replace(DIRECTORY_SEPARATOR, '/', $relativePath));
                ++$files;
            }
        }
    }
    $phar->addFile($projectRoot . DIRECTORY_SEPARATOR . 'plugin.yml', 'plugin.yml');
    ++$files;

    $phar->stopBuffering();
    unset($phar);

    if (!rename($temporaryPath, $outputPath)) {
        throw new RuntimeException('Unable to replace ' . $outputPath);
    }
} finally {
    unset($phar);
    if (is_file($temporaryPath)) {
        unlink($temporaryPath);
    }
}

fwrite(STDOUT, "Built $outputPath ($files files, " . round(filesize($outputPath) / 1024 / 1024, 2) . " MB)\n");
