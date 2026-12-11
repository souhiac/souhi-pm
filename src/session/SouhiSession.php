<?php

declare(strict_types=1);

namespace souhi\pm\session;

use pocketmine\network\mcpe\protocol\types\DimensionIds;
use pocketmine\network\mcpe\handler\InGamePacketHandler;
use pocketmine\permission\DefaultPermissions;
use pocketmine\permission\PermissionAttachmentInfo;
use pocketmine\player\Player;
use souhi\pm\handler\SouhiPacketHandler;
use souhi\pm\packet\PlayerChangeWorldPacket;
use souhi\pm\packet\PermissionPacket;
use souhi\pm\packet\PlayerActionResultsPacket;
use souhi\pm\packet\PlayerPositionAckPacket;
use souhi\pm\state\PlayerActionResult;
use souhi\pm\state\PlayerWorldState;

final class SouhiSession
{
    private const TRANSITION_TIMEOUT_NANOS = 20_000_000_000;

    private readonly SouhiPacketHandler $incomingPacketHandler;
    private readonly PlayerWorldState $worldState;
    public int $lastActionId = 0;
    /** @var array{int, int}|null */
    public ?array $hotbarCorrection = null;
    /** @var list<PlayerActionResult> */
    public array $results = [];
    /** @var list<string>|null */
    private ?array $lastPermissions = null;
    private bool $suppressTeleport = false;

    public function __construct(private readonly Player $player)
    {
        $this->worldState = new PlayerWorldState($player->getWorld());
        $this->incomingPacketHandler = new SouhiPacketHandler($this);
    }

    public function getPlayer(): Player
    {
        return $this->player;
    }

    public function getIncomingPacketHandler(): SouhiPacketHandler
    {
        return $this->incomingPacketHandler;
    }

    public function getWorldState(): PlayerWorldState
    {
        return $this->worldState;
    }

    public function isSuppressingTeleport(): bool
    {
        return $this->suppressTeleport;
    }

    public function setSuppressingTeleport(bool $suppress): void
    {
        $this->suppressTeleport = $suppress;
    }

    public function isWaitingForWorld(): bool
    {
        return $this->worldState->transitionDeadlineNanos !== null;
    }

    public function tick(): void
    {
        $this->syncPermissions();
        $this->tickWorld();
        if ($this->player->isConnected()) {
            $this->publishTick();
        }
    }

    public function announceWorld(): bool
    {
        $player = $this->player;
        $state = $this->worldState;
        if ($state->transitionDeadlineNanos === null) {
            $state->previousNoClientPredictions = $player->hasNoClientPredictions();
        }

        $state->world = $player->getWorld();
        ++$state->transitionId;
        $state->transitionDeadlineNanos = hrtime(true) + self::TRANSITION_TIMEOUT_NANOS;
        $state->inputTick = null;
        $state->lastSnapshotPosition = null;
        $state->forceSnapshot = false;
        $player->setNoClientPredictions();

        $location = $player->getLocation();
        $packet = new PlayerChangeWorldPacket();
        $packet->transitionId = $state->transitionId;
        $packet->worldId = $state->world->getFolderName();
        // Axolotl sends every PocketMine world as the Overworld.
        $packet->dimension = DimensionIds::OVERWORLD;
        $packet->position = $location->asVector3();
        $packet->yaw = $location->yaw;
        $packet->pitch = $location->pitch;
        $networkSession = $player->getNetworkSession();
        $networkSession->sendDataPacket($packet);
        return true;
    }


    public function close(bool $removePermissions = true): void
    {
        $player = $this->player;
        $this->release($player, $this->worldState);

        $permissions = $this->lastPermissions;
        $this->lastPermissions = null;
        if ($removePermissions && $permissions !== null && $permissions !== []
            && $player->getNetworkSession()->isConnected()
        ) {
            $this->sendPermissions($player, $player->getUniqueId()->toString(), PermissionPacket::TYPE_REMOVE, $permissions);
        }
    }


    public function publishTick(): void
    {
        $player = $this->player;
        if ($this->results === []) {
            return;
        }

        $session = $player->getNetworkSession();
        $manager = $session->getInvManager();
        if ($manager === null || !$session->getHandler() instanceof InGamePacketHandler) {
            return;
        }

        $manager->flushPendingUpdates();
        $correction = $this->hotbarCorrection;
        $this->hotbarCorrection = null;
        if ($correction !== null && $correction[0] === $this->incomingPacketHandler->getActionTransitionId()) {
            $manager->onClientSelectHotbarSlot($correction[1]);
            $manager->syncSelectedHotbarSlot();
        }
        $packet = new PlayerActionResultsPacket();
        $packet->results = $this->results;
        if (!$session->sendDataPacket($packet)) {
            return;
        }
        $this->results = [];
    }


    public function tickWorld(): void
    {
        $player = $this->player;
        $state = $this->worldState;
        if ($state->world !== $player->getWorld() && !$this->announceWorld()) {
            return;
        }

        if ($state->transitionDeadlineNanos !== null) {
            if (hrtime(true) >= $state->transitionDeadlineNanos) {
                $player->getNetworkSession()->disconnect('Souhi world sync timed out.');
            }
            return;
        }

        $this->sendPositionSnapshot($player, $state);
    }


    public function release(Player $player, PlayerWorldState $state): void
    {
        if ($state->transitionDeadlineNanos === null) {
            return;
        }

        $state->transitionDeadlineNanos = null;
        // Respect an explicit clear by another plugin. PocketMine's flag has no owner,
        // so another plugin setting the same true value cannot be distinguished.
        if ($player->hasNoClientPredictions()) {
            $player->setNoClientPredictions($state->previousNoClientPredictions);
        }
    }


    public function sendPositionSnapshot(Player $player, PlayerWorldState $state): void
    {
        $serverTick = $player->getServer()->getTick();
        if ($state->world !== $player->getWorld()
            || $state->transitionDeadlineNanos !== null
            || $state->inputTick === null
            || $state->lastSnapshotServerTick === $serverTick
            || $player->lastUpdate <= $state->playerUpdateAtInput
        ) {
            return;
        }

        $position = $player->getPosition()->asVector3();
        $onGround = $player->isOnGround();
        if (!$state->forceSnapshot
            && $state->lastSnapshotPosition?->equals($position)
            && $state->lastSnapshotOnGround === $onGround
        ) {
            return;
        }

        // PocketMine exposes the resulting position, but no accepted PlayerAuthInput tick.
        $packet = new PlayerPositionAckPacket();
        $packet->transitionId = $state->transitionId;
        $packet->inputTick = $state->inputTick;
        $packet->position = $position;
        $packet->onGround = $onGround;
        if ($player->getNetworkSession()->sendDataPacket($packet)) {
            $state->forceSnapshot = false;
            $state->lastSnapshotServerTick = $serverTick;
            $state->lastSnapshotPosition = $position;
            $state->lastSnapshotOnGround = $onGround;
        }
    }


    public function syncPermissions(): void
    {
        $player = $this->player;
        $uuid = $player->getUniqueId()->toString();
        $permissions = [];
        if ($player->hasPermission(DefaultPermissions::ROOT_OPERATOR) || $player->hasPermission('souhi.admin')) {
            $permissions[] = '*';
        } else {
            foreach ($player->getEffectivePermissions() as $permission) {
                if ($permission instanceof PermissionAttachmentInfo && $permission->getValue()) {
                    $permissions[] = strtolower($permission->getPermission());
                }
            }
        }
        $permissions = array_values(array_unique($permissions));
        sort($permissions);
        if ($this->lastPermissions === null) {
            if ($this->sendPermissions($player, $uuid, PermissionPacket::TYPE_UPDATE, $permissions)) {
                $this->lastPermissions = $permissions;
            }
            return;
        }

        $previous = $this->lastPermissions;
        $added = array_values(array_diff($permissions, $previous));
        $removed = array_values(array_diff($previous, $permissions));
        if ($added !== [] && $this->sendPermissions($player, $uuid, PermissionPacket::TYPE_ADD, $added)) {
            $previous = array_values(array_unique(array_merge($previous, $added)));
            sort($previous);
            $this->lastPermissions = $previous;
        }
        if ($removed !== [] && $this->sendPermissions($player, $uuid, PermissionPacket::TYPE_REMOVE, $removed)) {
            $previous = array_values(array_diff($previous, $removed));
            sort($previous);
            $this->lastPermissions = $previous;
        }
    }


    private function sendPermissions(Player $player, string $uuid, int $type, array $permissions): bool
    {
        $chunks = $permissions === [] ? [[]] : array_chunk($permissions, 2048);
        foreach ($chunks as $chunk) {
            $packet = new PermissionPacket();
            $packet->uuid = $uuid;
            $packet->type = $type;
            $packet->permissions = $chunk;
            if (!$player->getNetworkSession()->sendDataPacket($packet)) {
                return false;
            }
        }
        return true;
    }

}
