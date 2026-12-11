<?php

declare(strict_types=1);

namespace souhi\pm\packet;

use pmmp\encoding\Byte;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pmmp\encoding\VarInt;
use pocketmine\network\mcpe\protocol\PacketDecodeException;
use pocketmine\network\mcpe\protocol\PacketHandlerInterface;
use pocketmine\network\mcpe\protocol\ServerboundPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use souhi\pm\handler\SouhiPacketHandler;

final class PlayerResyncPacket extends CustomDataPacket implements ServerboundPacket
{
    public const NETWORK_ID = ProtocolInfo::PLAYER_RESYNC_PACKET;
    public const INVENTORY = 1;
    public const ATTRIBUTES = 2;
    public const PLAYER_STATE = 4;
    public const BLOCKS = 8;
    public const CHUNKS = 16;
    public const MAX_BLOCKS = 16;
    public const MAX_CHUNKS = 4;
    public const ALL = self::INVENTORY | self::ATTRIBUTES | self::PLAYER_STATE | self::BLOCKS | self::CHUNKS;

    public int $flags;
    public int $transitionId;
    /** @var list<BlockPosition> */
    public array $blockPositions;
    /** @var list<array{int, int}> */
    public array $chunkPositions;

    protected function decodePayload(ByteBufferReader $in): void
    {
        $this->flags = Byte::readUnsigned($in);
        $this->transitionId = VarInt::readUnsignedLong($in);
        $this->blockPositions = [];
        $blockCount = $this->readCount($in, self::MAX_BLOCKS);
        for ($i = 0; $i < $blockCount; ++$i) {
            $this->blockPositions[] = new BlockPosition(
                VarInt::readSignedInt($in),
                VarInt::readSignedInt($in),
                VarInt::readSignedInt($in)
            );
        }

        $this->chunkPositions = [];
        $chunkCount = $this->readCount($in, self::MAX_CHUNKS);
        for ($i = 0; $i < $chunkCount; ++$i) {
            $this->chunkPositions[] = [VarInt::readSignedInt($in), VarInt::readSignedInt($in)];
        }
    }

    protected function encodePayload(ByteBufferWriter $out): void
    {
        Byte::writeUnsigned($out, $this->flags);
        VarInt::writeUnsignedLong($out, $this->transitionId);
        VarInt::writeUnsignedInt($out, count($this->blockPositions));
        foreach ($this->blockPositions as $block) {
            VarInt::writeSignedInt($out, $block->getX());
            VarInt::writeSignedInt($out, $block->getY());
            VarInt::writeSignedInt($out, $block->getZ());
        }
        VarInt::writeUnsignedInt($out, count($this->chunkPositions));
        foreach ($this->chunkPositions as [$x, $z]) {
            VarInt::writeSignedInt($out, $x);
            VarInt::writeSignedInt($out, $z);
        }
    }

    public function hasValidPayload(): bool
    {
        return $this->transitionId >= 0
            && $this->flags !== 0
            && ($this->flags & ~self::ALL) === 0
            && count($this->blockPositions) <= self::MAX_BLOCKS
            && count($this->chunkPositions) <= self::MAX_CHUNKS
            && (($this->flags & self::BLOCKS) !== 0) === ($this->blockPositions !== [])
            && (($this->flags & self::CHUNKS) !== 0) === ($this->chunkPositions !== []);
    }

    private function readCount(ByteBufferReader $in, int $limit): int
    {
        $count = VarInt::readUnsignedInt($in);
        if ($count < 0 || $count > $limit) {
            throw new PacketDecodeException('Too many positions in a player resync packet');
        }
        return $count;
    }

    public function handle(PacketHandlerInterface $handler): bool
    {
        return $handler instanceof SouhiPacketHandler && $handler->handlePlayerResync($this);
    }
}
