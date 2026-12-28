<?php

/*
 * This file is part of SouhiPM <https://github.com/souhiac/souhi-pm>.
 */

declare(strict_types=1);

namespace souhi\pm\session;

use pocketmine\event\server\DataPacketSendEvent;
use pocketmine\network\mcpe\handler\InGamePacketHandler;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\LevelChunkPacket;
use pocketmine\network\mcpe\protocol\MovePlayerPacket;
use pocketmine\network\mcpe\protocol\NetworkChunkPublisherUpdatePacket;
use pocketmine\network\mcpe\protocol\SetTimePacket;
use pocketmine\network\mcpe\protocol\SubChunkPacket;
use pocketmine\player\Player;
use WeakMap;
use function array_key_first;
use function count;

final class SouhiSessionManager
{
	/** @var WeakMap<NetworkSession, SouhiSession> */
	private WeakMap $sessions;

	public function __construct()
	{
		$this->sessions = new WeakMap();
	}

	public function onJoin(Player $player) : void
	{
		$this->getOrCreate($player);
	}

	public function onQuit(Player $player) : void
	{
		$networkSession = $player->getNetworkSession();
		$session = $this->get($networkSession);
		unset($this->sessions[$networkSession]);
		$session?->close();
	}

	public function get(NetworkSession $networkSession) : ?SouhiSession
	{
		return $this->sessions[$networkSession] ?? null;
	}

	public function tick() : void
	{
		foreach ($this->sessions as $_ => $session) {
			$session->tick();
		}
	}

	public function beforeSend(DataPacketSendEvent $event) : void
	{
		if ($event->isCancelled()) {
			return;
		}

		$packets = $event->getPackets();
		if (count($packets) === 1) {
			$packet = $packets[array_key_first($packets)];
			if (!$this->canStartWorld($packet)) {
				// Pre-join sends can initialize a session before PlayerJoinEvent.
				foreach ($event->getTargets() as $_ => $target) {
					if (!isset($this->sessions[$target]) && ($player = $target->getPlayer()) !== null) {
						$this->getOrCreate($player);
					}
				}

				return;
			}
		}

		foreach ($event->getTargets() as $_ => $target) {
			$player = $target->getPlayer();
			if ($player === null) {
				continue;
			}

			$session = $this->getOrCreate($player);
			if ($session->getWorldState()->world === $player->getWorld()
				|| !$target->getHandler() instanceof InGamePacketHandler
			) {
				continue;
			}

			foreach ($packets as $_ => $packet) {
				if ($this->canStartWorld($packet)
					&& (!$packet instanceof MovePlayerPacket || $packet->actorRuntimeId === $player->getId())
				) {
					if (!$session->announceWorld()) {
						$event->cancel();
					}

					break;
				}
			}
		}
	}

	private function canStartWorld(ClientboundPacket $packet) : bool
	{
		// NetworkSession::onEnterWorld sends time after the old chunk queue is cleared.
		return $packet instanceof SetTimePacket
			|| $packet instanceof NetworkChunkPublisherUpdatePacket
			|| $packet instanceof LevelChunkPacket
			|| $packet instanceof SubChunkPacket
			|| ($packet instanceof MovePlayerPacket && $packet->mode === MovePlayerPacket::MODE_TELEPORT);
	}

	public function shutdown() : void
	{
		$sessions = $this->sessions;
		$this->sessions = new WeakMap();
		foreach ($sessions as $_ => $session) {
			$session->close();
		}
	}

	private function getOrCreate(Player $player) : SouhiSession
	{
		$networkSession = $player->getNetworkSession();
		return $this->sessions[$networkSession] ??= new SouhiSession($player);
	}
}
