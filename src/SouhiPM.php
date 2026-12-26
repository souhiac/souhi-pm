<?php

/*
 * This file is part of SouhiPM <https://github.com/souhiac/souhi-pm>.
 */

declare(strict_types=1);

namespace souhi\pm;

use LogicException;
use pocketmine\event\EventPriority;
use pocketmine\event\player\PlayerJoinEvent;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\event\server\DataPacketDecodeEvent;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\event\server\DataPacketSendEvent;
use pocketmine\network\mcpe\protocol\PacketPool;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\plugin\PluginBase;
use pocketmine\scheduler\ClosureTask;
use souhi\pm\packet\CustomDataPacket;
use souhi\pm\packet\SouhiPacketPool;
use souhi\pm\session\SouhiSessionManager;

final class SouhiPM extends PluginBase
{
	private SouhiPacketPool $packetPool;
	private SouhiSessionManager $sessions;

	protected function onEnable() : void
	{
		try {
			$this->packetPool = new SouhiPacketPool();
			$this->packetPool->registerAll(PacketPool::getInstance());
		} catch (LogicException $e) {
			$this->getLogger()->error($e->getMessage());
			$this->getServer()->getPluginManager()->disablePlugin($this);
			return;
		}

		$this->sessions = new SouhiSessionManager();
		foreach ($this->getServer()->getOnlinePlayers() as $_ => $player) {
			$this->sessions->onJoin($player);
		}

		$this->registerPacketHandlers();
		$this->getServer()->getPluginManager()->registerEvent(
			PlayerJoinEvent::class,
			function (PlayerJoinEvent $event) : void {
				$this->sessions->onJoin($event->getPlayer());
			},
			EventPriority::LOWEST,
			$this
		);
		$this->getServer()->getPluginManager()->registerEvent(
			PlayerQuitEvent::class,
			function (PlayerQuitEvent $event) : void {
				$this->sessions->onQuit($event->getPlayer());
			},
			EventPriority::NORMAL,
			$this
		);
		$this->getScheduler()->scheduleRepeatingTask(
			new ClosureTask(function () : void {
				$this->sessions->tick();
			}),
			1
		);
		$this->getServer()->getPluginManager()->registerEvent(
			DataPacketSendEvent::class,
			$this->sessions->beforeSend(...),
			EventPriority::NORMAL,
			$this
		);
		$this->getLogger()->info('Registered Souhi internal packets.');
	}

	protected function onDisable() : void
	{
		if (isset($this->sessions)) {
			$this->sessions->shutdown();
		}
	}

	private function registerPacketHandlers() : void
	{
		$this->getServer()->getPluginManager()->registerEvent(
			DataPacketDecodeEvent::class,
			function (DataPacketDecodeEvent $event) : void {
				if ($this->packetPool->isServerbound($event->getPacketId())) {
					$event->uncancel();
				}
			},
			EventPriority::NORMAL,
			$this,
			true
		);
		$this->getServer()->getPluginManager()->registerEvent(
			DataPacketReceiveEvent::class,
			function (DataPacketReceiveEvent $event) : void {
				$packet = $event->getPacket();
				if (!$packet instanceof PlayerAuthInputPacket && !$packet instanceof CustomDataPacket) {
					return;
				}

				$origin = $event->getOrigin();
				$session = $origin->getPlayer() !== null ? $this->sessions->get($origin) : null;
				if ($packet instanceof PlayerAuthInputPacket) {
					if ($session?->isWaitingForWorld()) {
						$event->cancel();
					}

					return;
				}

				$event->cancel();
				if ($session !== null && $this->packetPool->isServerbound($packet->pid())) {
					$packet->handle($session->getIncomingPacketHandler());
				}
			},
			EventPriority::HIGHEST,
			$this
		);
	}
}
