<?php

declare(strict_types=1);

namespace souhi\pm\packet;

use LogicException;
use pocketmine\network\mcpe\protocol\PacketPool;
use pocketmine\network\mcpe\protocol\ServerboundPacket;

final class SouhiPacketPool
{
    /** @var array<int, CustomDataPacket> */
    private array $packets = [];

    public function __construct()
    {
        $packets = [
            new PermissionPacket(),
            new TeleportPacket(),
            new ActionPacket(),
            new PlayerChangeWorldPacket(),
            new PlayerWorldReadyPacket(),
            new PlayerPositionAckPacket(),
            new PlayerResyncPacket(),
            new PlayerActionResultsPacket(),
        ];
        foreach ($packets as $packet) {
            $id = $packet->pid();
            if ($id < 0 || $id > 0x1FF || isset($this->packets[$id])) {
                throw new LogicException('Invalid or duplicate Souhi packet ID ' . $id . ' for ' . $packet->getName());
            }
            $this->packets[$id] = $packet;
        }
    }

    public function registerAll(PacketPool $pool): void
    {
        foreach (array_keys($this->packets) as $id) {
            $registered = $pool->getPacketById($id);
            if ($registered !== null && $registered::class !== $this->packets[$id]::class) {
                throw new LogicException('Souhi packet ID ' . $id . ' is already used by ' . $registered->getName());
            }
        }
        foreach ($this->packets as $packet) {
            if ($pool->getPacketById($packet->pid()) === null) {
                $pool->registerPacket($packet);
            }
        }
    }

    public function isServerbound(int $id): bool
    {
        return ($this->packets[$id] ?? null) instanceof ServerboundPacket;
    }
}
