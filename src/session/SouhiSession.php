<?php

/*
 * This file is part of SouhiPM <https://github.com/souhiac/souhi-pm>.
 */

declare(strict_types=1);

namespace souhi\pm\session;

use Closure;
use pocketmine\network\mcpe\handler\InGamePacketHandler;
use pocketmine\network\mcpe\protocol\types\DimensionIds;
use pocketmine\permission\DefaultPermissions;
use pocketmine\player\Player;
use pocketmine\player\UsedChunkStatus;
use pocketmine\world\World;
use souhi\pm\handler\SouhiPacketHandler;
use souhi\pm\packet\PermissionPacket;
use souhi\pm\packet\PlayerActionResultsPacket;
use souhi\pm\packet\PlayerChangeWorldPacket;
use souhi\pm\packet\PlayerPositionAckPacket;
use souhi\pm\state\PlayerActionResult;
use souhi\pm\state\PlayerWorldState;
use function array_chunk;
use function array_diff;
use function array_merge;
use function array_unique;
use function array_values;
use function hrtime;
use function sort;
use function strtolower;

final class SouhiSession
{
	private const TRANSITION_TIMEOUT_NANOS = 20_000_000_000;

	private readonly SouhiPacketHandler $incomingPacketHandler;
	private readonly PlayerWorldState $worldState;
	private bool $announcingWorld = false;
	public int $lastActionId = 0;
	/** @var array{int, int}|null */
	public ?array $hotbarCorrection = null;
	/** @var list<PlayerActionResult> */
	public array $results = [];
	/** @var list<string>|null */
	private ?array $lastPermissions = null;
	private bool $permissionsDirty = true;
	private readonly Closure $permissionRecalculationListener;

	public function __construct(
		private readonly Player $player,
	) {
		$this->worldState = new PlayerWorldState($player->getWorld());
		$this->incomingPacketHandler = new SouhiPacketHandler($this);
		$this->permissionRecalculationListener = function () : void {
			$this->permissionsDirty = true;
		};
		$player->getPermissionRecalculationCallbacks()->add($this->permissionRecalculationListener);
	}

	public function getPlayer() : Player
	{
		return $this->player;
	}

	public function getIncomingPacketHandler() : SouhiPacketHandler
	{
		return $this->incomingPacketHandler;
	}

	public function getWorldState() : PlayerWorldState
	{
		return $this->worldState;
	}

	public function isWaitingForWorld() : bool
	{
		return $this->worldState->transitionDeadlineNanos !== null;
	}

	public function tick() : void
	{
		if ($this->permissionsDirty) {
			$this->permissionsDirty = !$this->syncPermissions();
		}

		$this->tickWorld();
		if ($this->results !== [] && $this->player->isConnected()) {
			$this->publishTick();
		}
	}

	public function announceWorld() : bool
	{
		if ($this->announcingWorld) {
			return false;
		}

		$player = $this->player;
		$state = $this->worldState;
		$location = $player->getLocation();
		$world = $player->getWorld();
		$packet = new PlayerChangeWorldPacket();
		$packet->transitionId = $state->transitionId + 1;
		$packet->worldId = $world->getFolderName();
		// Axolotl sends every PocketMine world as the Overworld.
		$packet->dimension = DimensionIds::OVERWORLD;
		$packet->position = $location->asVector3();
		$packet->yaw = $location->yaw;
		$packet->pitch = $location->pitch;
		$networkSession = $player->getNetworkSession();
		$this->announcingWorld = true;
		try {
			if (!$networkSession->sendDataPacket($packet)) {
				return false;
			}
		} finally {
			$this->announcingWorld = false;
		}

		// A send listener may teleport the player again. The proxy already consumed
		// this ID, so the next tick must announce the new world with a fresh one.
		$state->world = $world;
		$state->transitionId = $packet->transitionId;
		if ($player->getWorld() !== $world) {
			return false;
		}
		if ($state->transitionDeadlineNanos === null) {
			$state->previousNoClientPredictions = $player->hasNoClientPredictions();
		}

		$state->transitionDeadlineNanos = hrtime(true) + self::TRANSITION_TIMEOUT_NANOS;
		$state->playerUpdateAtSnapshot = $player->lastUpdate;
		$state->lastSnapshotServerTick = null;
		$state->lastSnapshotPosition = null;
		$state->forceSnapshot = false;
		// Compressed columns bypass DataPacketSendEvent. A late announcement clears them
		// at the proxy, so let the native send queue restore the entire active view.
		foreach ($player->getUsedChunks() as $hash => $status) {
			if ($status !== UsedChunkStatus::SENT) {
				continue;
			}

			World::getXZ($hash, $x, $z);
			$chunk = $world->getChunk($x, $z);
			if ($chunk !== null) {
				$player->onChunkChanged($x, $z, $chunk);
			}
		}

		$player->setNoClientPredictions();
		return true;
	}

	public function close(bool $removePermissions = true) : void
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

	public function publishTick() : void
	{
		$player = $this->player;
		if (empty($this->results)) {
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

	public function tickWorld() : void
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

	public function release(Player $player, PlayerWorldState $state, ?int $confirmedTransitionId = null) : void
	{
		if ($state->transitionDeadlineNanos === null) {
			return;
		}
		// A send listener may have started another transition during confirmation.
		// Closing the session always restores predictions, even after a world switch.
		if ($confirmedTransitionId !== null && !$state->matches($confirmedTransitionId, $player->getWorld())) {
			return;
		}

		$state->transitionDeadlineNanos = null;
		// Respect an explicit clear by another plugin. PocketMine's flag has no owner,
		// so another plugin setting the same true value cannot be distinguished.
		if ($player->hasNoClientPredictions()) {
			$player->setNoClientPredictions($state->previousNoClientPredictions);
		}
	}

	public function sendPositionSnapshot(Player $player, PlayerWorldState $state) : void
	{
		$serverTick = $player->getServer()->getTick();
		if ($state->world !== $player->getWorld()
			|| $state->transitionDeadlineNanos !== null
			|| $state->lastSnapshotServerTick === $serverTick
			|| (!$state->forceSnapshot && $player->lastUpdate <= $state->playerUpdateAtSnapshot)
		) {
			return;
		}

		$position = $player->getPosition();
		if (!$state->forceSnapshot && $state->lastSnapshotPosition?->equals($position)) {
			return;
		}

		// This is a backend position sample, not a movement or ground-state receipt.
		$packet = new PlayerPositionAckPacket();
		$packet->transitionId = $state->transitionId;
		$sample = $position->asVector3();
		$packet->position = $sample;
		if ($player->getNetworkSession()->sendDataPacket($packet)) {
			$state->forceSnapshot = false;
			$state->lastSnapshotServerTick = $serverTick;
			$state->lastSnapshotPosition = $sample;
			$state->playerUpdateAtSnapshot = $player->lastUpdate;
		}
	}

	private function syncPermissions() : bool
	{
		$player = $this->player;
		$permissions = [];
		if ($player->hasPermission(DefaultPermissions::ROOT_OPERATOR) || $player->hasPermission('souhi.admin')) {
			$permissions[] = '*';
		} else {
			foreach ($player->getEffectivePermissions() as $_ => $permission) {
				if ($permission->getValue()) {
					$permissions[] = strtolower($permission->getPermission());
				}
			}
		}

		$permissions = array_values(array_unique($permissions));
		sort($permissions);
		if ($permissions === $this->lastPermissions) {
			return true;
		}

		$uuid = $player->getUniqueId()->toString();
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
		if (!empty($added)) {
			if ($this->sendPermissions($player, $uuid, PermissionPacket::TYPE_ADD, $added)) {
				$previous = array_values(array_unique(array_merge($previous, $added)));
				sort($previous);
				$this->lastPermissions = $previous;
			} else {
				$sent = false;
			}
		}

		if (!empty($removed)) {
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
	private function sendPermissions(Player $player, string $uuid, int $type, array $permissions) : bool
	{
		$chunks = empty($permissions) ? [[]] : array_chunk($permissions, PermissionPacket::MAX_PERMISSIONS);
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
