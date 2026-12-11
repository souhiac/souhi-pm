<?php

declare(strict_types=1);

namespace souhi\pm\session;

use pocketmine\event\server\DataPacketSendEvent;
use pocketmine\network\mcpe\handler\InGamePacketHandler;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\LevelChunkPacket;
use pocketmine\network\mcpe\protocol\MovePlayerPacket;
use pocketmine\network\mcpe\protocol\NetworkChunkPublisherUpdatePacket;
use pocketmine\player\Player;
use WeakMap;

final class SouhiSessionManager
{
    /** @var WeakMap<NetworkSession, SouhiSession> */
    private WeakMap $sessions;

    public function __construct()
    {
        $this->sessions = new WeakMap();
    }

    public function onJoin(Player $player): void
    {
        $this->sessions[$player->getNetworkSession()] ??= new SouhiSession($player);
    }

    public function onQuit(Player $player): void
    {
        $networkSession = $player->getNetworkSession();
        $session = $this->get($networkSession);
        unset($this->sessions[$networkSession]);
        $session?->close();
    }

    public function get(NetworkSession $networkSession): ?SouhiSession
    {
        return $this->sessions[$networkSession] ?? null;
    }

    public function tick(): void
    {
        foreach ($this->sessions as $session) {
            $session->tick();
        }
    }

    public function beforeSend(DataPacketSendEvent $event): void
    {
        foreach ($event->getPackets() as $packet) {
            if (!$packet instanceof MovePlayerPacket || $packet->mode !== MovePlayerPacket::MODE_TELEPORT) {
                continue;
            }

            foreach ($event->getTargets() as $target) {
                $player = $target->getPlayer();
                if ($player !== null && $this->get($target)?->isSuppressingTeleport()) {
                    $event->cancel();
                    return;
                }
            }
            break;
        }

        foreach ($event->getTargets() as $target) {
            $player = $target->getPlayer();
            $session = $this->get($target);
            if ($player === null || $session === null || $session->getWorldState()->world === $player->getWorld()
                || !$target->getHandler() instanceof InGamePacketHandler
            ) {
                continue;
            }
            foreach ($event->getPackets() as $packet) {
                if (($packet instanceof MovePlayerPacket
                        && $packet->mode === MovePlayerPacket::MODE_TELEPORT
                        && $packet->actorRuntimeId === $player->getId())
                    || $packet instanceof NetworkChunkPublisherUpdatePacket
                    || $packet instanceof LevelChunkPacket
                ) {
                    if (!$session->announceWorld()) {
                        $event->cancel();
                    }
                    break;
                }
            }
        }

    }

    public function shutdown(): void
    {
        $sessions = $this->sessions;
        $this->sessions = new WeakMap();
        foreach ($sessions as $session) {
            $session->close(removePermissions: false);
        }
    }
}
