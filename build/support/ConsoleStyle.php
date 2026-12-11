<?php

/*
 * This file is part of SouhiPM <https://github.com/souhiac/souhi-pm>.
 */

declare(strict_types=1);

/*
 * This file is part of the Iridia Core package.
 *
 * (C) Iridia Project <https://github.com/Iridia-Bedrock>
 *
 * @author Zwuiix <https://github.com/Zwuiix-cmd>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 *
 * This project is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 */

namespace SouhiPM\Build\Support;

/**
 * ANSI styles used by the Iridia build tools.
 */
enum ConsoleStyle : string
{
	case Reset = "\033[0m";
	case Bold = "\033[1m";
	case Dim = "\033[2m";
	case Red = "\033[31m";
	case Green = "\033[32m";
	case Yellow = "\033[33m";
	case Blue = "\033[34m";
	case Magenta = "\033[35m";
	case Cyan = "\033[36m";
	case White = "\033[37m";
	case Gray = "\033[90m";
	case Underline = "\033[4m";
}
