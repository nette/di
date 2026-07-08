<?php declare(strict_types=1);

/**
 * Test: the deprecated alias Nette\DI\Definitions\Reference is available as soon as Reference is loaded.
 */

use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


Assert::false(class_exists(Nette\DI\Definitions\Statement::class, autoload: false));
Assert::type(Nette\DI\Definitions\Reference::class, new Nette\DI\Expressions\Reference('x'));
