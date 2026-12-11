<?php

/*
 * This file is part of SouhiPM <https://github.com/souhiac/souhi-pm>.
 */

declare(strict_types=1);

use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\network\mcpe\protocol\PacketDecodeException;
use souhi\pm\packet\PlayerResyncPacket;

require __DIR__ . '/bootstrap.php';

$fixtures = [
	'fe0305000000', // State flags, epoch 0, no targets.
	'fe0318ac0201017fd804010326', // Epoch 300, block (-1,-64,300), chunk (-2,19).
];
foreach ($fixtures as $_ => $fixture) {
	$packet = new PlayerResyncPacket();
	$packet->decode(new ByteBufferReader(hex2bin($fixture)));
	$out = new ByteBufferWriter();
	$packet->encode($out);
	if (!$packet->hasValidPayload() || bin2hex($out->getData()) !== $fixture) {
		throw new RuntimeException('Unexpected resync codec result for ' . $fixture);
	}
}

foreach (['fe03080011', 'fe0310000005'] as $_ => $fixture) {
	try {
		(new PlayerResyncPacket())->decode(new ByteBufferReader(hex2bin($fixture)));
		throw new RuntimeException('Accepted an oversized position list');
	} catch (PacketDecodeException) {
	}
}

$packet = new PlayerResyncPacket();
$packet->decode(new ByteBufferReader(hex2bin('fe0308000000')));
if ($packet->hasValidPayload()) {
	throw new RuntimeException('Accepted a block resync with no block targets');
}

echo "Player resync codec fixtures passed\n";
