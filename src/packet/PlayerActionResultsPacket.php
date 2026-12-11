<?php

declare(strict_types=1);

namespace souhi\pm\packet;

use pmmp\encoding\Byte;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pmmp\encoding\VarInt;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\PacketDecodeException;
use pocketmine\network\mcpe\protocol\PacketHandlerInterface;
use souhi\pm\state\ActionResultStatus;
use souhi\pm\state\PlayerActionResult;

final class PlayerActionResultsPacket extends CustomDataPacket implements ClientboundPacket
{
    public const NETWORK_ID = ProtocolInfo::PLAYER_ACTION_RESULTS_PACKET;
    public const MAX_RESULTS = 128;

    /** @var list<PlayerActionResult> */
    public array $results;

    protected function decodePayload(ByteBufferReader $in): void
    {
        $count = VarInt::readUnsignedInt($in);
        if ($count > self::MAX_RESULTS) {
            throw new PacketDecodeException('Invalid action results header');
        }

        $results = [];
        for ($i = 0; $i < $count; ++$i) {
            $actionId = VarInt::readUnsignedLong($in);
            $transitionId = VarInt::readUnsignedLong($in);
            $status = ActionResultStatus::tryFrom(Byte::readUnsigned($in));
            if ($status === null) {
                throw new PacketDecodeException('Invalid action result entry');
            }
            $results[] = new PlayerActionResult($actionId, $transitionId, $status);
        }
        $this->results = $results;
    }

    protected function encodePayload(ByteBufferWriter $out): void
    {
        $count = count($this->results);
        if ($count > self::MAX_RESULTS) {
            throw new \InvalidArgumentException('Invalid action results header');
        }

        VarInt::writeUnsignedInt($out, $count);
        foreach ($this->results as $result) {
            VarInt::writeUnsignedLong($out, $result->actionId);
            VarInt::writeUnsignedLong($out, $result->transitionId);
            Byte::writeUnsigned($out, $result->status->value);
        }
    }

    public function handle(PacketHandlerInterface $handler): bool
    {
        return false;
    }
}
