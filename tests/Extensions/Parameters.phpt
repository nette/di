<?php declare(strict_types=1);

use Nette\DI;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


class Service
{
	public const Name = 'hello';


	public static function method($name)
	{
		return __METHOD__ . ' ' . $name;
	}


	public function __construct(
		public $arg,
	) {
	}
}


function getArray()
{
	return ['foo' => 123];
}


test('Statement as parameter', function () {
	$compiler = new DI\Compiler;
	$container = createContainer($compiler, '
	parameters:
		bar: ::trim(" a ")

	services:
		one: Service(%bar%)
	');

	Assert::same([], $container->parameters);
	Assert::same([], $container->getParameters());
	Assert::same('a', $container->getParameter('bar'));
	Assert::same('a', $container->getService('one')->arg);
});


test('Statement within string expansion', function () {
	$compiler = new DI\Compiler;
	$container = createContainer($compiler, '
	parameters:
		bar: ::trim(" a ")
		expand: hello%bar%

	services:
		one: Service(%expand%)
	');

	Assert::same([], $container->getParameters());
	Assert::same('helloa', $container->getService('one')->arg);
});


test('First-class callable as parameter', function () {
	$compiler = new DI\Compiler;
	$container = createContainer($compiler, '
	parameters:
		callback: ::trim(...)
		list: [%callback%]

	services:
		one: Service(%callback%)
	');

	Assert::same([], $container->getParameters());
	Assert::same('a', $container->getParameter('callback')(' a '));
	Assert::same('a', $container->getParameter('list')[0](' a '));
	Assert::same('a', ($container->getService('one')->arg)(' a '));
});


testException('First-class callable within string expansion', function () {
	createContainer(new DI\Compiler, '
	parameters:
		callback: ::trim(...)
		expand: hello%callback%
	');
}, Nette\InvalidArgumentException::class, "Unable to concatenate non-scalar parameter 'callback' into 'hello%callback%'.");


test('Expression accessed by key', function () {
	$compiler = new DI\Compiler;
	$compiler->addConfig(['parameters' => ['services' => new DI\Expressions\ServiceCollection([Service::class])]]);
	$container = createContainer($compiler, '
	parameters:
		first: %services.0%

	services:
		two: Service(two)
	');

	Assert::same([], $container->getParameters());
	Assert::same($container->getService('two'), $container->getParameter('first'));
});


test('Statement with datetime', function () {
	$compiler = new DI\Compiler;
	$container = createContainer($compiler, '
	parameters:
		datetime: 2000-01-01 00:00:00 +0000

	services:
		one: Service(%datetime%)
	');

	Assert::same('2000-01-01', $container->getService('one')->arg->format('Y-m-d'));
});

test('Statement within array expansion', function () {
	$compiler = new DI\Compiler;
	$container = createContainer($compiler, '
	parameters:
		bar: ::getArray()
		expand: %bar.foo%

	services:
		one: Service(%expand%)
	');

	Assert::same([], $container->getParameters());
	Assert::same(123, $container->getParameter('expand'));
	Assert::same(123, $container->getService('one')->arg);
});


test('NOT class constant as parameter', function () {
	$compiler = new DI\Compiler;
	$container = createContainer($compiler, '
	parameters:
		bar: Service::Name

	services:
		one: Service(%bar%)
	');

	Assert::same(['bar' => 'hello'], $container->getParameters());
	Assert::same('hello', $container->getService('one')->arg);
});


test('Class method and constant resolution', function () {
	$compiler = new DI\Compiler;
	$container = createContainer($compiler, '
	parameters:
		bar: Service::method(Service::Name)

	services:
		one: Service(%bar%)
	');

	Assert::same([], $container->getParameters());
	Assert::same('Service::method hello', $container->getService('one')->arg);
});


test('Parameter NOT referencing a service', function () {
	$compiler = new DI\Compiler;
	$container = createContainer($compiler, '
	parameters:
		bar: @two

	services:
		one: Service(%bar%)
		two: Service(two)
	');

	// intentionally not resolved, it is not possible to distinguish a string from a reference
	Assert::same(['bar' => '@two'], $container->getParameters());
	Assert::same($container->getService('two'), $container->getService('one')->arg);
});


test('Parameter as an instantiated class', function () {
	$compiler = new DI\Compiler;
	$container = createContainer($compiler, '
	parameters:
		bar: Service(@two)

	services:
		one: Service(%bar%)
		two: Service(two)
	');

	Assert::equal([], $container->getParameters());
	Assert::same($container->getService('two'), $container->getService('one')->arg->arg);
});


test('Parameter as array of services', function () {
	$compiler = new DI\Compiler;
	$container = createContainer($compiler, '
	parameters:
		bar: typed(Service)

	services:
		one: Service(%bar%)
		two: Service(two)
	');

	Assert::same([], $container->getParameters());
	Assert::same([$container->getService('two')], $container->getService('one')->arg);
});


test('Not circular reference', function () {
	$compiler = new DI\Compiler;
	$container = createContainer($compiler, '
	parameters:
		array:
			foo: foo
			bar: %array.foo%
	');

	Assert::same(
		['array' => ['foo' => 'foo', 'bar' => 'foo']],
		$container->getParameters(),
	);
});


test('Invalid statement as parameter', function () {
	$compiler = new DI\Compiler;
	$container = createContainer($compiler, '
	parameters:
		bar: unknown()
	');

	Assert::same([], $container->getParameters());
	Assert::exception(
		fn() => $container->getParameter('bar'),
		Nette\DI\ServiceCreationException::class,
		"Class 'unknown' not found.",
	);
});


test('Invalid statement as parameter', function () {
	$compiler = new DI\Compiler;
	$container = createContainer($compiler, '
	parameters:
		bar: Service::unknown()
	');

	Assert::same([], $container->getParameters());
	Assert::exception(
		fn() => $container->getParameter('bar'),
		Error::class,
		'Call to undefined method Service::unknown()',
	);
});


test('parameters are merged deeply across layers', function () {
	$compiler = new DI\Compiler;
	$compiler->addConfig(['parameters' => [
		'db' => ['host' => 'localhost', 'options' => ['a' => 1, 'b' => 1]],
		'list' => [1],
	]]);
	$container = createContainer($compiler, '
	parameters:
		db:
			options: [b: 2, c: 3]
		list: [2]
	');

	Assert::same([
		'db' => ['host' => 'localhost', 'options' => ['a' => 1, 'b' => 2, 'c' => 3]],
		'list' => [1, 2],
	], $container->getParameters());
});
