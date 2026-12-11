<?php

/*
 * This file is part of SouhiPM <https://github.com/souhiac/souhi-pm>.
 */

declare(strict_types=1);

namespace souhi\pm\packet\action;

use pmmp\encoding\Byte;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pmmp\encoding\VarInt;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\serializer\CommonTypes;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\inventory\HandSlot;
use pocketmine\network\mcpe\protocol\types\inventory\PredictedResult;

final class InteractBlockAction extends Action
{
	public const ID = 4;

	public function __construct(
		public readonly int             $hotbarSlot,
		public readonly HandSlot        $hand,
		public readonly BlockPosition   $blockPosition,
		public readonly int             $blockFace,
		public readonly Vector3         $clickPosition,
		public readonly Vector3         $playerPosition,
		public readonly PredictedResult $predictedResult
	) {
	}

	public static function decodePayload(ByteBufferReader $in) : static
	{
		return new self(
			VarInt::readUnsignedInt($in),
			CommonTypes::readHandSlot($in),
			CommonTypes::getBlockPosition($in),
			VarInt::readSignedInt($in),
			CommonTypes::getVector3($in),
			CommonTypes::getVector3($in),
			PredictedResult::fromPacket(Byte::readUnsigned($in))
		);
	}

	public function encodePayload(ByteBufferWriter $out) : void
	{
		VarInt::writeUnsignedInt($out, $this->hotbarSlot);
		CommonTypes::writeHandSlot($out, $this->hand);
		CommonTypes::putBlockPosition($out, $this->blockPosition);
		VarInt::writeSignedInt($out, $this->blockFace);
		CommonTypes::putVector3($out, $this->clickPosition);
		CommonTypes::putVector3($out, $this->playerPosition);
		Byte::writeUnsigned($out, $this->predictedResult->value);
	}
}
