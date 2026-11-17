<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\DI;


/**
 * Marks a parameter value as secret: a dynamic value that tools showing the parameters hide.
 * Its value is never compiled into the container, so the configuration holds the marker alone.
 */
final readonly class SecretValue extends DynamicValue
{
}
