<?php

/*
 * This file is part of SouhiPM <https://github.com/souhiac/souhi-pm>.
 */

declare(strict_types=1);

use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\entity\AttributeMap;
use pocketmine\entity\Entity;
use pocketmine\entity\Human;
use pocketmine\entity\Location;
use pocketmine\inventory\ArmorInventory;
use pocketmine\inventory\PlayerInventory;
use pocketmine\inventory\PlayerOffHandInventory;
use pocketmine\item\VanillaItems;
use pocketmine\network\mcpe\handler\InGamePacketHandler;
use pocketmine\network\mcpe\handler\PacketHandler;
use pocketmine\network\mcpe\InventoryManager;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\NetworkChunkPublisherUpdatePacket;
use pocketmine\network\mcpe\protocol\PacketDecodeException;
use pocketmine\network\mcpe\protocol\PacketPool;
use pocketmine\network\mcpe\protocol\SetTimePacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\StandardEntityEventBroadcaster;
use pocketmine\permission\PermissibleInternal;
use pocketmine\player\Player;
use pocketmine\player\UsedChunkStatus;
use pocketmine\utils\ObjectSet;
use pocketmine\world\format\Chunk;
use pocketmine\world\World;
use Ramsey\Uuid\Uuid;
use souhi\pm\packet\ActionPacket;
use souhi\pm\packet\PlayerActionResultsPacket;
use souhi\pm\packet\PlayerChangeWorldPacket;
use souhi\pm\packet\PlayerResyncPacket;
use souhi\pm\packet\PlayerWorldReadyPacket;
use souhi\pm\packet\ProtocolInfo;
use souhi\pm\session\SouhiSessionManager;
use souhi\pm\state\ActionResultStatus;
use souhi\pm\state\PlayerActionResult;

require __DIR__ . '/bootstrap.php';

function wire(object $packet) : string
{
	$out = new ByteBufferWriter();
	$packet->encode($out);
	return bin2hex($out->getData());
}

$fixtures = [
	[PlayerActionResultsPacket::class, 0x1FF, 'ff0302ac020103ad020100'],
	[PlayerActionResultsPacket::class, 0x1FF, 'ff0301010000'],
	[ActionPacket::class, ProtocolInfo::ACTION_PACKET, 'fa03ac02010003'],
	[ActionPacket::class, ProtocolInfo::ACTION_PACKET, 'fa03ac020101100300'],
	[ActionPacket::class, ProtocolInfo::ACTION_PACKET, 'fa03ac020102100300' . bin2hex(pack('g*', 1, 2, 3))],
	[ActionPacket::class, ProtocolInfo::ACTION_PACKET, 'fa03ac0201030300' . bin2hex(pack('g*', 1, 2, 3, 4, 5, 6))],
	[ActionPacket::class, ProtocolInfo::ACTION_PACKET, 'fa03ac0201030301' . bin2hex(pack('g*', 1, 2, 3, 4, 5, 6))],
	[
		ActionPacket::class,
		ProtocolInfo::ACTION_PACKET,
		'fa03ac020104030005100004' . bin2hex(pack('g*', 1, 2, 3, 4, 5, 6)) . '01',
	],
	[ActionPacket::class, ProtocolInfo::ACTION_PACKET, 'fa03ac020105030000' . bin2hex(pack('g*', 1, 2, 3))],
];

$pool = PacketPool::getInstance();
foreach ($fixtures as $_ => [$class, $id, $fixture]) {
	if ($id !== null && ($pool->getPacketById($id) !== null || $class::NETWORK_ID !== $id)) {
		throw new RuntimeException('Unexpected packet ID for ' . $class);
	}

	$packet = new $class();
	$reader = new ByteBufferReader(hex2bin($fixture));
	$packet->decode($reader);
	if ($reader->getUnreadLength() !== 0 || wire($packet) !== $fixture) {
		throw new RuntimeException('Unexpected wire format for ' . $class);
	}
}

foreach (['ff03018101', 'ff0301010004'] as $_ => $fixture) {
	try {
		(new PlayerActionResultsPacket())->decode(new ByteBufferReader(hex2bin($fixture)));
		throw new RuntimeException('Accepted an invalid action results batch: ' . $fixture);
	} catch (PacketDecodeException) {
	}
}

// The fixture initializes native inventories without starting a server or a network session.
final class ListenerFixturePlayer extends Player
{
	public World $fixtureWorld;

	public function getWorld() : World
	{
		return $this->fixtureWorld;
	}

	public function sendData(?array $targets, ?array $data = null) : void
	{
		// Metadata publication is independent of inventory flushing in this fixture.
	}

	public function __destruct()
	{
	}
}

final class ListenerFixtureWorld extends World
{
	public ?Chunk $sentChunk = null;

	public function getChunk(int $chunkX, int $chunkZ) : ?Chunk
	{
		return $chunkX === 8 && $chunkZ === -5 ? $this->sentChunk : null;
	}

	public function __construct(
		private readonly string $folderName
	) {
	}

	public function getFolderName() : string
	{
		return $this->folderName;
	}
}

$player = (new ReflectionClass(ListenerFixturePlayer::class))->newInstanceWithoutConstructor();
(new ReflectionProperty(Human::class, 'uuid'))->setValue($player, Uuid::uuid4());
(new ReflectionProperty(Entity::class, 'lastUpdate'))->setValue($player, 0);
(new ReflectionProperty(Entity::class, 'attributeMap'))->setValue($player, new AttributeMap());
$permissible = (new ReflectionClass(PermissibleInternal::class))->newInstanceWithoutConstructor();
(new ReflectionProperty(PermissibleInternal::class, 'permissionRecalculationCallbacks'))
	->setValue($permissible, new ObjectSet());
(new ReflectionProperty(Player::class, 'perm'))->setValue($player, $permissible);
foreach ([
	'inventory' => new PlayerInventory($player),
	'armorInventory' => new ArmorInventory($player),
	'offHandInventory' => new PlayerOffHandInventory($player),
] as $property => $inventory) {
	(new ReflectionProperty(Player::class, $property))->setValue($player, $inventory);
}

$player->fixtureWorld = new ListenerFixtureWorld('world-a');
$inventory = $player->getInventory();
echo "Backend action codecs passed\n";

final class PublicationFixtureInventoryManager extends InventoryManager
{
	public ?Closure $onFlush = null;
	public int $flushes = 0;
	public int $syncRequests = 0;

	public function __construct()
	{
	}

	public function requestSyncAll() : void
	{
		++$this->syncRequests;
		parent::requestSyncAll();
	}

	public function flushPendingUpdates() : void
	{
		++$this->flushes;
		$change = $this->onFlush;
		$this->onFlush = null;
		$change?->__invoke();
	}
}

final class PublicationFixtureNetworkSession extends NetworkSession
{
	public ?Closure $onPublication = null;
	public bool $allowSend = true;
	/** @var list<array{int, ClientboundPacket}> */
	public array $sent = [];

	public function __construct(
		private PublicationFixtureInventoryManager $manager,
		private InGamePacketHandler                $activeHandler,
		private Player                             $fixturePlayer
	) {
	}

	public function getInvManager() : ?InventoryManager
	{
		return $this->manager;
	}

	public function getHandler() : ?PacketHandler
	{
		return $this->activeHandler;
	}

	public function getPlayer() : ?Player
	{
		return $this->fixturePlayer;
	}

	public function syncAbilities(Player $for) : void
	{
		// This fixture has no native ability state.
	}

	public function syncAdventureSettings() : void
	{
		// This fixture has no native adventure settings.
	}

	public function sendDataPacket(ClientboundPacket $packet, bool $immediate = false) : bool
	{
		if (!$this->allowSend) {
			return false;
		}

		$change = $this->onPublication;
		$this->onPublication = null;
		$change?->__invoke();
		$this->sent[] = [$this->manager->flushes, clone $packet];
		return true;
	}
}

$manager = new PublicationFixtureInventoryManager();
$activeHandler = (new ReflectionClass(InGamePacketHandler::class))->newInstanceWithoutConstructor();
$network = new PublicationFixtureNetworkSession($manager, $activeHandler, $player);
(new ReflectionProperty(NetworkSession::class, 'entityEventBroadcaster'))->setValue(
	$network,
	(new ReflectionClass(StandardEntityEventBroadcaster::class))->newInstanceWithoutConstructor()
);
(new ReflectionProperty(Player::class, 'networkSession'))->setValue($player, $network);
$sessions = new SouhiSessionManager();
$ordinary = new PlayerActionResultsPacket();
$sessions->beforeSend(new pocketmine\event\server\DataPacketSendEvent([$network], [$ordinary]));
$early = $sessions->get($network) ?? throw new RuntimeException('Pre-join send did not initialize a session');
$sessions->onJoin($player);
if ($sessions->get($network) !== $early) {
	throw new RuntimeException('Join replaced a pre-join session');
}

$session = $sessions->get($network) ?? throw new RuntimeException('Missing Souhi session');
$server = (new ReflectionClass(pocketmine\Server::class))->newInstanceWithoutConstructor();
(new ReflectionProperty(Entity::class, 'server'))->setValue($player, $server);
$location = new ReflectionProperty(Entity::class, 'location');
$location->setValue($player, new Location(0, 64, 0, $player->fixtureWorld, 0, 0));
$worldState = $session->getWorldState();
$worldState->forceSnapshot = true;
$network->allowSend = false;
$session->tickWorld();
if (!$worldState->forceSnapshot || $worldState->lastSnapshotPosition !== null) {
	throw new RuntimeException('Failed position sample was consumed');
}

$network->allowSend = true;
$session->tickWorld();
$session->tickWorld();
if (count($network->sent) !== 1 || $worldState->forceSnapshot) {
	throw new RuntimeException('Forced sample was lost or duplicated');
}

(new ReflectionProperty(pocketmine\Server::class, 'tickCounter'))->setValue($server, 1);
(new ReflectionProperty(Entity::class, 'lastUpdate'))->setValue($player, 1);
$session->tickWorld();
if (count($network->sent) !== 1) {
	throw new RuntimeException('Stationary player produced a duplicate sample');
}

$location->setValue($player, new Location(1, 64, 0, $player->fixtureWorld, 0, 0));
$session->tickWorld();
if (count($network->sent) !== 2 || $worldState->lastSnapshotPosition?->x !== 1.0) {
	throw new RuntimeException('Movement after an unchanged sample was lost');
}

$network->sent = [];
$state = $session;
$state->results[] = new PlayerActionResult(12, 0, ActionResultStatus::APPLIED);
$state->results[] = new PlayerActionResult(13, 1, ActionResultStatus::STALE);
$publish = new ReflectionMethod($session, 'publishTick');

$manager->onFlush = static fn() => $inventory->setItem(1, VanillaItems::PAPER());
$publish->invoke($session);
if (count($network->sent) !== 1
	|| $network->sent[0][0] !== 1
	|| !$network->sent[0][1] instanceof PlayerActionResultsPacket
	|| array_map(static fn(PlayerActionResult $result) : int => $result->actionId, $network->sent[0][1]->results) !== [12, 13]
	|| $state->results !== []
) {
	throw new RuntimeException('Action result batch was not published in order');
}

$publish->invoke($session);
if (count($network->sent) !== 1 || $manager->flushes !== 1) {
	throw new RuntimeException('An idle tick produced a redundant action result batch');
}

$state->results[] = new PlayerActionResult(14, 1, ActionResultStatus::PROCESSED);
$network->onPublication = static fn() => $inventory->setItem(3, VanillaItems::PAPER());
$publish->invoke($session);
if (count($network->sent) !== 2
	|| !$network->sent[1][1] instanceof PlayerActionResultsPacket
	|| $network->sent[1][1]->results[0]->actionId !== 14
	|| $state->results !== []
) {
	throw new RuntimeException('The latest action result was not published after native inventory updates');
}

$world = new ListenerFixtureWorld('world-b');
$player->fixtureWorld = $world;
(new ReflectionProperty(Entity::class, 'location'))->setValue(
	$player,
	new Location(1, 64, 1, $world, 90, 0)
);
$publisherUpdate = NetworkChunkPublisherUpdatePacket::create(new BlockPosition(1, 64, 1), 128, []);
$cancelledPublisherEvent = new pocketmine\event\server\DataPacketSendEvent([$network], [$publisherUpdate]);
$cancelledPublisherEvent->cancel();
$sentBeforeCancelledPublisher = count($network->sent);
$sessions->beforeSend($cancelledPublisherEvent);
if (count($network->sent) !== $sentBeforeCancelledPublisher
	|| $session->getWorldState()->world === $world
) {
	throw new RuntimeException('A cancelled packet announced a world transition');
}

$network->allowSend = false;
$failedAnnouncementEvent = new pocketmine\event\server\DataPacketSendEvent([$network], [$publisherUpdate]);
$sessions->beforeSend($failedAnnouncementEvent);
if (!$failedAnnouncementEvent->isCancelled()
	|| $session->getWorldState()->world === $world
) {
	throw new RuntimeException('A failed world announcement allowed the publisher update through');
}

$network->allowSend = true;

$publisherEvent = new pocketmine\event\server\DataPacketSendEvent([$network], [$ordinary, $publisherUpdate]);
$sessions->beforeSend($publisherEvent);
if ($publisherEvent->isCancelled()
	|| $session->getWorldState()->world !== $world
	|| !$network->sent[array_key_last($network->sent)][1] instanceof PlayerChangeWorldPacket
) {
	throw new RuntimeException('A publisher update did not announce the world transition first');
}

$handler = $session->getIncomingPacketHandler();
$worldReady = new PlayerWorldReadyPacket();
$worldReady->transitionId = $session->getWorldState()->transitionId + 1;
$worldReady->acknowledged = false;
$sentBeforeStaleWorldReady = count($network->sent);
if (!$handler->handlePlayerWorldReady($worldReady) || count($network->sent) !== $sentBeforeStaleWorldReady) {
	throw new RuntimeException('A stale world-ready packet changed transition state');
}

$worldState = $session->getWorldState();
$worldReady->transitionId = $worldState->transitionId;
$flushesBeforeReady = $manager->flushes;
$sentBeforeReady = count($network->sent);
if (!$handler->handlePlayerWorldReady($worldReady)
	|| $manager->syncRequests !== 1
	|| count($network->sent) !== $sentBeforeReady + 1
	|| $network->sent[$sentBeforeReady][0] !== $flushesBeforeReady + 1
	|| !$network->sent[$sentBeforeReady][1] instanceof PlayerWorldReadyPacket
	|| !$network->sent[$sentBeforeReady][1]->acknowledged
	|| $network->sent[$sentBeforeReady][1]->transitionId !== $worldReady->transitionId
	|| $worldState->transitionDeadlineNanos !== null
	|| $player->hasNoClientPredictions()
) {
	throw new RuntimeException('An active world transition was confirmed before the inventory flush or was not released');
}
if (!$handler->handlePlayerWorldReady($worldReady)
	|| count($network->sent) !== $sentBeforeReady + 2
	|| !$network->sent[$sentBeforeReady + 1][1] instanceof PlayerWorldReadyPacket
	|| $manager->syncRequests !== 1
	|| $manager->flushes !== $flushesBeforeReady + 1
) {
	throw new RuntimeException('A repeated world-ready request did not retry just the confirmation');
}

$moveToWorld = static function (string $name) use ($player, $session) : void {
	$world = new ListenerFixtureWorld($name);
	$player->fixtureWorld = $world;
	(new ReflectionProperty(Entity::class, 'location'))->setValue($player, new Location(1, 64, 1, $world, 90, 0));
	if (!$session->announceWorld()) {
		throw new RuntimeException('Could not announce the fixture world');
	}
};
$moveToWorld('world-c');
$worldReady->transitionId = $worldState->transitionId;
$sentBeforeReentrantReady = count($network->sent);
$manager->onFlush = static fn() => $moveToWorld('world-d');
if (!$handler->handlePlayerWorldReady($worldReady)
	|| count($network->sent) !== $sentBeforeReentrantReady + 1
	|| !$network->sent[$sentBeforeReentrantReady][1] instanceof PlayerChangeWorldPacket
	|| $worldState->transitionId !== $worldReady->transitionId + 1
	|| $worldState->transitionDeadlineNanos === null
	|| !$player->hasNoClientPredictions()
) {
	throw new RuntimeException('A world change during the inventory flush confirmed or released the wrong transition');
}

$worldReady->transitionId = $worldState->transitionId;
$network->onPublication = static fn() => $moveToWorld('world-e');
if (!$handler->handlePlayerWorldReady($worldReady)
	|| $worldState->transitionId !== $worldReady->transitionId + 1
	|| $worldState->transitionDeadlineNanos === null
	|| !$player->hasNoClientPredictions()
) {
	throw new RuntimeException('A world change during confirmation publication released the new transition');
}

$invalidResync = new PlayerResyncPacket();
$invalidResync->flags = 0;
$invalidResync->transitionId = $session->getWorldState()->transitionId;
$invalidResync->blockPositions = [];
$invalidResync->chunkPositions = [];
if ($handler->handlePlayerResync($invalidResync)) {
	throw new RuntimeException('An empty resync request was accepted');
}

$world = new ListenerFixtureWorld('world-f');
$player->fixtureWorld = $world;
$location->setValue($player, new Location(1, 64, 1, $world, 90, 0));
$world->sentChunk = new Chunk([], true);
(new ReflectionProperty(Player::class, 'usedChunks'))->setValue($player, [World::chunkHash(8, -5) => UsedChunkStatus::SENT, World::chunkHash(2, 1) => UsedChunkStatus::REQUESTED_SENDING]);
$beforeTime = count($network->sent);
$time = new pocketmine\event\server\DataPacketSendEvent([$network], [SetTimePacket::create(100)]);
$sessions->beforeSend($time);
$sessions->beforeSend($publisherEvent);
if ($time->isCancelled() || count($network->sent) !== $beforeTime + 1
	|| !$network->sent[$beforeTime][1] instanceof PlayerChangeWorldPacket
	|| $network->sent[$beforeTime][1]->worldId !== 'world-f'
	|| $player->getUsedChunkStatus(8, -5) !== UsedChunkStatus::NEEDED
	|| $player->getUsedChunkStatus(2, 1) !== UsedChunkStatus::REQUESTED_SENDING
) {
	throw new RuntimeException('World entry did not announce once and requeue only previously sent terrain');
}

$previousId = $worldState->transitionId;
$player->fixtureWorld = new ListenerFixtureWorld('world-g');
$network->onPublication = static function () use ($player, $session, $location) : void {
	$player->fixtureWorld = new ListenerFixtureWorld('world-h');
	$location->setValue($player, new Location(5, 64, 5, $player->fixtureWorld, 0, 0));
	if ($session->announceWorld()) {
		throw new RuntimeException('An overlapping announcement reused an in-flight transition ID');
	}
};
if ($session->announceWorld()) {
	throw new RuntimeException('An obsolete transition was allowed to publish terrain');
}

$session->tickWorld();
if (!$worldState->matches($previousId + 2, $player->fixtureWorld)
	|| $network->sent[array_key_last($network->sent)][1]->worldId !== 'world-h'
) {
	throw new RuntimeException('The final destination did not receive a fresh transition ID');
}

$sessions->onQuit($player);

echo "Reentrant inventory publication and batched action result fixtures passed\n";
