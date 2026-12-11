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

final class PlayerPositionAckPacket extends CustomDataPacket implements ClientboundPacket
{
	public const NETWORK_ID = ProtocolInfo::PLAYER_POSITION_ACK_PACKET;

	public int $transitionId;
	public \pocketmine\math\Vector3 $position;

	protected function decodePayload(ByteBufferReader $in) : void
	{
		$this->transitionId = VarInt::readUnsignedLong($in);
		$this->position = CommonTypes::getVector3($in);
	}

	protected function encodePayload(ByteBufferWriter $out) : void
	{
		VarInt::writeUnsignedLong($out, $this->transitionId);
		CommonTypes::putVector3($out, $this->position);
	}

	public function handle(PacketHandlerInterface $handler) : bool
	{
		return false;
	}
}
