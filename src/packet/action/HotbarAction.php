<?php

/*
 * This file is part of SouhiPM <https://github.com/souhiac/souhi-pm>.
 */

declare(strict_types=1);

namespace souhi\pm\packet\action;

use pmmp\encoding\Byte;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;

final class HotbarAction extends Action
{
	public const ID = 0;

	public function __construct(
		public readonly int $slot
	) {
	}

	public static function decodePayload(ByteBufferReader $in) : static
	{
		return new self(Byte::readUnsigned($in));
	}

	public function encodePayload(ByteBufferWriter $out) : void
	{
		Byte::writeUnsigned($out, $this->slot);
	}
}
