<?php declare(strict_types=1);

/**
 * Test: @service passes the shared service, @service() a fresh instance, both by name and by type.
 */

use Nette\DI;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


class Foo
{
}

class Bar
{
	public function __construct(
		public Foo $foo,
	) {
	}
}


$compiler = new DI\Compiler;
$container = createContainer($compiler, '
services:
	foo: Foo
	sharedByName: Bar(@foo)
	sharedByType: Bar(@\Foo)
	freshByName: Bar(@foo())
	freshByType: Bar(@\Foo())
');

$code = file_get_contents(getTempDir() . '/code.php');
Assert::contains("return new Bar(\$this->getService('foo'));", $code);
Assert::contains('return new Bar($this->createServiceFoo());', $code);
Assert::notContains('createService\\', $code);

$foo = $container->getService('foo');
Assert::same($foo, $container->getService('sharedByName')->foo);
Assert::same($foo, $container->getService('sharedByType')->foo);
Assert::notSame($foo, $container->getService('freshByName')->foo);
Assert::notSame($foo, $container->getService('freshByType')->foo);
Assert::notSame($container->getService('freshByName')->foo, $container->getService('freshByType')->foo);


test('resolveType() of a fresh instance is the type of the service', function () use ($compiler) {
	$resolver = new DI\Compiler\Resolver($compiler->getContainerBuilder());
	Assert::same(Foo::class, new DI\Definitions\Statement('@foo')->resolveType($resolver));
	Assert::same(Foo::class, new DI\Definitions\Statement('@\Foo')->resolveType($resolver));
});
