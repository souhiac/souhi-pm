<?php

declare(strict_types=1);

namespace souhi\pm\state;

use pocketmine\math\Vector3;
use pocketmine\world\World;

final class PlayerWorldState
{
    public int $transitionId = 0;
    public ?int $transitionDeadlineNanos = null;
    public bool $previousNoClientPredictions = false;

    public ?int $inputTick = null;
    public int $playerUpdateAtInput = 0;
    public ?int $lastSnapshotServerTick = null;
    public ?Vector3 $lastSnapshotPosition = null;
    public bool $lastSnapshotOnGround = false;
    public bool $forceSnapshot = false;
    public ?int $lastResyncServerTick = null;

    public function __construct(public World $world) {}
}
