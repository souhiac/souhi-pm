<?php

/*
 * This file is part of SouhiPM <https://github.com/souhiac/souhi-pm>.
 */

declare(strict_types=1);

namespace souhi\pm\packet\action;

use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pmmp\encoding\VarInt;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\serializer\CommonTypes;
use pocketmine\network\mcpe\protocol\types\inventory\HandSlot;

final class UseItemAction extends Action
{
	public const ID = 3;

	public function __construct(
		public readonly int      $hotbarSlot,
		public readonly HandSlot $hand,
		public readonly Vector3  $playerPosition,
		public readonly Vector3  $clickPosition
	) {
	}

	public static function decodePayload(ByteBufferReader $in) : static
	{
		return new self(
			VarInt::readUnsignedInt($in),
			CommonTypes::readHandSlot($in),
			CommonTypes::getVector3($in),
			CommonTypes::getVector3($in)
		);
	}

	public function encodePayload(ByteBufferWriter $out) : void
	{
		VarInt::writeUnsignedInt($out, $this->hotbarSlot);
		CommonTypes::writeHandSlot($out, $this->hand);
		CommonTypes::putVector3($out, $this->playerPosition);
		CommonTypes::putVector3($out, $this->clickPosition);
	}
}
