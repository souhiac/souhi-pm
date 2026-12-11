<?php

declare(strict_types=1);

namespace souhi\pm\session;

use Closure;
use pocketmine\network\mcpe\protocol\types\DimensionIds;
use pocketmine\network\mcpe\handler\InGamePacketHandler;
use pocketmine\permission\DefaultPermissions;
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
    private bool $permissionsDirty = true;
    private readonly Closure $permissionRecalculationListener;

    public function __construct(private readonly Player $player)
    {
        $this->worldState = new PlayerWorldState($player->getWorld());
        $this->incomingPacketHandler = new SouhiPacketHandler($this);
        $this->permissionRecalculationListener = function (): void {
            $this->permissionsDirty = true;
        };
        $player->getPermissionRecalculationCallbacks()->add($this->permissionRecalculationListener);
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

    public function isWaitingForWorld(): bool
    {
        return $this->worldState->transitionDeadlineNanos !== null;
    }

    public function tick(): void
    {
        if ($this->permissionsDirty) {
            $this->permissionsDirty = !$this->syncPermissions();
        }
        $this->tickWorld();
        if ($this->player->isConnected()) {
            $this->publishTick();
        }
    }

    public function announceWorld(): bool
    {
        $player = $this->player;
        $state = $this->worldState;
        $location = $player->getLocation();
        $packet = new PlayerChangeWorldPacket();
        $packet->transitionId = $state->transitionId + 1;
        $packet->worldId = $player->getWorld()->getFolderName();
        // Axolotl sends every PocketMine world as the Overworld.
        $packet->dimension = DimensionIds::OVERWORLD;
        $packet->position = $location->asVector3();
        $packet->yaw = $location->yaw;
        $packet->pitch = $location->pitch;
        $networkSession = $player->getNetworkSession();
        if (!$networkSession->sendDataPacket($packet)) {
            return false;
        }

        if ($state->transitionDeadlineNanos === null) {
            $state->previousNoClientPredictions = $player->hasNoClientPredictions();
        }
        $state->world = $player->getWorld();
        $state->transitionId = $packet->transitionId;
        $state->transitionDeadlineNanos = hrtime(true) + self::TRANSITION_TIMEOUT_NANOS;
        $state->inputTick = null;
        $state->lastSnapshotPosition = null;
        $state->forceSnapshot = false;
        $player->setNoClientPredictions();
        return true;
    }


    public function close(bool $removePermissions = true): void
    {
        $player = $this->player;
        $this->release($player, $this->worldState);
        $player->getPermissionRecalculationCallbacks()->remove($this->permissionRecalculationListener);
        $this->permissionsDirty = false;

        $this->lastPermissions = null;
        if ($removePermissions && $player->getNetworkSession()->isConnected()) {
            $this->sendPermissions(
                $player,
                $player->getUniqueId()->toString(),
                PermissionPacket::TYPE_UPDATE,
                []
            );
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


    private function syncPermissions(): bool
    {
        $player = $this->player;
        $uuid = $player->getUniqueId()->toString();
        $permissions = [];
        if ($player->hasPermission(DefaultPermissions::ROOT_OPERATOR) || $player->hasPermission('souhi.admin')) {
            $permissions[] = '*';
        } else {
            foreach ($player->getEffectivePermissions() as $permission) {
                if ($permission->getValue()) {
                    $permissions[] = strtolower($permission->getPermission());
                }
            }
        }
        $permissions = array_values(array_unique($permissions));
        sort($permissions);
        if ($this->lastPermissions === null) {
            if ($this->sendPermissions($player, $uuid, PermissionPacket::TYPE_UPDATE, $permissions)) {
                $this->lastPermissions = $permissions;
                return true;
            }
            return false;
        }

        $previous = $this->lastPermissions;
        $added = array_values(array_diff($permissions, $previous));
        $removed = array_values(array_diff($previous, $permissions));
        $sent = true;
        if ($added !== []) {
            if ($this->sendPermissions($player, $uuid, PermissionPacket::TYPE_ADD, $added)) {
                $previous = array_values(array_unique(array_merge($previous, $added)));
                sort($previous);
                $this->lastPermissions = $previous;
            } else {
                $sent = false;
            }
        }
        if ($removed !== []) {
            if ($this->sendPermissions($player, $uuid, PermissionPacket::TYPE_REMOVE, $removed)) {
                $previous = array_values(array_diff($previous, $removed));
                sort($previous);
                $this->lastPermissions = $previous;
            } else {
                $sent = false;
            }
        }
        return $sent;
    }


    /** @param list<string> $permissions */
    private function sendPermissions(Player $player, string $uuid, int $type, array $permissions): bool
    {
        $chunks = $permissions === [] ? [[]] : array_chunk($permissions, PermissionPacket::MAX_PERMISSIONS);
        foreach ($chunks as $index => $chunk) {
            $packet = new PermissionPacket();
            $packet->uuid = $uuid;
            $packet->type = $type === PermissionPacket::TYPE_UPDATE && $index > 0
                ? PermissionPacket::TYPE_ADD
                : $type;
            $packet->permissions = $chunk;
            if (!$player->getNetworkSession()->sendDataPacket($packet)) {
                return false;
            }
        }
        return true;
    }

}
