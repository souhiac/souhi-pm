<?php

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
    public int $inputTick;
    public \pocketmine\math\Vector3 $position;
    public bool $onGround;

    protected function decodePayload(ByteBufferReader $in): void
    {
        $this->transitionId = VarInt::readUnsignedLong($in);
        $this->inputTick = VarInt::readUnsignedLong($in);
        $this->position = CommonTypes::getVector3($in);
        $this->onGround = CommonTypes::getBool($in);
    }

    protected function encodePayload(ByteBufferWriter $out): void
    {
        VarInt::writeUnsignedLong($out, $this->transitionId);
        VarInt::writeUnsignedLong($out, $this->inputTick);
        CommonTypes::putVector3($out, $this->position);
        CommonTypes::putBool($out, $this->onGround);
    }

    public function handle(PacketHandlerInterface $handler): bool
    {
        return false;
    }
}
