<?php

declare(strict_types=1);

use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\network\mcpe\protocol\PacketDecodeException;
use souhi\pm\packet\PlayerResyncPacket;

require __DIR__ . '/bootstrap.php';

$fixtures = [
    '86fe0105000000', // State flags, epoch 0, no targets.
    '86fe0118ac0201017fd804010326', // Epoch 300, block (-1,-64,300), chunk (-2,19).
];
foreach ($fixtures as $fixture) {
    $packet = new PlayerResyncPacket();
    $packet->decode(new ByteBufferReader(hex2bin($fixture)));
    $out = new ByteBufferWriter();
    $packet->encode($out);
    if (!$packet->hasValidPayload() || bin2hex($out->getData()) !== $fixture) {
        throw new RuntimeException('Unexpected resync codec result for ' . $fixture);
    }
}

foreach (['86fe01080011', '86fe0110000005'] as $fixture) {
    try {
        (new PlayerResyncPacket())->decode(new ByteBufferReader(hex2bin($fixture)));
        throw new RuntimeException('Accepted an oversized position list');
    } catch (PacketDecodeException) {
    }
}

$packet = new PlayerResyncPacket();
$packet->decode(new ByteBufferReader(hex2bin('86fe0108000000')));
if ($packet->hasValidPayload()) {
    throw new RuntimeException('Accepted a block resync with no block targets');
}

echo "Player resync codec fixtures passed\n";
