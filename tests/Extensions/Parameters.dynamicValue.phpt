<?php declare(strict_types=1);

use Nette\DI;
use Nette\DI\DynamicValue;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


class Service
{
	public function __construct(
		public $arg,
	) {
	}
}

test('Top-level DynamicValue with default', function () {
	$compiler = new DI\Compiler;
	$container = createContainer($compiler, [
		'parameters' => ['dynamic' => new DynamicValue('default')],
	]);
	Assert::same('default', $container->getParameter('dynamic'));

	$class = $container::class;
	$other = new $class(['dynamic' => 'runtime']);
	Assert::same('runtime', $other->getParameter('dynamic'));
});


test('Top-level DynamicValue without a value', function () {
	$compiler = new DI\Compiler;
	$container = createContainer($compiler, [
		'parameters' => ['dynamic' => new DynamicValue],
	]);
	Assert::null($container->getParameter('dynamic'));
});


test('Nested DynamicValue is addressed by its dotted path', function () {
	$compiler = new DI\Compiler;
	$container = createContainer($compiler, [
		'parameters' => [
			'db' => [
				'host' => 'localhost',
				'password' => new DynamicValue('default'),
			],
		],
	], ['db.password' => 'secret']);
	Assert::same(['host' => 'localhost', 'password' => 'secret'], $container->getParameter('db'));

	// the config default is used when the runtime value is missing
	$class = $container::class;
	$other = new $class;
	Assert::same(['host' => 'localhost', 'password' => 'default'], $other->getParameter('db'));
});


test('Nested DynamicValue is listed only within its parent', function () {
	$compiler = new DI\Compiler;
	$container = createContainer($compiler, [
		'parameters' => [
			'db' => ['password' => new DynamicValue('default'), 'user' => 'u'],
		],
	], ['db.password' => 'secret']);
	$expected = ['db' => ['password' => 'secret', 'user' => 'u']];
	Assert::same($expected, $container->getParameters());
	Assert::same('secret', $container->getParameter('db.password'));
	Assert::same($expected, $container->getParameters());

	$class = $container::class;
	$other = new $class;
	Assert::same('default', $other->getParameter('db.password'));
	Assert::same(['db' => ['password' => 'default', 'user' => 'u']], $other->getParameters());

	$other = new $class(['db.password' => 'secret']);
	Assert::same(['password' => 'secret', 'user' => 'u'], $other->getParameter('db'));
	Assert::same($expected, $other->getParameters());
});


test('Nested DynamicValue inside a parameter that is not preloaded', function () {
	$compiler = new DI\Compiler;
	$container = createContainer($compiler, [
		'parameters' => [
			'db' => ['password' => new DynamicValue, 'host' => new DI\Expressions\Call(null, 'trim', [' h '])],
		],
	], ['db.password' => 'secret']);
	Assert::same([], $container->getParameters());
	Assert::same(['password' => 'secret', 'host' => 'h'], $container->getParameter('db'));
	Assert::same(['db' => ['password' => 'secret', 'host' => 'h']], $container->getParameters());
});


test('DynamicValue referenced from another parameter stays dynamic', function () {
	$compiler = new DI\Compiler;
	$container = createContainer($compiler, [
		'parameters' => [
			'db' => ['password' => new DynamicValue],
			'dsn' => 'pw=%db.password%',
		],
		'services' => ['one' => new DI\Definitions\Statement(Service::class, ['%dsn%'])],
	], ['db.password' => 'secret']);
	Assert::same('pw=secret', $container->getService('one')->arg);
});


test('DynamicValue serializes without its value', function () {
	Assert::same(serialize(new DynamicValue('a')), serialize(new DynamicValue('b')));
	Assert::same(serialize(new DynamicValue), serialize(new DynamicValue('a')));
});


test('The value of DynamicValue is not part of the cache key, the default compiled first stays', function () {
	$loader = new DI\ContainerLoader(getTempDir() . '/dynamicValue');
	$load = fn(DynamicValue $marker) => $loader->load(
		function (DI\Compiler $compiler) use ($marker): void {
			$compiler->addConfig(['parameters' => ['dynamic' => $marker]]);
		},
		[$marker],
	);

	$class = $load(new DynamicValue('first'));
	Assert::same($class, $load(new DynamicValue('second')));
	Assert::same('first', (new $class)->getParameter('dynamic'));
	Assert::same('runtime', (new $class(['dynamic' => 'runtime']))->getParameter('dynamic'));
});


testException('DynamicValue under a dotted key', function () {
	$compiler = new DI\Compiler;
	createContainer($compiler, [
		'parameters' => ['a.b' => ['c' => new DynamicValue]],
	]);
}, Nette\InvalidStateException::class, "Dynamic parameter cannot be used under a key containing a dot ('a.b.c').");
