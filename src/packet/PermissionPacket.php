<?php

declare(strict_types=1);

namespace souhi\pm\packet;

use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pmmp\encoding\VarInt;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\PacketHandlerInterface;
use pocketmine\network\mcpe\protocol\serializer\CommonTypes;

final class PermissionPacket extends CustomDataPacket implements ClientboundPacket
{
    public const NETWORK_ID = ProtocolInfo::PERMISSIONS_PACKET;
    public const TYPE_ADD = 0;
    public const TYPE_UPDATE = 1;
    public const TYPE_REMOVE = 2;
    public const MAX_PERMISSIONS = 2048;

    public string $uuid;
    public int $type;
    /** @var list<string> */
    public array $permissions;

    protected function decodePayload(ByteBufferReader $in): void
    {
        $this->uuid = CommonTypes::getString($in);
        $type = VarInt::readUnsignedInt($in);
        if ($type > self::TYPE_REMOVE) {
            throw new \pocketmine\network\mcpe\protocol\PacketDecodeException('Invalid permission packet type');
        }
        $this->type = $type;
        $count = VarInt::readUnsignedInt($in);
        if ($count > self::MAX_PERMISSIONS) {
            throw new \pocketmine\network\mcpe\protocol\PacketDecodeException('Too many permissions in snapshot');
        }
        $this->permissions = [];
        for ($i = 0; $i < $count; ++$i) {
            $this->permissions[] = CommonTypes::getString($in);
        }
    }

    protected function encodePayload(ByteBufferWriter $out): void
    {
        CommonTypes::putString($out, $this->uuid);
        VarInt::writeUnsignedInt($out, $this->type);
        VarInt::writeUnsignedInt($out, count($this->permissions));
        foreach ($this->permissions as $permission) {
            CommonTypes::putString($out, $permission);
        }
    }

    public function handle(PacketHandlerInterface $handler): bool
    {
        return false;
    }
}
