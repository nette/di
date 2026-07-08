<?php declare(strict_types=1);

/**
 * Test: generated factory creating a first-class callable.
 */

use Nette\DI;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


interface TrimFactory
{
	function create(): Closure;
}

interface TrimFactoryWithParams
{
	function create(string $chars): Closure;
}


test('first-class callable as the result of a factory', function () {
	$container = createContainer(new DI\Compiler, '
	services:
		f: {implement: TrimFactory, create: ::trim(...)}
		g: {implement: TrimFactory, create: ::trim(...), setup: [bindTo(null)]}
	');

	$closure = $container->getService('f')->create();
	Assert::type(Closure::class, $closure);
	Assert::same('x', $closure(' x '));
	Assert::type(Closure::class, $container->getService('g')->create());
});


testException('arguments cannot be passed to a first-class callable', function () {
	createContainer(new DI\Compiler, '
	services:
		f: {implement: TrimFactory, create: ::trim(...), arguments: [x]}
	');
}, DI\InvalidConfigurationException::class, "Service 'f': Cannot pass arguments to this creator.");


testException('parameters of the factory method cannot be passed to a first-class callable', function () {
	createContainer(new DI\Compiler, '
	services:
		f: {implement: TrimFactoryWithParams, create: ::trim(...)}
	');
}, DI\ServiceCreationException::class, "Service 'f' (type of TrimFactoryWithParams): Cannot implement TrimFactoryWithParams::create(): factory method parameters (\$chars) are not matching Closure::__construct() parameters ().");
