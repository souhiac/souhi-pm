# SouhiPM

PocketMine backend endpoint for Souhi's internal Bedrock packets. Permission actions travel from PocketMine to Waterdog; `TeleportPacket` position corrections travel from the proxy to PocketMine. The proxy consumes both packets before client forwarding, so the Bedrock client cannot receive or inject them.

The permission packet carries an action (`ADD`, `UPDATE` or `REMOVE`) and an array of granted permission names. Waterdog applies those changes directly to its player permission system; `*` maps to its admin flag. Console senders are unrestricted. Souhi validates each client `MobEquipmentPacket` and translates valid hotbar changes to the custom `ActionPacket` with a `HotbarAction`. Client-originated `PlayerHotbarPacket` and custom gameplay packets are rejected by the proxy.

Entity attacks and interactions are also reduced at the proxy: validated `InventoryTransactionPacket`s become `ActionPacket`s carrying an `AttackAction` (runtime entity ID and hotbar slot) or `InteractEntityAction` (those fields plus the click position). PocketMine resolves the entity and invokes its normal `Player::attackEntity()` or `Player::interactEntity()` method using its authoritative held item. The original inventory transaction and its item/action arrays are never forwarded for these entity actions. These custom packets are proxy-to-backend only; the proxy must cancel any client-originated custom packet. For a correction greater than PocketMine's 15-block movement limit, `TeleportPacket` updates PocketMine's authoritative player position. PocketMine's resulting teleport-mode `MovePlayerPacket` is suppressed, so that packet corrects backend state without teleporting the client.

All internal packets extend `CustomDataPacket` and retain PocketMine's `ServerboundPacket` or `ClientboundPacket` direction marker. Souhi consumes every custom packet at the proxy boundary. SouhiPM routes incoming serverbound custom packets through a `SouhiSession` attached to the player. The session keeps its own `SouhiPacketHandler` and calls `$packet->handle($handler)`. Each packet dispatches to a typed method, which validates serverbound packets and rejects clientbound packets received on the backend. An `ActionPacket` carries an action sequence and world-transition ID.

## Setup

Compact hotbar, entity and item actions carry a monotone action ID and the world-transition ID. PocketMine returns action results after processing them; inventory synchronization uses PocketMine's normal packet flow.

`PlayerActionResultsPacket` groups up to 128 ordered results. Results distinguish `APPLIED`, `REJECTED`, `STALE` and `PROCESSED`: native handlers sometimes report only that an action was handled, so `PROCESSED` does not claim gameplay success.

Breaking actions remain grouped in the native `PlayerAuthInputPacket` after proxy validation, alongside movement and inventory payloads in their original order. There is no separate break packet or reconstruction layer. Gameplay packets use the transport's existing batching. Resync requests are deduplicated and combined at the next proxy tick before consuming the cooldown. Pending actions are bounded and expire, and client injection of all internal packets remains blocked.

`PlayerResyncPacket` additionally supports up to 16 block positions and four loaded, already-sent chunk columns in the current world epoch. Blocks outside the proxy's known view are refreshed through the ordinary masked chunk path. PocketMine bounds target distance and the union of affected columns, and never generates a chunk for a resync request.

World changes are announced with `PlayerChangeWorldPacket` before new-world teleports or chunk traffic, including changes between two Overworld worlds. Souhi clears the previous view with visual-only empty chunks, invalidates the old view epoch, and waits for real destination sections to be acknowledged and for the client to arrive. It then requests `PlayerWorldReadyPacket` (`acknowledged=false`). PocketMine releases its temporary movement barrier, requests native inventory/attribute/player-state synchronization, and echoes `acknowledged=true`. Souhi releases its own barrier only for that exact active transition. Stalled transitions disconnect after 15 seconds at the proxy or 20 seconds at the backend.

`PlayerPositionAckPacket` reports the backend position after a player update, correlated with its last observed input tick. PocketMine does not expose an exact movement-acceptance receipt; the tick must not be used as proof that an input was accepted. Souhi compares the snapshot with the position it forwarded for that tick, checks its world epoch and freshness, and requests a backend correction only when needed. `PlayerResyncPacket` requests native inventory, attribute or player-state synchronization through a bitmask. These packets, including ready confirmations, are consumed by the proxy and rejected at the client boundary.

The temporary backend freeze restores the previous no-client-predictions flag. A plugin explicitly clearing that flag during a transition is respected; the native boolean API cannot distinguish multiple plugins setting it to true. Rendering of empty columns and live transitions still require validation with a Bedrock client. The proxy refuses a transition exceeding 4,096 old columns before sending a partial cleanup.

Hotbar selection, entity actions, standalone item use, block interaction and release share one `ActionPacket` network ID. Its type field selects `HotbarAction`, `AttackAction`, `InteractEntityAction`, `UseItemAction`, `InteractBlockAction` or `ReleaseItemAction`. The backend reconstructs held items from inventory and uses PocketMine's native transaction handler. Drops remain native `InventoryTransactionPacket`s so PocketMine handles its built-in drop flow. Transactions with inventory prediction actions or legacy request metadata retain their native format; `ItemStackRequestPacket` is unchanged.

The proxy validates drops against its inventory mirror, then forwards the original native transaction to PocketMine for authoritative processing. Client `InteractPacket.MOUSEOVER` is consumed by Souhi after target tracking.

Souhi custom packets use the reserved high ID range `0x7F00` through `0x7F07`, separated from vanilla Bedrock packet IDs so new protocol packets do not shift or collide with them. The IDs are defined in `ProtocolInfo.php` and `PacketId.java`; SouhiPM and the proxy must use matching builds. Plugins observing raw `InventoryTransactionPacket` receive events will instead observe custom packets for compacted actions; native gameplay and transaction events still run.

Install `souhi-pm.phar` on each PocketMine backend and deploy the matching Souhi build on the Waterdog proxy. See [docs/BUILD.md](docs/BUILD.md) for build, quality-check and release workflows.

Run the backend fixtures with the project's vendor autoloader or the one in an Axolotl-PM PHAR:

```sh
php tests/backend-actions.php "phar:///path/to/PocketMine-MP.phar/vendor/autoload.php"
php tests/player-resync-codec.php "phar:///path/to/PocketMine-MP.phar/vendor/autoload.php"
```
