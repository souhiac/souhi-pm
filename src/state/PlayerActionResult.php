<?php

/*
 * This file is part of SouhiPM <https://github.com/souhiac/souhi-pm>.
 */

declare(strict_types=1);

namespace souhi\pm\state;

final class PlayerActionResult
{
	public function __construct(
		public readonly int                $actionId,
		public readonly int                $transitionId,
		public readonly ActionResultStatus $status
	) {
	}
}
