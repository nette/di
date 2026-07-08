<?php declare(strict_types=1);

/**
 * Test: Nette\DI\Compiler and addExtension on loadConfiguration stage.
 */

use Nette\DI;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


class FooExtension extends DI\CompilerExtension
{
	public function loadConfiguration()
	{
		$this->compiler->addExtension('bar', new self);
	}
}


testException('adding extension during loadConfiguration triggers deprecation', function () {
	$compiler = new DI\Compiler;
	$compiler->addExtension('foo', new FooExtension);
	$container = createContainer($compiler);
}, Nette\DeprecatedException::class, "Extensions 'bar' were added while container was being compiled.");


class CustomExtensionsExtension extends DI\Extensions\ExtensionsExtension
{
	public function loadConfiguration(): void
	{
		$this->compiler->addExtension('custom', new BarExtension);
	}
}

class BarExtension extends DI\CompilerExtension
{
	public static int $loaded = 0;


	public function loadConfiguration()
	{
		self::$loaded++;
	}
}


test('overridden ExtensionsExtension::loadConfiguration() replaces the registration and runs once', function () {
	$compiler = new DI\Compiler;
	$compiler->addExtension('extensions', new CustomExtensionsExtension);
	createContainer($compiler, '
	extensions:
		ignored: BarExtension
	');

	Assert::same(['services', 'parameters', 'extensions', 'custom'], array_keys($compiler->getExtensions()));
	Assert::same(1, BarExtension::$loaded);
});


test('section extensions: of an extension registered by section extensions:', function () {
	BarExtension::$loaded = 0;
	$compiler = new DI\Compiler;
	$compiler->addExtension('extensions', new DI\Extensions\ExtensionsExtension);
	createContainer($compiler, '
	extensions:
		nested: Nette\DI\Extensions\ExtensionsExtension

	nested:
		bar: BarExtension
	');

	Assert::same(1, BarExtension::$loaded);
});


testException('duplicate extension name throws error', function () {
	$compiler = new DI\Compiler;
	$compiler->addExtension('foo', new FooExtension);
	$compiler->addExtension('foo', new FooExtension);
}, Nette\InvalidArgumentException::class, "Name 'foo' is already used or reserved.");


testException('extension name conflict due to case-insensitivity', function () {
	$compiler = new DI\Compiler;
	$compiler->addExtension('foo', new FooExtension);
	$compiler->addExtension('Foo', new FooExtension);
}, Nette\InvalidArgumentException::class, "Name of extension 'Foo' has the same name as 'foo' in a case-insensitive manner.");
