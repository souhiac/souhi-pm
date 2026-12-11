<?php

/*
 * This file is part of SouhiPM <https://github.com/souhiac/souhi-pm>.
 */

declare(strict_types=1);

namespace souhi\pm\packet;

use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pmmp\encoding\VarInt;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\PacketHandlerInterface;
use pocketmine\network\mcpe\protocol\serializer\CommonTypes;
use pocketmine\network\mcpe\protocol\ServerboundPacket;
use souhi\pm\handler\SouhiPacketHandler;

final class PlayerWorldReadyPacket extends CustomDataPacket implements ServerboundPacket, ClientboundPacket
{
	public const NETWORK_ID = ProtocolInfo::PLAYER_WORLD_READY_PACKET;

	public int $transitionId;
	public bool $acknowledged;

	protected function decodePayload(ByteBufferReader $in) : void
	{
		$this->transitionId = VarInt::readUnsignedLong($in);
		$this->acknowledged = CommonTypes::getBool($in);
	}

	protected function encodePayload(ByteBufferWriter $out) : void
	{
		VarInt::writeUnsignedLong($out, $this->transitionId);
		CommonTypes::putBool($out, $this->acknowledged);
	}

	public function handle(PacketHandlerInterface $handler) : bool
	{
		return $handler instanceof SouhiPacketHandler && $handler->handlePlayerWorldReady($this);
	}
}
