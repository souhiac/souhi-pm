<div align="center">

# SouhiPM

**The PocketMine-MP backend for the Souhi network.**

Player actions, permissions, world transitions, and resynchronization travel between Waterdog and PocketMine through dedicated internal packets.

[![CI](https://github.com/souhiac/souhi-pm/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/souhiac/souhi-pm/actions/workflows/ci.yml)
[![Release](https://img.shields.io/github/v/release/souhiac/souhi-pm?display_name=tag&color=7c5cff)](https://github.com/souhiac/souhi-pm/releases)
[![PHP](https://img.shields.io/badge/PHP-%5E8.1-777bb4?logo=php&logoColor=white)](https://www.php.net/)
[![PocketMine API](https://img.shields.io/badge/PocketMine_API-5.51-31a8ff)](https://github.com/pmmp/PocketMine-MP)

<br>

![Packet flow between the client, Waterdog, and PocketMine in SouhiPM](docs/assets/architecture.svg)

</div>

## Role

SouhiPM runs on each PocketMine backend. It receives internal packets that the Souhi proxy has validated, then lets PocketMine execute game behavior using its authoritative state: inventories, entities, worlds, and permissions.

The proxy remains responsible for client traffic and anticheat. Souhi packets stay between the proxy and PocketMine: the proxy consumes them instead of forwarding them to the client, and rejects attempts to inject them from the client. Both sides must use compatible Souhi versions.

## Overview

```mermaid
flowchart LR
    C[Bedrock client] <-->|Native Bedrock packets| W[Waterdog + Souhi]
    W -->|Actions, resync, transitions| P[PocketMine + SouhiPM]
    P -->|Results, permissions, world| W
    W -. consumes internal packets .-> C
```

### One action, native processing

```mermaid
sequenceDiagram
    participant C as Client
    participant W as Waterdog + Souhi
    participant P as PocketMine + SouhiPM
    C->>W: Bedrock movement or interaction
    W->>W: Anticheat validation
    W->>P: Typed ActionPacket
    P->>P: Resolve native entity or inventory
    P-->>W: Action result and PocketMine synchronization
    W-->>C: Native Bedrock packets
```

Attacks and entity interactions are translated into compact actions. PocketMine resolves the entity and calls its normal `Player::attackEntity()` or `Player::interactEntity()` methods with the authoritative held item. Block actions, item use, and item release also go through native handlers. Transactions that contain an inventory prediction keep their original Bedrock format.

## Internal packets

Souhi packet IDs use the free `0x1F8–0x1FF` range in PocketMine's 512-entry pool and stay within Bedrock's 10-bit protocol limit. The proxy and backend must use the same IDs.

| Direction | Packet | Purpose |
|---|---|---|
| Proxy → backend | `ActionPacket` | Hotbar, used hand, attack, interaction, item use, or item release |
| Proxy → backend | `TeleportPacket` | Corrects the authoritative backend position; does not teleport the client |
| Proxy → backend | `PlayerResyncPacket` | Requests native resynchronization of inventory, attributes, player state, blocks, or chunks |
| Proxy → backend | `PlayerWorldReadyPacket` | Completes a world transition after the client acknowledges it |
| Backend → proxy | `PermissionPacket` | Adds, updates, or removes player permissions |
| Backend → proxy | `PlayerChangeWorldPacket` | Announces the world and transition ID |
| Backend → proxy | `PlayerPositionAckPacket` | Publishes a PocketMine position snapshot |
| Backend → proxy | `PlayerActionResultsPacket` | Returns ordered and batched action results |
| Backend ↔ proxy | `PlayerWorldReadyPacket` | Requests readiness and confirms the active transition |

`ActionPacket` groups six payload types into one packet. Each action carries a monotonic ID and the world transition ID; item actions also carry `MAINHAND` or `OFFHAND`. Starting with Bedrock 1.26.70, the session announces `offhand_parity`, and PocketMine applies item use to the corresponding inventory. Results distinguish `APPLIED`, `REJECTED`, `STALE`, and `PROCESSED`; `PROCESSED` means a handler processed the action, not necessarily that the game accepted it.

## World transitions and resynchronization

```mermaid
stateDiagram-v2
    [*] --> Stable
    Stable --> Transition: PlayerChangeWorldPacket
    Transition --> Waiting: destination chunks sent
    Waiting --> Stable: PlayerWorldReady confirmed
    Transition --> Disconnected: backend timeout
    Waiting --> Disconnected: backend timeout
    state "Waiting for client" as Waiting
    state "Disconnected" as Disconnected
```

A transition has an epoch ID. Actions and acknowledgments from an earlier epoch become stale and cannot complete the current transition. During a world change, PocketMine temporarily blocks movement and restores the prediction setting it found beforehand.

Resynchronization requests are bounded: at most 16 block positions and 4 chunk columns per packet. The backend also limits target distance and never generates a chunk to answer a request. Action results are batched up to 128 per packet.

## Installation and development

The PHAR is named **`souhi-pm.phar`**. Install the same version on every PocketMine backend and deploy the matching version of the Souhi proxy.

```sh
composer install
composer build
```

The generated file is `build/souhi-pm.phar`. Available checks:

```sh
composer csfixer-check
composer analyze
composer qa
```

Run `composer csfixer` to apply formatting before making a change.

Codec and backend logic fixtures can be run with Composer's autoloader or the PHAR's autoloader:

```sh
php tests/packet-pool.php "phar:///path/to/PocketMine-MP.phar/vendor/autoload.php"
php tests/backend-actions.php "phar:///path/to/PocketMine-MP.phar/vendor/autoload.php"
php tests/player-resync-codec.php "phar:///path/to/PocketMine-MP.phar/vendor/autoload.php"
```

See [`docs/BUILD.md`](docs/BUILD.md) for CI and release workflows. CI checks formatting, PHPStan, fixtures, and PHAR generation. A release tag must match the `version` in `plugin.yml`.

## Configuration and commands

Edit `plugins/souhi/config.yml`. Enable debug logging with:

```yaml
souhi:
  debug: true
```

Hosted proxies can send privacy-safe player snapshots to the Souhi dashboard. The hosting agent provides `SOUHI_TELEMETRY_URL`, `SOUHI_TELEMETRY_PROXY_ID`, and the proxy-specific `SOUHI_TELEMETRY_TOKEN` environment variables. Standalone installations can set these values under `telemetry` in `config.yml`. Snapshots are sent every 15 seconds by default, configurable from 10 to 60 seconds.

Snapshots include online player UUID, name, current backend, measured ping, Bedrock protocol, device type, connection time, and a small skin-face PNG. Souhi staff are identified through Souhi staff permissions; their proxy connections, disconnections, and backend transfers are queued and retried with snapshots. Player IP addresses are never sent. The dashboard token is separate from Transport-WD's backend secret. If telemetry is unavailable, the plugin retries automatically without blocking player traffic.

| Command | Purpose |
| --- | --- |
| `/souhi` | Show help and version |
| `/souhi alerts [on\|off]` | Toggle staff alerts |
| `/souhi logs <player> [limit]` | View stored player flags |
| `/souhi stats <player>` | View violation statistics |
| `/souhi checks` | List active checks |
| `/souhi reload` | Reload configuration |

## Documentation

- [Packet coverage](docs/packet-coverage.md): inspected packet directions and backend-owned behavior.
- [Anticheat audit](docs/anticheat-audit.md): acknowledgment probe design and limitations.
- [Simulation notes](SIMULATION.md): movement model, trace workflow, and client-validation questions.
- [Remaining-work audit](docs/remaining-work.md): source-checked fixes and open work.
- [Code style](docs/code-style.md): formatting and Java conventions.
- [Agent instructions](agent.md): architecture boundaries and protocol invariants for contributors.

## Java formatting

Run the repository formatter before committing and its check mode during validation:

```bat
scripts\format.bat
scripts\format.bat -Check
```

The project uses Google Java Format through the checked-in script.

## Cloudburst types

The plugin uses Cloudburst's Java 21-compatible API for vanilla `BlockType`, `BlockState`, and `ItemType` handles. Bedrock protocol palettes remain authoritative for runtime IDs and state properties. Versioned Bedrock data supplies hardness and other values missing from the compatible API. Cloudburst's current server implementation targets Java 25 and is not bundled into this Java 21 Waterdog plugin.

## Proxy dashboard telemetry

When `SOUHI_TELEMETRY_URL`, `SOUHI_TELEMETRY_PROXY_ID`, and `SOUHI_TELEMETRY_TOKEN` are provided by the host, Souhi sends an initial snapshot and refreshes it at `telemetry.interval_seconds` (15 seconds by default). Delivery is asynchronous and retries on a later snapshot after failures.

Telemetry is organized under `dev.souhi.telemetry`: collectors provide online player snapshots, JVM and scheduler measurements, existing anticheat timings, and flag counts; `transport` handles HTTP delivery; `skin` encodes only the front head and hat layer as a small PNG; `event` queues staff activity. Staff are identified by the single `souhi.command` permission.

The dashboard reports scheduler TPS as a rolling estimate based on observed Waterdog scheduler intervals. Timings are cumulative since plugin startup and include calls, average, total, maximum duration, calls slower than 50 ms, and parent-child ratios. Packet handling, packet/event/raw checks, player tick work, and movement simulation expose nested subtimings. These measurements are not percentile latency measurements. Player flag rankings are grouped by check/variant and category.

## Compatibility and known limitations

- PHP `^8.1` and PocketMine API `5.51.0` (Axolotl-PM `^5.51`).
- The proxy must recognize the same packet IDs and formats as the backend.
- `PlayerPositionAckPacket` publishes only the current position; the proxy does not use PocketMine's calculated `onGround` value.
- Fixture tests do not emulate a complete Bedrock client. Visual transitions, real chunk acknowledgments, and live gameplay scenarios still need in-game validation.
- PocketMine's native API cannot identify which plugin set the prediction flag to `true`; SouhiPM restores the previous value and respects a plugin that explicitly changes it during a transition.

## Code layout

```text
src/
├── packet/       Packets, pool, codecs, and typed actions
├── handler/      Packet dispatch and backend processing
├── session/      Per-player state, permissions, world, and publishing
└── state/        Action results and transition state
```

---

<div align="center">

**SouhiPM** · a PocketMine backend for Souhi's internal protocol

</div>
