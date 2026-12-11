<?php

/*
 * This file is part of SouhiPM <https://github.com/souhiac/souhi-pm>.
 */

declare(strict_types=1);

namespace souhi\pm\packet;

/**
 * Custom Bedrock packet IDs shared by SouhiPM and the Souhi proxy.
 */
final class ProtocolInfo
{
	// Axolotl-PM uses a 512-entry packet pool and Bedrock IDs are masked to 10 bits.
	public const PERMISSIONS_PACKET = 0x1F8;
	public const TELEPORT_PACKET = 0x1F9;
	public const ACTION_PACKET = 0x1FA;
	public const PLAYER_CHANGE_WORLD_PACKET = 0x1FB;
	public const PLAYER_WORLD_READY_PACKET = 0x1FC;
	public const PLAYER_POSITION_ACK_PACKET = 0x1FD;
	public const PLAYER_RESYNC_PACKET = 0x1FE;
	public const PLAYER_ACTION_RESULTS_PACKET = 0x1FF;
}
