<?php

declare(strict_types=1);

namespace souhi\pm\packet;

/** Custom Bedrock packet IDs shared by SouhiPM and the Souhi proxy. */
final class ProtocolInfo
{
    // Keep custom packets away from the growing vanilla packet ID range.
    public const PERMISSIONS_PACKET = 0x7F00;
    public const TELEPORT_PACKET = 0x7F01;
    public const ACTION_PACKET = 0x7F02;
    public const PLAYER_CHANGE_WORLD_PACKET = 0x7F03;
    public const PLAYER_WORLD_READY_PACKET = 0x7F04;
    public const PLAYER_POSITION_ACK_PACKET = 0x7F05;
    public const PLAYER_RESYNC_PACKET = 0x7F06;
    public const PLAYER_ACTION_RESULTS_PACKET = 0x7F07;
}
