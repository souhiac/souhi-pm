<?php

declare(strict_types=1);

namespace souhi\pm\packet\action;

use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pmmp\encoding\VarInt;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\serializer\CommonTypes;

final class ReleaseItemAction extends Action
{
    public const ID = 5;

    public function __construct(
        public readonly int $hotbarSlot,
        public readonly int $actionType,
        public readonly Vector3 $headPosition
    ) {}

    public static function decodePayload(ByteBufferReader $in): static
    {
        return new self(
            VarInt::readUnsignedInt($in),
            VarInt::readUnsignedInt($in),
            CommonTypes::getVector3($in)
        );
    }

    public function encodePayload(ByteBufferWriter $out): void
    {
        VarInt::writeUnsignedInt($out, $this->hotbarSlot);
        VarInt::writeUnsignedInt($out, $this->actionType);
        CommonTypes::putVector3($out, $this->headPosition);
    }
}
