<?php

declare(strict_types=1);

namespace souhi\pm\packet;

use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pmmp\encoding\VarInt;
use pocketmine\network\mcpe\protocol\PacketDecodeException;
use pocketmine\network\mcpe\protocol\PacketHandlerInterface;
use pocketmine\network\mcpe\protocol\ServerboundPacket;
use souhi\pm\handler\SouhiPacketHandler;
use souhi\pm\packet\action\Action;
use souhi\pm\packet\action\AttackAction;
use souhi\pm\packet\action\HotbarAction;
use souhi\pm\packet\action\InteractBlockAction;
use souhi\pm\packet\action\InteractEntityAction;
use souhi\pm\packet\action\ReleaseItemAction;
use souhi\pm\packet\action\UseItemAction;

final class ActionPacket extends CustomDataPacket implements ServerboundPacket
{
    public const NETWORK_ID = ProtocolInfo::ACTION_PACKET;

    public int $actionId;
    public int $transitionId;
    public Action $action;

    protected function decodePayload(ByteBufferReader $in): void
    {
        $this->actionId = VarInt::readUnsignedLong($in);
        $this->transitionId = VarInt::readUnsignedLong($in);
        $type = VarInt::readUnsignedInt($in);
        $this->action = match ($type) {
            HotbarAction::ID => HotbarAction::decodePayload($in),
            AttackAction::ID => AttackAction::decodePayload($in),
            InteractEntityAction::ID => InteractEntityAction::decodePayload($in),
            UseItemAction::ID => UseItemAction::decodePayload($in),
            InteractBlockAction::ID => InteractBlockAction::decodePayload($in),
            ReleaseItemAction::ID => ReleaseItemAction::decodePayload($in),
            default => throw new PacketDecodeException('Unknown Souhi action type ' . $type),
        };
    }

    protected function encodePayload(ByteBufferWriter $out): void
    {
        VarInt::writeUnsignedLong($out, $this->actionId);
        VarInt::writeUnsignedLong($out, $this->transitionId);
        $action = $this->action;
        VarInt::writeUnsignedInt($out, $action->getTypeId());
        $action->encodePayload($out);
    }

    public function handle(PacketHandlerInterface $handler): bool
    {
        return $handler instanceof SouhiPacketHandler
            && $handler->handleAction($this);
    }
}
