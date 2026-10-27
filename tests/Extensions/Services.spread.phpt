<?php declare(strict_types=1);

/**
 * Test: Nette\DI\Compiler and the spread operator ...() in parameters and arguments.
 */

use Nette\DI;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


class Service
{
	public array $args;


	public function __construct(...$args)
	{
		$this->args = $args;
	}
}


class Dep
{
}


class Args
{
	public array $args;


	public function __construct(string $first, Dep $dep, string $third)
	{
		$this->args = func_get_args();
	}
}


test('items of an array parameter are spread into an array', function () {
	$container = createContainer(new DI\Compiler, '
parameters:
	data1:
		username: root
		password: 123
	data2:
		- ...(%data1%)
		database: app
	data3:
		- a
		- b

services:
	s1: Service([timezone: utc, username: new, ...(%data2%), database: new])
	s2: Service(...(%data3%))
');

	Assert::same([
		'username' => 'root',
		'password' => 123,
		'database' => 'app',
	], $container->getParameters()['data2']);

	Assert::same([[
		'timezone' => 'utc',
		'username' => 'root',
		'password' => 123,
		'database' => 'new',
	]], $container->getService('s1')->args);

	Assert::same(['a', 'b'], $container->getService('s2')->args);
});


test('items following a spread keep their order', function () {
	$container = createContainer(new DI\Compiler, '
parameters:
	list: [x, y, z]
	around: [a, ...(%list%), b]
	twice: [...(%list%), ...(%list%), c]

services:
	s: Service(a, ...(%list%), b)
');

	Assert::same(['a', 'x', 'y', 'z', 'b'], $container->getParameters()['around']);
	Assert::same(['x', 'y', 'z', 'x', 'y', 'z', 'c'], $container->getParameters()['twice']);
	Assert::same(['a', 'x', 'y', 'z', 'b'], $container->getService('s')->args);
});


test('an omitted argument after a spread keeps its position', function () {
	$container = createContainer(new DI\Compiler, '
parameters:
	none: []
	one: [a]

services:
	dep: Dep
	s1: Args(...(%one%), _, c)
	s2: Args(...(%none%), a, _, c)
');

	$dep = $container->getService('dep');
	Assert::same(['a', $dep, 'c'], $container->getService('s1')->args);
	Assert::same(['a', $dep, 'c'], $container->getService('s2')->args);
});


test('a spread cannot be used under a key', function () {
	Assert::exception(
		fn() => createContainer(new DI\Compiler, '
parameters:
	a: [1, 2]
	b: ...(%a%)
'),
		Nette\InvalidArgumentException::class,
		"Spread operator ...() cannot be used under key 'b' in 'parameters'.",
	);

	Assert::exception(
		fn() => createContainer(new DI\Compiler, '
parameters:
	a: [1, 2]
	c: {x: ...(%a%)}
'),
		Nette\InvalidArgumentException::class,
		"Spread operator ...() cannot be used under key 'x' in 'parameters\u{a0}›\u{a0}c'.",
	);
});


test('a spread takes exactly one argument', function () {
	Assert::exception(
		fn() => createContainer(new DI\Compiler, '
parameters:
	d: [...([1], [2])]
'),
		Nette\InvalidArgumentException::class,
		"Spread operator ...() expects exactly one argument in 'parameters\u{a0}›\u{a0}d'.",
	);
});


test('only an array known at compile time can be spread', function () {
	$compiler = new DI\Compiler;
	$compiler->setDynamicParameterNames(['dynamic']);
	Assert::exception(
		fn() => createContainer($compiler, '
services:
	s: Service(...(%dynamic%))
', ['dynamic' => [1]]),
		Nette\InvalidArgumentException::class,
		"Spread operator ...() expects an array known at compile time, Nette\\DI\\Compiler\\DynamicParameter given in 'services\u{a0}›\u{a0}s'.",
	);
});
