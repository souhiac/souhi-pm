<?php

/*
 * This file is part of SouhiPM <https://github.com/souhiac/souhi-pm>.
 */

declare(strict_types=1);

namespace souhi\pm\handler;

use pocketmine\entity\Entity;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\network\FilterNoisyPacketException;
use pocketmine\network\mcpe\handler\InGamePacketHandler;
use pocketmine\network\mcpe\handler\PacketHandler;
use pocketmine\network\mcpe\protocol\InventoryTransactionPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\inventory\HandSlot;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStackWrapper;
use pocketmine\network\mcpe\protocol\types\inventory\PredictedResult;
use pocketmine\network\mcpe\protocol\types\inventory\ReleaseItemTransactionData;
use pocketmine\network\mcpe\protocol\types\inventory\TransactionData;
use pocketmine\network\mcpe\protocol\types\inventory\TriggerType;
use pocketmine\network\mcpe\protocol\types\inventory\UseItemOnEntityTransactionData;
use pocketmine\network\mcpe\protocol\types\inventory\UseItemTransactionData;
use pocketmine\player\Player;
use pocketmine\player\UsedChunkStatus;
use pocketmine\world\format\Chunk;
use pocketmine\world\World;
use ReflectionMethod;
use souhi\pm\packet\action\Action;
use souhi\pm\packet\action\AttackAction;
use souhi\pm\packet\action\HotbarAction;
use souhi\pm\packet\action\InteractBlockAction;
use souhi\pm\packet\action\InteractEntityAction;
use souhi\pm\packet\action\ReleaseItemAction;
use souhi\pm\packet\action\UseItemAction;
use souhi\pm\packet\ActionPacket;
use souhi\pm\packet\PlayerActionResultsPacket;
use souhi\pm\packet\PlayerResyncPacket;
use souhi\pm\packet\PlayerWorldReadyPacket;
use souhi\pm\packet\TeleportPacket;
use souhi\pm\session\SouhiSession;
use souhi\pm\state\ActionResultStatus;
use souhi\pm\state\PlayerActionResult;
use souhi\pm\state\PlayerWorldState;
use function array_filter;
use function array_merge;
use function array_values;
use function count;

final class SouhiPacketHandler extends PacketHandler
{
	private const RESYNC_COOLDOWN_TICKS = 10;
	private const MAX_BLOCK_RESYNC_DISTANCE_SQUARED = 64 ** 2;
	private const MAX_CHUNK_RESYNC_DISTANCE = 4;
	private const SURVIVAL_REACH = 7;
	private const CREATIVE_REACH = 13;

	private static ?ReflectionMethod $setPositionAndRotation = null;

	private readonly PlayerWorldState $worldState;

	public function __construct(
		private readonly SouhiSession $session,
	) {
		$this->worldState = $session->getWorldState();
	}

	public function handleTeleport(TeleportPacket $packet) : bool
	{
		$player = $this->session->getPlayer();
		// PM has no public accepted-movement setter. Use its entity position update path without
		// invoking Player::teleport(), which resets unrelated interaction and movement state.
		$setPositionAndRotation = self::$setPositionAndRotation ??= new ReflectionMethod(
			Entity::class,
			'setPositionAndRotation'
		);
		if (!$setPositionAndRotation->invoke($player, $packet->position, $packet->yaw, $packet->pitch)) {
			return true;
		}

		$player->onGround = $packet->onGround;
		return true;
	}

	public function handleAction(ActionPacket $packet) : bool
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

	public function handleHotbar(HotbarAction $action) : bool
	{
		$player = $this->session->getPlayer();
		if (!$player->getInventory()->isHotbarSlot($action->slot)) {
			return false;
		}

		$player->getNetworkSession()->getInvManager()?->onClientSelectHotbarSlot($action->slot);
		return $player->selectHotbarSlot($action->slot);
	}

	public function handleAttack(AttackAction $action) : bool
	{
		$player = $this->session->getPlayer();
		if (!$this->selectActionHand($player, $action->hotbarSlot, $action->hand)) {
			return false;
		}

		return $this->handleTransaction($player, UseItemOnEntityTransactionData::new(
			[],
			$action->runtimeEntityId,
			UseItemOnEntityTransactionData::ACTION_ATTACK,
			$action->hotbarSlot,
			$action->hand,
			$this->itemInHand($player, $action->hotbarSlot, $action->hand),
			$player->getPosition()->asVector3(),
			$player->getPosition()->asVector3()
		));
	}

	public function handleInteractEntity(InteractEntityAction $action) : bool
	{
		$player = $this->session->getPlayer();
		if (!$this->selectActionHand($player, $action->hotbarSlot, $action->hand)) {
			return false;
		}

		return $this->handleTransaction($player, UseItemOnEntityTransactionData::new(
			[],
			$action->runtimeEntityId,
			UseItemOnEntityTransactionData::ACTION_INTERACT,
			$action->hotbarSlot,
			$action->hand,
			$this->itemInHand($player, $action->hotbarSlot, $action->hand),
			$player->getPosition()->asVector3(),
			$action->clickPosition
		));
	}

	public function handleUseItem(UseItemAction $action) : bool
	{
		$player = $this->session->getPlayer();
		if (!$this->selectActionHand($player, $action->hotbarSlot, $action->hand)) {
			return false;
		}

		$itemInHand = $this->itemInHand($player, $action->hotbarSlot, $action->hand);
		return $this->handleTransaction($player, UseItemTransactionData::new(
			[],
			UseItemTransactionData::ACTION_CLICK_AIR,
			TriggerType::UNKNOWN,
			new BlockPosition(0, 0, 0),
			Facing::DOWN,
			$action->hotbarSlot,
			$action->hand,
			$itemInHand,
			$action->playerPosition,
			$action->clickPosition,
			0,
			PredictedResult::FAILURE,
			0
		));
	}

	public function handleInteractBlock(InteractBlockAction $action) : bool
	{
		$player = $this->session->getPlayer();
		if (!$this->selectActionHand($player, $action->hotbarSlot, $action->hand)) {
			return false;
		}

		$itemInHand = $this->itemInHand($player, $action->hotbarSlot, $action->hand);
		return $this->handleTransaction($player, UseItemTransactionData::new(
			[],
			UseItemTransactionData::ACTION_CLICK_BLOCK,
			TriggerType::UNKNOWN,
			$action->blockPosition,
			$action->blockFace,
			$action->hotbarSlot,
			$action->hand,
			$itemInHand,
			$action->playerPosition,
			$action->clickPosition,
			0,
			$action->predictedResult,
			0
		));
	}

	public function handleReleaseItem(ReleaseItemAction $action) : bool
	{
		$player = $this->session->getPlayer();
		if (!$this->selectActionHand($player, $action->hotbarSlot, $action->hand)) {
			return false;
		}

		$itemInHand = $this->itemInHand($player, $action->hotbarSlot, $action->hand);
		return $this->handleTransaction($player, ReleaseItemTransactionData::new(
			[],
			$action->actionType,
			$action->hotbarSlot,
			$itemInHand,
			$action->headPosition,
			$action->hand
		));
	}

	private function selectActionHand(Player $player, int $hotbarSlot, HandSlot $hand) : bool
	{
		return match ($hand) {
			HandSlot::MAINHAND => $hotbarSlot === -1 || $player->selectHotbarSlot($hotbarSlot),
			HandSlot::OFFHAND => true,
		};
	}

	private function itemInHand(Player $player, int $hotbarSlot, HandSlot $hand) : ItemStackWrapper
	{
		$inventory = $hand === HandSlot::OFFHAND
			? $player->getOffHandInventory()
			: $player->getInventory();
		$slot = $hand === HandSlot::OFFHAND
			? 0
			: ($hotbarSlot === -1 ? $player->getInventory()->getHeldItemIndex() : $hotbarSlot);

		return ItemStackWrapper::legacy($player->getNetworkSession()->getTypeConverter()->coreItemStackToNet(
			$inventory->getItem($slot)
		));
	}

	private function finish(
		Player             $player,
		ActionPacket       $packet,
		Action             $action,
		ActionResultStatus $status
	) : void {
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

	private function requiresInventorySync(Action $action) : bool
	{
		return $action instanceof UseItemAction
			|| $action instanceof InteractBlockAction
			|| $action instanceof ReleaseItemAction;
	}

	private function resyncBlockColumns(Player $player, Vector3 $position) : void
	{
		$reach = $player->isCreative() ? self::CREATIVE_REACH : self::SURVIVAL_REACH;
		if (!$player->canInteract($position->add(0.5, 0.5, 0.5), $reach)) {
			return;
		}

		$world = $player->getWorld();
		$columns = [];
		foreach ([$position, ...$position->sidesArray()] as $_ => $block) {
			$x = $block->getFloorX() >> 4;
			$z = $block->getFloorZ() >> 4;
			$columns[World::chunkHash($x, $z)] = [$x, $z];
		}

		foreach ($columns as $_ => [$x, $z]) {
			if ($player->getUsedChunkStatus($x, $z) === UsedChunkStatus::SENT
				&& ($chunk = $world->getChunk($x, $z)) !== null
			) {
				$player->onChunkChanged($x, $z, $chunk);
			}
		}
	}

	private function handleTransaction(Player $player, TransactionData $transaction) : bool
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

	public function getActionTransitionId() : ?int
	{
		$player = $this->session->getPlayer();
		$state = $this->worldState;
		if ($state->transitionDeadlineNanos !== null || $state->world !== $player->getWorld()) {
			return null;
		}

		return $state->transitionId;
	}

	public function handlePlayerWorldReady(PlayerWorldReadyPacket $packet) : bool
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
		if ($state->transitionDeadlineNanos !== null) {
			$this->syncState($player, $state, PlayerResyncPacket::ALL);
		}

		$confirmation = new PlayerWorldReadyPacket();
		$confirmation->transitionId = $packet->transitionId;
		$confirmation->acknowledged = true;
		if ($player->getNetworkSession()->sendDataPacket($confirmation)) {
			$this->session->release($player, $state);
		}

		return true;
	}

	public function handlePlayerResync(PlayerResyncPacket $packet) : bool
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
		) {
			return true;
		}

		$transitioning = $state->transitionDeadlineNanos !== null;
		$flags = $packet->flags;
		if ($transitioning) {
			// Inventory synchronization is independent of the world barrier. In particular, the
			// client can finish initializing before it acknowledges the new world; don't lose its
			// request for the authoritative inventory while waiting for that acknowledgment.
			$flags &= PlayerResyncPacket::INVENTORY;
			if ($flags === 0) {
				return true;
			}
		}

		$inventoryFlags = $flags & (PlayerResyncPacket::INVENTORY
			| PlayerResyncPacket::ATTRIBUTES
			| PlayerResyncPacket::PLAYER_STATE);
		$chunkFlags = $flags & PlayerResyncPacket::CHUNKS;
		if ($inventoryFlags !== 0
			&& $state->lastInventoryResyncServerTick !== null
			&& $tick - $state->lastInventoryResyncServerTick < self::RESYNC_COOLDOWN_TICKS
		) {
			$flags &= ~(PlayerResyncPacket::INVENTORY
				| PlayerResyncPacket::ATTRIBUTES
				| PlayerResyncPacket::PLAYER_STATE);
		}
		if ($chunkFlags !== 0
			&& $state->lastWorldResyncServerTick !== null
			&& $tick - $state->lastWorldResyncServerTick < self::RESYNC_COOLDOWN_TICKS
		) {
			$flags &= ~PlayerResyncPacket::CHUNKS;
		}
		if ($flags === 0) {
			return true;
		}

		$world = $state->world;
		if ($inventoryFlags !== 0 && ($flags & ($inventoryFlags)) !== 0) {
			$state->lastInventoryResyncServerTick = $tick;
		}
		if (($flags & PlayerResyncPacket::CHUNKS) !== 0) {
			$state->lastWorldResyncServerTick = $tick;
		}
		$this->syncState($player, $state, $flags);
		if ($transitioning) {
			return true;
		}
		if (($flags & (PlayerResyncPacket::BLOCKS | PlayerResyncPacket::CHUNKS)) === 0) {
			return true;
		}

		$targets = $this->resolveWorldResyncTargets($player, $world, $packet);
		[$blocks, $columns] = $targets;
		if (!empty($blocks)) {
			$session = $player->getNetworkSession();
			$origin = $player->getPosition();
			if ($player->getWorld() !== $world || $state->transitionId !== $packet->transitionId) {
				return true;
			}

			$nearbyBlocks = [];
			foreach ($blocks as $_ => $block) {
				foreach ([$block, ...$block->sidesArray()] as $nearbyBlock) {
					$x = $nearbyBlock->getFloorX();
					$y = $nearbyBlock->getFloorY();
					$z = $nearbyBlock->getFloorZ();
					if (!$world->isInWorld($x, $y, $z)
						|| $nearbyBlock->distanceSquared($origin) > self::MAX_BLOCK_RESYNC_DISTANCE_SQUARED
					) {
						continue;
					}

					$nearbyBlocks[World::blockHash(
						$x,
						$y,
						$z
					)] = $nearbyBlock;
				}
			}

			foreach ($world->createBlockUpdatePackets(array_values($nearbyBlocks)) as $_ => $update) {
				if ($player->getWorld() !== $world || $state->transitionId !== $packet->transitionId) {
					return true;
				}

				$session->sendDataPacket($update);
			}
		}

		if ($player->getWorld() !== $world || $state->transitionId !== $packet->transitionId) {
			return true;
		}

		foreach ($columns as $_ => [$x, $z, $chunk]) {
			// The native resend also carries secondary block layers.
			$player->onChunkChanged($x, $z, $chunk);
		}

		return true;
	}

	/**
	 * @return array{list<Vector3>, list<array{int, int, Chunk}>}
	 */
	private function resolveWorldResyncTargets(
		Player             $player,
		World              $world,
		PlayerResyncPacket $packet
	) : array {
		$origin = $player->getPosition();
		$originChunkX = $origin->getFloorX() >> Chunk::COORD_BIT_SIZE;
		$originChunkZ = $origin->getFloorZ() >> Chunk::COORD_BIT_SIZE;
		$positions = [];
		foreach ($packet->chunkPositions as $_ => [$x, $z]) {
			$positions[World::chunkHash($x, $z)] = [$x, $z];
		}

		$blocks = [];
		foreach ($packet->blockPositions as $_ => $block) {
			$x = $block->getX();
			$y = $block->getY();
			$z = $block->getZ();
			$position = new Vector3($x, $y, $z);
			$chunkX = $x >> Chunk::COORD_BIT_SIZE;
			$chunkZ = $z >> Chunk::COORD_BIT_SIZE;
			if (!$world->isInWorld($x, $y, $z)
				|| $position->distanceSquared($origin) > self::MAX_BLOCK_RESYNC_DISTANCE_SQUARED
				|| $player->getUsedChunkStatus($chunkX, $chunkZ) !== UsedChunkStatus::SENT
			) {
				continue;
			}

			$blocks[World::blockHash($x, $y, $z)] = $position;
		}

		$columns = [];
		foreach ($positions as $_ => [$x, $z]) {
			$dx = $x - $originChunkX;
			$dz = $z - $originChunkZ;
			if ($dx * $dx + $dz * $dz > self::MAX_CHUNK_RESYNC_DISTANCE ** 2
				|| $player->getUsedChunkStatus($x, $z) !== UsedChunkStatus::SENT
			) {
				continue;
			}

			$chunk = $world->getChunk($x, $z);
			if ($chunk === null) {
				continue;
			}

			$columns[] = [$x, $z, $chunk];
			if (count($columns) >= PlayerResyncPacket::MAX_CHUNKS) {
				break;
			}
		}

		return [array_values($blocks), $columns];
	}

	private function syncState(Player $player, PlayerWorldState $state, int $flags) : void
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
}
