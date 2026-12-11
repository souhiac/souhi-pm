<?php

declare(strict_types=1);

namespace souhi\pm\handler;

use pocketmine\entity\Entity;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\network\FilterNoisyPacketException;
use pocketmine\network\mcpe\handler\InGamePacketHandler;
use pocketmine\network\mcpe\handler\PacketHandler;
use pocketmine\network\mcpe\protocol\InventoryTransactionPacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\inventory\HandSlot;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStackWrapper;
use pocketmine\network\mcpe\protocol\types\inventory\PredictedResult;
use pocketmine\network\mcpe\protocol\types\inventory\ReleaseItemTransactionData;
use pocketmine\network\mcpe\protocol\types\inventory\TransactionData;
use pocketmine\network\mcpe\protocol\types\inventory\TriggerType;
use pocketmine\network\mcpe\protocol\types\inventory\UseItemTransactionData;
use pocketmine\permission\DefaultPermissions;
use pocketmine\permission\PermissionAttachmentInfo;
use pocketmine\player\Player;
use ReflectionMethod;
use pocketmine\player\UsedChunkStatus;
use pocketmine\world\format\Chunk;
use pocketmine\world\World;
use souhi\pm\packet\action\Action;
use souhi\pm\packet\action\AttackAction;
use souhi\pm\packet\action\HotbarAction;
use souhi\pm\packet\action\InteractBlockAction;
use souhi\pm\packet\action\InteractEntityAction;
use souhi\pm\packet\action\ReleaseItemAction;
use souhi\pm\packet\action\UseItemAction;
use souhi\pm\packet\ActionPacket;
use souhi\pm\packet\PermissionPacket;
use souhi\pm\packet\PlayerActionResultsPacket;
use souhi\pm\packet\PlayerChangeWorldPacket;
use souhi\pm\packet\PlayerPositionAckPacket;
use souhi\pm\packet\PlayerResyncPacket;
use souhi\pm\packet\PlayerWorldReadyPacket;
use souhi\pm\packet\TeleportPacket;
use souhi\pm\session\SouhiSession;
use souhi\pm\state\ActionResultStatus;
use souhi\pm\state\PlayerActionResult;
use souhi\pm\state\PlayerWorldState;

final class SouhiPacketHandler extends PacketHandler
{
    private const RESYNC_COOLDOWN_TICKS = 10;
    private const MAX_BLOCK_RESYNC_DISTANCE_SQUARED = 64 ** 2;
    private const MAX_CHUNK_RESYNC_DISTANCE = 4;
    private const SURVIVAL_REACH = 7;
    private const CREATIVE_REACH = 13;

    private readonly PlayerWorldState $worldState;

    public function __construct(private readonly SouhiSession $session)
    {
        $player = $session->getPlayer();
        $this->worldState = $session->getWorldState();
    }



    public function handleTeleport(TeleportPacket $packet): bool
    {
        $player = $this->session->getPlayer();
        // PM has no public accepted-movement setter. Use its entity position update path without
        // invoking Player::teleport(), which resets unrelated interaction and movement state.
        $setPositionAndRotation = new ReflectionMethod(Entity::class, 'setPositionAndRotation');
        if (!$setPositionAndRotation->invoke($player, $packet->position, $packet->yaw, $packet->pitch)) {
            return true;
        }
        $player->onGround = $packet->onGround;
        return true;
    }

    public function handleAction(ActionPacket $packet): bool
    {
        $player = $this->session->getPlayer();
        $action = $packet->action;
        if ($packet->actionId <= 0 || $packet->transitionId < 0
            || !$player->getNetworkSession()->getHandler() instanceof InGamePacketHandler
        ) {
            return false;
        }

        if ($packet->actionId <= $this->session->lastActionId) {
            $this->finish($player, $packet, $action, ActionResultStatus::REJECTED);
            return true;
        }

        $this->session->lastActionId = $packet->actionId;
        if ($packet->transitionId !== $this->getActionTransitionId()
        ) {
            $this->finish($player, $packet, $action, ActionResultStatus::STALE);
            return true;
        }

        try {
            $handled = match (true) {
                $action instanceof HotbarAction => $this->handleHotbar($action),
                $action instanceof AttackAction => $this->handleAttack($action),
                $action instanceof InteractEntityAction => $this->handleInteractEntity($action),
                $action instanceof UseItemAction => $this->handleUseItem($action),
                $action instanceof InteractBlockAction => $this->handleInteractBlock($action),
                $action instanceof ReleaseItemAction => $this->handleReleaseItem($action),
                default => false,
            };
        } catch (FilterNoisyPacketException) {
            $handled = false;
        }

        $status = match (true) {
            !$handled => ActionResultStatus::REJECTED,
            $action instanceof HotbarAction,
            $action instanceof AttackAction => ActionResultStatus::APPLIED,
            default => ActionResultStatus::PROCESSED,
        };
        $this->finish($player, $packet, $action, $status);
        return true;
    }

    public function handleHotbar(HotbarAction $action): bool
    {
        $player = $this->session->getPlayer();
        if (!$player->getInventory()->isHotbarSlot($action->slot)) {
            return false;
        }
        $player->getNetworkSession()->getInvManager()?->onClientSelectHotbarSlot($action->slot);
        return $player->selectHotbarSlot($action->slot);
    }

    public function handleAttack(AttackAction $action): bool
    {
        $player = $this->session->getPlayer();
        if ($action->hotbarSlot !== -1 && !$player->selectHotbarSlot($action->hotbarSlot)) {
            return false;
        }

        $target = $player->getWorld()->getEntity($action->runtimeEntityId);
        return $target instanceof Entity && !$target->isFlaggedForDespawn() && $player->attackEntity($target);
    }

    public function handleInteractEntity(InteractEntityAction $action): bool
    {
        $player = $this->session->getPlayer();
        if ($action->hotbarSlot !== -1 && !$player->selectHotbarSlot($action->hotbarSlot)) {
            return false;
        }

        $target = $player->getWorld()->getEntity($action->runtimeEntityId);
        if (!$target instanceof Entity || $target->isFlaggedForDespawn()) {
            return false;
        }

        // The entity's return value does not describe effects of the held item.
        $player->interactEntity($target, $action->clickPosition);
        return true;
    }

    public function handleUseItem(UseItemAction $action): bool
    {
        $player = $this->session->getPlayer();
        if (!$player->selectHotbarSlot($action->hotbarSlot)) {
            return false;
        }

        $itemInHand = ItemStackWrapper::legacy($player->getNetworkSession()->getTypeConverter()->coreItemStackToNet(
            $player->getInventory()->getItem($action->hotbarSlot)
        ));
        return $this->handleTransaction($player, UseItemTransactionData::new(
            [],
            UseItemTransactionData::ACTION_CLICK_AIR,
            TriggerType::UNKNOWN,
            new BlockPosition(0, 0, 0),
            Facing::DOWN,
            $action->hotbarSlot,
            HandSlot::MAINHAND,
            $itemInHand,
            $action->playerPosition,
            $action->clickPosition,
            0,
            PredictedResult::FAILURE,
            0
        ));
    }

    public function handleInteractBlock(InteractBlockAction $action): bool
    {
        $player = $this->session->getPlayer();
        if (!$player->selectHotbarSlot($action->hotbarSlot)) {
            return false;
        }

        $itemInHand = ItemStackWrapper::legacy($player->getNetworkSession()->getTypeConverter()->coreItemStackToNet(
            $player->getInventory()->getItem($action->hotbarSlot)
        ));
        return $this->handleTransaction($player, UseItemTransactionData::new(
            [],
            UseItemTransactionData::ACTION_CLICK_BLOCK,
            TriggerType::UNKNOWN,
            $action->blockPosition,
            $action->blockFace,
            $action->hotbarSlot,
            HandSlot::MAINHAND,
            $itemInHand,
            $action->playerPosition,
            $action->clickPosition,
            0,
            $action->predictedResult,
            0
        ));
    }

    public function handleReleaseItem(ReleaseItemAction $action): bool
    {
        $player = $this->session->getPlayer();
        if (!$player->selectHotbarSlot($action->hotbarSlot)) {
            return false;
        }

        $itemInHand = ItemStackWrapper::legacy($player->getNetworkSession()->getTypeConverter()->coreItemStackToNet(
            $player->getInventory()->getItem($action->hotbarSlot)
        ));
        return $this->handleTransaction($player, ReleaseItemTransactionData::new(
            [],
            $action->actionType,
            $action->hotbarSlot,
            $itemInHand,
            $action->headPosition,
            HandSlot::MAINHAND
        ));
    }

    private function finish(
        Player $player,
        ActionPacket $packet,
        Action $action,
        ActionResultStatus $status
    ): void {
        $session = $player->getNetworkSession();
        $correction = $status === ActionResultStatus::REJECTED || $status === ActionResultStatus::STALE;
        if ($correction) {
            if ($this->requiresInventorySync($action)) {
                $session->getInvManager()?->requestSyncAll();
            }
            $currentEpoch = $packet->transitionId === $this->getActionTransitionId();
            if ($currentEpoch && $action instanceof HotbarAction
                && $player->getInventory()->isHotbarSlot($action->slot)) {
                $this->session->hotbarCorrection = [$packet->transitionId, $action->slot];
            }
            if ($currentEpoch && $action instanceof InteractBlockAction) {
                $position = $action->blockPosition;
                $this->resyncBlockColumns($player, new Vector3($position->getX(), $position->getY(), $position->getZ()));
            }
        }

        if (count($this->session->results) >= PlayerActionResultsPacket::MAX_RESULTS) {
            $session->disconnect('Souhi action result backlog exceeded.');
            return;
        }

        $this->session->results[] = new PlayerActionResult($packet->actionId, $packet->transitionId, $status);
    }

    private function requiresInventorySync(Action $action): bool
    {
        return $action instanceof UseItemAction
            || $action instanceof InteractBlockAction
            || $action instanceof ReleaseItemAction;
    }

    private function resyncBlockColumns(Player $player, Vector3 $position): void
    {
        $reach = $player->isCreative() ? self::CREATIVE_REACH : self::SURVIVAL_REACH;
        if (!$player->canInteract($position->add(0.5, 0.5, 0.5), $reach)) {
            return;
        }

        $world = $player->getWorld();
        $columns = [];
        foreach ([$position, ...$position->sidesArray()] as $block) {
            $x = $block->getFloorX() >> 4;
            $z = $block->getFloorZ() >> 4;
            $columns[World::chunkHash($x, $z)] = [$x, $z];
        }
        foreach ($columns as [$x, $z]) {
            if ($player->getUsedChunkStatus($x, $z) === UsedChunkStatus::SENT
                && ($chunk = $world->getChunk($x, $z)) !== null
            ) {
                $player->onChunkChanged($x, $z, $chunk);
            }
        }
    }

    private function handleTransaction(Player $player, TransactionData $transaction): bool
    {
        $session = $player->getNetworkSession();
        $handler = $session->getHandler();
        if (!$handler instanceof InGamePacketHandler) {
            return false;
        }

        try {
            return $handler->handleInventoryTransaction(InventoryTransactionPacket::create(0, null, $transaction));
        } finally {
            $session->getInvManager()?->setCurrentItemStackRequestId(null);
        }
    }

    public function getActionTransitionId(): ?int
    {
        $player = $this->session->getPlayer();
        $state = $this->worldState;
        if ($state->transitionDeadlineNanos !== null || $state->world !== $player->getWorld()) {
            return null;
        }

        return $state->transitionId;
    }

    public function handlePlayerWorldReady(PlayerWorldReadyPacket $packet): bool
    {
        $player = $this->session->getPlayer();
        if ($packet->acknowledged || $packet->transitionId <= 0
            || !$player->getNetworkSession()->getHandler() instanceof InGamePacketHandler) {
            return false;
        }

        $state = $this->worldState;
        if ($state->transitionId !== $packet->transitionId
            || $state->world !== $player->getWorld()
        ) {
            return true;
        }

        if ($state->transitionId === $packet->transitionId && $state->world === $player->getWorld()) {
            if ($state->transitionDeadlineNanos !== null) {
                $this->syncState($player, $state, PlayerResyncPacket::ALL);
            }
            $confirmation = new PlayerWorldReadyPacket();
            $confirmation->transitionId = $packet->transitionId;
            $confirmation->acknowledged = true;
            if ($player->getNetworkSession()->sendDataPacket($confirmation)) {
                $this->session->release($player, $state);
            }
        }

        return true;
    }

    public function observeInput(PlayerAuthInputPacket $packet): void
    {
        $player = $this->session->getPlayer();
        $state = $this->worldState;
        if ($state->world !== $player->getWorld() || $state->transitionDeadlineNanos !== null) {
            return;
        }

        $tick = $packet->getTick();
        $position = $packet->getPosition();
        if ($tick < 0
            || ($state->inputTick !== null && $tick <= $state->inputTick)
            || !is_finite($position->x) || !is_finite($position->y) || !is_finite($position->z)
            || !is_finite($packet->getYaw()) || !is_finite($packet->getPitch())
            || !is_finite($packet->getHeadYaw())
        ) {
            return;
        }

        // Report the earlier observation before this packet can move the player.
        $this->session->sendPositionSnapshot($player, $state);
        $state->inputTick = $tick;
        $state->playerUpdateAtInput = $player->lastUpdate;
    }



    public function handlePlayerResync(PlayerResyncPacket $packet): bool
    {
        $player = $this->session->getPlayer();
        if (!$packet->hasValidPayload()
            || !$player->getNetworkSession()->getHandler() instanceof InGamePacketHandler) {
            return false;
        }

        $state = $this->worldState;
        $tick = $player->getServer()->getTick();
        if ($state->world !== $player->getWorld()
            || $state->transitionId !== $packet->transitionId
            || $state->transitionDeadlineNanos !== null
            || ($state->lastResyncServerTick !== null
                && $tick - $state->lastResyncServerTick < self::RESYNC_COOLDOWN_TICKS)
        ) {
            return true;
        }

        $world = $state->world;
        $state->lastResyncServerTick = $tick;
        $this->syncState($player, $state, $packet->flags);
        $targets = $this->resolveWorldResyncTargets($player, $world, $packet);
        [$blocks, $columns] = $targets;
        if ($blocks !== []) {
            $session = $player->getNetworkSession();
            if ($player->getWorld() !== $world || $state->transitionId !== $packet->transitionId) {
                return true;
            }
            foreach ($world->createBlockUpdatePackets($blocks) as $update) {
                if ($player->getWorld() !== $world || $state->transitionId !== $packet->transitionId) {
                    return true;
                }
                $session->sendDataPacket($update);
            }
        }

        if ($player->getWorld() !== $world || $state->transitionId !== $packet->transitionId) {
            return true;
        }
        foreach ($columns as [$x, $z, $chunk]) {
            // The native resend also carries secondary block layers.
            $player->onChunkChanged($x, $z, $chunk);
        }

        return true;
    }

    /**
     * @return array{list<Vector3>, list<array{int, int, Chunk}>}
     */
    private function resolveWorldResyncTargets(
        Player $player,
        World $world,
        PlayerResyncPacket $packet
    ): array {
        $origin = $player->getPosition();
        $originChunkX = $origin->getFloorX() >> Chunk::COORD_BIT_SIZE;
        $originChunkZ = $origin->getFloorZ() >> Chunk::COORD_BIT_SIZE;
        $positions = [];
        foreach ($packet->chunkPositions as [$x, $z]) {
            $positions[World::chunkHash($x, $z)] = [$x, $z];
        }

        $blockCandidates = [];
        $chunkCandidates = [];
        foreach ($packet->blockPositions as $block) {
            $x = $block->getX();
            $y = $block->getY();
            $z = $block->getZ();
            $position = new Vector3($x, $y, $z);
            if (!$world->isInWorld($x, $y, $z)
                || $position->distanceSquared($origin) > self::MAX_BLOCK_RESYNC_DISTANCE_SQUARED
            ) {
                continue;
            }
            $blockCandidates[World::blockHash($x, $y, $z)] = $position;
            $chunkX = $x >> Chunk::COORD_BIT_SIZE;
            $chunkZ = $z >> Chunk::COORD_BIT_SIZE;
            $chunkCandidates[World::chunkHash($chunkX, $chunkZ)] = [$chunkX, $chunkZ];
        }

        $columns = [];
        $validColumnHashes = [];
        foreach (array_merge(array_values($positions), array_values($chunkCandidates)) as [$x, $z]) {
            $positions[World::chunkHash($x, $z)] = [$x, $z];
        }
        foreach ($positions as [$x, $z]) {
            $dx = $x - $originChunkX;
            $dz = $z - $originChunkZ;
            if (max(abs($dx), abs($dz)) > self::MAX_CHUNK_RESYNC_DISTANCE
                || $dx * $dx + $dz * $dz > self::MAX_CHUNK_RESYNC_DISTANCE ** 2
                || $player->getUsedChunkStatus($x, $z) !== UsedChunkStatus::SENT
            ) {
                continue;
            }
            $chunk = $world->getChunk($x, $z);
            if ($chunk === null) {
                continue;
            }
            $columns[] = [$x, $z, $chunk];
            $validColumnHashes[World::chunkHash($x, $z)] = true;
            if (count($columns) >= PlayerResyncPacket::MAX_CHUNKS) {
                break;
            }
        }

        $blocks = array_filter(
            $blockCandidates,
            static fn(Vector3 $block): bool => isset(
                $validColumnHashes[World::chunkHash(
                    $block->getFloorX() >> Chunk::COORD_BIT_SIZE,
                    $block->getFloorZ() >> Chunk::COORD_BIT_SIZE
                )]
            )
        );
        return [array_values($blocks), $columns];
    }

    private function syncState(Player $player, PlayerWorldState $state, int $flags): void
    {
        $session = $player->getNetworkSession();
        if (($flags & PlayerResyncPacket::INVENTORY) !== 0) {
            $session->getInvManager()?->requestSyncAll();
        }
        if (($flags & PlayerResyncPacket::ATTRIBUTES) !== 0) {
            $session->getEntityEventBroadcaster()->syncAttributes(
                [$session],
                $player,
                $player->getAttributeMap()->getAll()
            );
        }
        if (($flags & PlayerResyncPacket::PLAYER_STATE) !== 0) {
            $player->sendData([$player]);
            $session->syncAbilities($player);
            $session->syncAdventureSettings();
            $state->forceSnapshot = true;
        }
    }







    /** @param list<string> $permissions */


}
