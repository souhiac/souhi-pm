<?php

/*
 * This file is part of SouhiPM <https://github.com/souhiac/souhi-pm>.
 */

declare(strict_types=1);

namespace souhi\pm\packet\action;

use pmmp\encoding\Byte;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\serializer\CommonTypes;
use pocketmine\network\mcpe\protocol\types\inventory\HandSlot;

final class InteractEntityAction extends Action
{
	public const ID = 2;

	public function __construct(
		public readonly int      $runtimeEntityId,
		public readonly int      $hotbarSlot,
		public readonly HandSlot $hand,
		public readonly Vector3  $clickPosition
	) {
	}

	public static function decodePayload(ByteBufferReader $in) : static
	{
		return new self(
			CommonTypes::getActorRuntimeId($in),
			Byte::readSigned($in),
			CommonTypes::readHandSlot($in),
			CommonTypes::getVector3($in)
		);
	}

	public function encodePayload(ByteBufferWriter $out) : void
	{
		CommonTypes::putActorRuntimeId($out, $this->runtimeEntityId);
		Byte::writeSigned($out, $this->hotbarSlot);
		CommonTypes::writeHandSlot($out, $this->hand);
		CommonTypes::putVector3($out, $this->clickPosition);
	}
}
