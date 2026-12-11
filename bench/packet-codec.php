<?php

declare(strict_types=1);

use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\inventory\PredictedResult;
use souhi\pm\packet\action\Action;
use souhi\pm\packet\action\AttackAction;
use souhi\pm\packet\action\HotbarAction;
use souhi\pm\packet\action\InteractBlockAction;
use souhi\pm\packet\action\InteractEntityAction;
use souhi\pm\packet\action\ReleaseItemAction;
use souhi\pm\packet\action\UseItemAction;

require __DIR__ . '/../tests/bootstrap.php';

const WARMUP_ITERATIONS = 2_000;
const ITERATIONS_PER_SAMPLE = 2_000;
const SAMPLE_COUNT = 31;

$position = new Vector3(1.0, 2.0, 3.0);
$fixtures = [
    'hotbar' => [HotbarAction::class, new HotbarAction(3)],
    'attack' => [AttackAction::class, new AttackAction(42, 3)],
    'entity interaction' => [InteractEntityAction::class, new InteractEntityAction(42, 3, $position)],
    'item use' => [UseItemAction::class, new UseItemAction(3, $position, $position)],
    'block interaction' => [
        InteractBlockAction::class,
        new InteractBlockAction(3, new BlockPosition(1, 2, 3), 1, $position, $position, PredictedResult::FAILURE),
    ],
    'item release' => [ReleaseItemAction::class, new ReleaseItemAction(3, 0, $position)],
];

/** @param class-string<Action> $class @return array{class-string<Action>, Action} */
function fixture(string $class, Action $action): array
{
    $writer = new ByteBufferWriter();
    $action->encodePayload($writer);
    $wire = $writer->getData();
    $reader = new ByteBufferReader($wire);
    $decoded = $class::decodePayload($reader);

    if ($reader->getUnreadLength() !== 0) {
        throw new RuntimeException('Fixture contains trailing bytes');
    }

    $canonicalWriter = new ByteBufferWriter();
    $decoded->encodePayload($canonicalWriter);
    if ($canonicalWriter->getData() !== $wire) {
        throw new RuntimeException('Codec round-trip mismatch for ' . $class);
    }

    return [$class, $decoded];
}

/** @param array{class-string<Action>, Action} $fixture */
function roundTrip(array $fixture): void
{
    $writer = new ByteBufferWriter();
    $fixture[1]->encodePayload($writer);
    $reader = new ByteBufferReader($writer->getData());
    $fixture[0]::decodePayload($reader);

    if ($reader->getUnreadLength() !== 0) {
        throw new RuntimeException('Decoded packet contains trailing bytes');
    }
}

/** @param list<float> $values */
function percentile(array $values, float $percentile): float
{
    sort($values, SORT_NUMERIC);
    $index = max(0, (int) ceil($percentile * count($values)) - 1);
    return $values[$index];
}

$results = [];
foreach ($fixtures as $name => [$class, $action]) {
    $fixture = fixture($class, $action);

    for ($i = 0; $i < WARMUP_ITERATIONS; ++$i) {
        roundTrip($fixture);
    }

    $sampleMeans = [];
    for ($sample = 0; $sample < SAMPLE_COUNT; ++$sample) {
        $startedAt = hrtime(true);
        for ($i = 0; $i < ITERATIONS_PER_SAMPLE; ++$i) {
            roundTrip($fixture);
        }
        $elapsedNanos = hrtime(true) - $startedAt;
        $sampleMeans[] = $elapsedNanos / ITERATIONS_PER_SAMPLE / 1_000;
    }

    $results[$name] = [
        'median_sample_mean_us_per_round_trip' => round(percentile($sampleMeans, 0.50), 3),
        'p95_sample_mean_us_per_round_trip' => round(percentile($sampleMeans, 0.95), 3),
        'median_payload_round_trips_per_second' => (int) round(1_000_000 / percentile($sampleMeans, 0.50)),
        'sample_means_us' => array_map(static fn(float $value): float => round($value, 6), $sampleMeans),
    ];
}

echo json_encode([
    'php' => PHP_VERSION,
    'sapi' => PHP_SAPI,
    'os' => PHP_OS_FAMILY,
    'zts' => defined('PHP_ZTS') && PHP_ZTS === 1,
    'jit' => ini_get('opcache.jit'),
    'opcache_cli' => ini_get('opcache.enable_cli'),
    'generated_at_utc' => gmdate(DATE_ATOM),
    'measurement' => 'median and p95 of 31 sample means; each sample performs 2000 typed action payload encode/decode round trips',
    'warmup_iterations' => WARMUP_ITERATIONS,
    'iterations_per_sample' => ITERATIONS_PER_SAMPLE,
    'samples' => SAMPLE_COUNT,
    'results' => $results,
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
