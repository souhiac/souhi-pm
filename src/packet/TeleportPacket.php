<?php

/*
 * This file is part of SouhiPM <https://github.com/souhiac/souhi-pm>.
 */

declare(strict_types=1);

namespace souhi\pm\packet;

use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pmmp\encoding\LE;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\PacketHandlerInterface;
use pocketmine\network\mcpe\protocol\serializer\CommonTypes;
use pocketmine\network\mcpe\protocol\ServerboundPacket;
use souhi\pm\handler\SouhiPacketHandler;

final class TeleportPacket extends CustomDataPacket implements ServerboundPacket
{
	public const NETWORK_ID = ProtocolInfo::TELEPORT_PACKET;

	public Vector3 $position;
	public float $yaw;
	public float $pitch;
	public bool $onGround;

	protected function decodePayload(ByteBufferReader $in) : void
	{
		$this->position = CommonTypes::getVector3($in);
		$this->yaw = LE::readFloat($in);
		$this->pitch = LE::readFloat($in);
		$this->onGround = CommonTypes::getBool($in);
	}

	protected function encodePayload(ByteBufferWriter $out) : void
	{
		CommonTypes::putVector3($out, $this->position);
		LE::writeFloat($out, $this->yaw);
		LE::writeFloat($out, $this->pitch);
		CommonTypes::putBool($out, $this->onGround);
	}

	public function handle(PacketHandlerInterface $handler) : bool
	{
		return $handler instanceof SouhiPacketHandler && $handler->handleTeleport($this);
	}
}
