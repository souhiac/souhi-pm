<?php

declare(strict_types=1);

use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\network\mcpe\protocol\PacketPool;
use souhi\pm\packet\ActionPacket;
use souhi\pm\packet\PermissionPacket;
use souhi\pm\packet\PlayerActionResultsPacket;
use souhi\pm\packet\PlayerChangeWorldPacket;
use souhi\pm\packet\PlayerPositionAckPacket;
use souhi\pm\packet\PlayerResyncPacket;
use souhi\pm\packet\PlayerWorldReadyPacket;
use souhi\pm\packet\SouhiPacketPool;
use souhi\pm\packet\TeleportPacket;

require __DIR__ . '/bootstrap.php';

$pool = PacketPool::getInstance();
(new SouhiPacketPool())->registerAll($pool);

$frames = [
    PermissionPacket::class => 'f80301750100',
    TeleportPacket::class => 'f9030175' . str_repeat('00', 20) . '01',
    ActionPacket::class => 'fa03ac02010003',
    PlayerChangeWorldPacket::class => 'fb0301017700' . str_repeat('00', 20),
    PlayerWorldReadyPacket::class => 'fc030101',
    PlayerPositionAckPacket::class => 'fd030102' . str_repeat('00', 12) . '01',
    PlayerResyncPacket::class => 'fe0305000000',
    PlayerActionResultsPacket::class => 'ff0301010000',
];

foreach ($frames as $class => $frame) {
    $bytes = hex2bin($frame);
    if ($bytes === false) {
        throw new RuntimeException('Invalid packet fixture for ' . $class);
    }
    $packet = $pool->getPacket($bytes);
    if (!$packet instanceof $class) {
        throw new RuntimeException('Packet pool did not resolve ' . $class);
    }
    $reader = new ByteBufferReader($bytes);
    $packet->decode($reader);
    $writer = new ByteBufferWriter();
    $packet->encode($writer);
    if ($reader->getUnreadLength() !== 0 || bin2hex($writer->getData()) !== $frame) {
        throw new RuntimeException('Packet frame did not round-trip for ' . $class);
    }
}

echo "Souhi packet pool registration and frame codecs passed\n";
