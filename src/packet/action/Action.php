<?php

/*
 * This file is part of SouhiPM <https://github.com/souhiac/souhi-pm>.
 */

declare(strict_types=1);

namespace souhi\pm\packet\action;

use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;

abstract class Action
{
	protected const ID = -1;

	public function getTypeId() : int
	{
		return static::ID;
	}

	abstract public static function decodePayload(ByteBufferReader $in) : static;

	abstract public function encodePayload(ByteBufferWriter $out) : void;
}
