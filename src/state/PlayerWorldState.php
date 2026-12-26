<?php

/*
 * This file is part of SouhiPM <https://github.com/souhiac/souhi-pm>.
 */

declare(strict_types=1);

namespace souhi\pm\state;

use pocketmine\math\Vector3;
use pocketmine\world\World;

final class PlayerWorldState
{
	public int $transitionId = 0;
	public ?int $transitionDeadlineNanos = null;
	public bool $previousNoClientPredictions = false;

	public int $playerUpdateAtSnapshot = 0;
	public ?int $lastSnapshotServerTick = null;
	public ?Vector3 $lastSnapshotPosition = null;
	public bool $forceSnapshot = false;

	public function __construct(
		public World $world,
	) {
	}

	public function matches(int $transitionId, World $world) : bool
	{
		return $this->transitionId === $transitionId && $this->world === $world;
	}
}
