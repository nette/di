<?php declare(strict_types=1);

use Nette\DI;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


class Service
{
	public const Name = 'hello';


	public function __construct(
		public $arg,
	) {
	}
}

test('Dynamic parameter as scalar value', function () {
	$compiler = new DI\Compiler;
	$compiler->setDynamicParameterNames(['dynamic']);
	$container = createContainer($compiler, '
	services:
		one: Service(%dynamic%)
	', ['dynamic' => 123]);
	Assert::same(123, $container->getService('one')->arg);
});


test('Dynamic parameter as array item', function () {
	$compiler = new DI\Compiler;
	$compiler->setDynamicParameterNames(['dynamic']);
	$container = createContainer($compiler, '
	services:
		one: Service(%dynamic.item%)
	', ['dynamic' => ['item' => 123]]);
	Assert::same(123, $container->getService('one')->arg);
});


test('Default value', function () {
	$compiler = new DI\Compiler;
	$compiler->setDynamicParameterNames(['dynamic']);
	$container = createContainer($compiler, '
	parameters:
		dynamic: default

	services:
		one: Service(%dynamic%)
	');
	Assert::same('default', $container->getService('one')->arg);
});


test('Overwriting default parameter', function () {
	$compiler = new DI\Compiler;
	$compiler->setDynamicParameterNames(['dynamic']);
	$container = createContainer($compiler, '
	parameters:
		dynamic: default

	services:
		one: Service(%dynamic%)
	', ['dynamic' => 'overwritten']);
	Assert::same('overwritten', $container->getService('one')->arg);
});


test('Dynamic parameter within string expansion', function () {
	$compiler = new DI\Compiler;
	$compiler->setDynamicParameterNames(['dynamic']);
	$container = createContainer($compiler, '
	parameters:
		expand: hello%dynamic%
	services:
		one: Service(%expand%)
	', ['dynamic' => 123]);
	Assert::same('hello123', $container->getService('one')->arg);
});


test('Array item as dynamic parameter within string expansion', function () {
	$compiler = new DI\Compiler;
	$compiler->setDynamicParameterNames(['dynamic']);
	$container = createContainer($compiler, '
	parameters:
		dynamic: default
		expand: %dynamic.item%

	services:
		one: Service(%expand%)
	', ['dynamic' => ['item' => 123]]);
	Assert::same(123, $container->getService('one')->arg);
});


test('Statement as parameter', function () {
	$compiler = new DI\Compiler;
	$compiler->setDynamicParameterNames(['dynamic']);
	$container = createContainer($compiler, '
	parameters:
		dynamic: ::trim(" a ")

	services:
		one: Service(%dynamic%)
	');
	Assert::same('a', $container->getService('one')->arg);
});


test('Class constant as parameter', function () {
	$compiler = new DI\Compiler;
	$compiler->setDynamicParameterNames(['dynamic']);
	$container = createContainer($compiler, '
	parameters:
		dynamic: Service::Name

	services:
		one: Service(%dynamic%)
	');
	Assert::same('hello', $container->getService('one')->arg);
});


testException('Reference as parameter', function () {
	$compiler = new DI\Compiler;
	$compiler->setDynamicParameterNames(['dynamic']);
	$container = createContainer($compiler, '
	parameters:
		dynamic: @one

	services:
		one: Service(%dynamic%)
	');
	$container->getService('one');
}, Nette\InvalidStateException::class, 'Circular reference detected for: one, %dynamic%.');


test('Nested dynamic parameter via key path', function () {
	$compiler = new DI\Compiler;
	$compiler->setDynamicParameterNames([['db', 'password']]);
	$container = createContainer($compiler, '
	parameters:
		db:
			host: localhost
			password: default

	services:
		one: Service(%db.password%)
	', ['db.password' => 'secret']);
	Assert::same('secret', $container->getService('one')->arg);
	Assert::same(['host' => 'localhost', 'password' => 'secret'], $container->getParameter('db'));
});


test('Nested dynamic parameter falls back to config value', function () {
	$compiler = new DI\Compiler;
	$compiler->setDynamicParameterNames([['db', 'password']]);
	$container = createContainer($compiler, '
	parameters:
		db:
			host: localhost
			password: default
	');
	Assert::same(['host' => 'localhost', 'password' => 'default'], $container->getParameter('db'));

	// the same class accepts a runtime value; the sibling stays baked
	$class = $container::class;
	$other = new $class(['db.password' => 'runtime']);
	Assert::same(['host' => 'localhost', 'password' => 'runtime'], $other->getParameter('db'));
});


test('Nested dynamic parameter without config value', function () {
	$compiler = new DI\Compiler;
	$compiler->setDynamicParameterNames([['db', 'password']]);
	$container = createContainer($compiler, '
	parameters:
		db:
			host: localhost
	', ['db.password' => 'secret']);
	Assert::same(['host' => 'localhost', 'password' => 'secret'], $container->getParameter('db'));
});


test('Nested dynamic parameter within string expansion', function () {
	$compiler = new DI\Compiler;
	$compiler->setDynamicParameterNames([['db', 'password']]);
	$container = createContainer($compiler, '
	parameters:
		db:
			password: default
		dsn: "pw=%db.password%"

	services:
		one: Service(%dsn%)
	', ['db.password' => 'secret']);
	Assert::same('pw=secret', $container->getService('one')->arg);
});


test('Dotted string name keeps its legacy flat meaning', function () {
	$compiler = new DI\Compiler;
	$compiler->setDynamicParameterNames(['db.password']);
	$container = createContainer($compiler, '
	parameters:
		db.password: default
	', ['db.password' => 'runtime']);
	Assert::same('runtime', $container->getParameter('db.password'));
	Assert::false(array_key_exists('db', $container->getParameters())); // no nested structure is synthesized
});


test('Nested dynamic parameter is listed only within its parent', function () {
	$compiler = new DI\Compiler;
	$compiler->setDynamicParameterNames([['db', 'password']]);
	$container = createContainer($compiler, '
	parameters:
		db:
			password: default
			user: u
	', ['db.password' => 'secret']);
	Assert::same(['db' => ['password' => 'secret', 'user' => 'u']], $container->getParameters());
	Assert::same('secret', $container->getParameter('db.password'));
});


test('Nested dynamic parameter with parameters export disabled', function () {
	$compiler = new DI\Compiler;
	$compiler->setDynamicParameterNames([['db', 'password']]);
	$compiler->addExtension('di', new DI\Extensions\DIExtension);
	$container = createContainer($compiler, '
	parameters:
		db:
			password: default
			user: u

	di:
		export:
			parameters: false
	', ['db.password' => 'secret']);
	Assert::same(['db.password' => 'secret'], $container->getParameters()); // only what the constructor got
	Assert::same(['password' => 'secret', 'user' => 'u'], $container->getParameter('db'));
});


test('Dotted string name stays listed in getParameters()', function () {
	$compiler = new DI\Compiler;
	$compiler->setDynamicParameterNames(['db.password']);
	$container = createContainer($compiler, '', ['db.password' => 'runtime']);
	Assert::same(['db.password' => 'runtime'], $container->getParameters());
});


test('The same dynamic parameter declared twice', function () {
	$compiler = new DI\Compiler;
	$compiler->setDynamicParameterNames(['dynamic', 'dynamic', ['db', 'password'], ['db', 'password']]);
	$container = createContainer($compiler, '', ['dynamic' => 1, 'db.password' => 2]);
	Assert::same(['dynamic' => 1, 'db' => ['password' => 2]], $container->getParameters());
});


test('Nested value named also by its runtime name', function () {
	$compiler = new DI\Compiler;
	$compiler->setDynamicParameterNames(['db.password']);
	$container = createContainer($compiler, [
		'parameters' => ['db' => ['password' => new DI\DynamicValue, 'user' => 'u']],
	], ['db.password' => 'runtime']);
	Assert::same(['db' => ['password' => 'runtime', 'user' => 'u']], $container->getParameters());

	$compiler = new DI\Compiler;
	$compiler->setDynamicParameterNames([['db', 'password'], 'db.password']);
	$container = createContainer($compiler, '', ['db.password' => 'runtime']);
	Assert::same(['db' => ['password' => 'runtime']], $container->getParameters());
});


testException('Top-level parameter colliding with a nested key path', function () {
	$compiler = new DI\Compiler;
	$compiler->setDynamicParameterNames(['db.password']);
	createContainer($compiler, [
		'parameters' => ['db.password' => 'flat', 'db' => ['password' => new DI\DynamicValue]],
	]);
}, Nette\InvalidStateException::class, "Dynamic parameter 'db.password' is ambiguous, it is both a top-level parameter and a nested key path.");


testException('Dynamic parameter nested inside another one', function () {
	$compiler = new DI\Compiler;
	$compiler->setDynamicParameterNames(['db', ['db', 'password']]);
	createContainer($compiler, '');
}, Nette\InvalidStateException::class, "Dynamic parameter 'db.password' cannot be nested inside dynamic parameter 'db'.");


testException('DynamicValue nested inside a dynamic parameter', function () {
	$compiler = new DI\Compiler;
	$compiler->setDynamicParameterNames(['db']);
	createContainer($compiler, [
		'parameters' => ['db' => ['password' => new DI\DynamicValue]],
	]);
}, Nette\InvalidStateException::class, "Dynamic parameter 'db.password' cannot be nested inside dynamic parameter 'db'.");


testException('Circula references', function () {
	$compiler = new DI\Compiler;
	$compiler->setDynamicParameterNames(['one', 'two']);
	$container = createContainer($compiler, '
	parameters:
		one: %two%
		two: %one%
	');
	$container->getParameter('one');
}, Nette\InvalidStateException::class, 'Circular reference detected for: %one%, %two%.');
