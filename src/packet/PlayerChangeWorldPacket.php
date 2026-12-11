<?php

declare(strict_types=1);

namespace souhi\pm\packet;

use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pmmp\encoding\LE;
use pmmp\encoding\VarInt;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\serializer\CommonTypes;
use pocketmine\network\mcpe\protocol\PacketHandlerInterface;

final class PlayerChangeWorldPacket extends CustomDataPacket implements ClientboundPacket
{
    public const NETWORK_ID = ProtocolInfo::PLAYER_CHANGE_WORLD_PACKET;

    public int $transitionId;
    public string $worldId;
    public int $dimension;
    public \pocketmine\math\Vector3 $position;
    public float $yaw;
    public float $pitch;

    protected function decodePayload(ByteBufferReader $in): void
    {
        $this->transitionId = VarInt::readUnsignedLong($in);
        $this->worldId = CommonTypes::getString($in);
        $this->dimension = VarInt::readSignedInt($in);
        $this->position = CommonTypes::getVector3($in);
        $this->yaw = LE::readFloat($in);
        $this->pitch = LE::readFloat($in);
    }

    protected function encodePayload(ByteBufferWriter $out): void
    {
        VarInt::writeUnsignedLong($out, $this->transitionId);
        CommonTypes::putString($out, $this->worldId);
        VarInt::writeSignedInt($out, $this->dimension);
        CommonTypes::putVector3($out, $this->position);
        LE::writeFloat($out, $this->yaw);
        LE::writeFloat($out, $this->pitch);
    }

    public function handle(PacketHandlerInterface $handler): bool
    {
        return false;
    }
}
