<?php declare(strict_types=1);

use Nette\DI;
use Nette\DI\SecretValue;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


class Service
{
	public function __construct(
		public $arg,
	) {
	}
}


test('Secret is supplied at runtime and listed by its dotted name', function () {
	$compiler = new DI\Compiler;
	$container = createContainer($compiler, [
		'parameters' => [
			'token' => new SecretValue,
			'db' => ['host' => 'localhost', 'password' => new SecretValue],
		],
	], ['token' => 'secret1', 'db.password' => 'secret2']);

	Assert::same('secret1', $container->getParameter('token'));
	Assert::same(['host' => 'localhost', 'password' => 'secret2'], $container->getParameter('db'));
	Assert::same(['token', 'db.password'], $container->getSecretParameterNames());
	$code = file_get_contents((new ReflectionClass($container))->getFileName());
	Assert::notContains('secret1', $code);
	Assert::notContains('secret2', $code);
});


test('Secret referenced from a service and a string', function () {
	$compiler = new DI\Compiler;
	$container = createContainer($compiler, [
		'parameters' => ['db' => ['password' => new SecretValue]],
		'services' => [
			'a' => ['create' => 'Service', 'arguments' => ['%db.password%']],
			'b' => ['create' => 'Service', 'arguments' => ['pwd=%db.password%']],
		],
	], ['db.password' => 'secret']);

	Assert::same('secret', $container->getService('a')->arg);
	Assert::same('pwd=secret', $container->getService('b')->arg);
});


test('Plain dynamic value is not secret', function () {
	$compiler = new DI\Compiler;
	$container = createContainer($compiler, [
		'parameters' => ['dynamic' => new DI\DynamicValue('x'), 'static' => 'y'],
	]);
	Assert::same([], $container->getSecretParameterNames());
});


test('Secret value cannot be compiled into the container', function () {
	Assert::exception(
		fn() => createContainer(new DI\Compiler, [
			'parameters' => ['db' => ['password' => new SecretValue('secret')]],
		]),
		Nette\InvalidStateException::class,
		"Secret parameter 'db.password' cannot have a value in the configuration, it is supplied when the container is created.",
	);
});
