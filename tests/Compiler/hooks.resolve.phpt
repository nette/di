<?php declare(strict_types=1);

/**
 * Test: Nette\DI\Compiler resolves definitions between Modify hooks only when something resolution-relevant changed.
 */

use Nette\DI;
use Nette\DI\Attributes\Hook;
use Nette\DI\{ContainerBuilder, Phase};
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


class CountingDefinition extends DI\Definition
{
	public static int $resolved = 0;


	public function __construct()
	{
		$this->setType(stdClass::class);
	}


	public function resolveType(DI\Compiler\Resolver $resolver): void
	{
		self::$resolved++;
	}


	public function complete(DI\Compiler\Resolver $resolver): void
	{
	}


	public function generateCode(DI\Compiler\PhpGenerator $generator): string
	{
		return 'return new stdClass;';
	}
}


class IdleHooksExtension extends DI\CompilerExtension
{
	public function registerHooks(): void
	{
		$this->hook(Phase::Register, fn(ContainerBuilder $builder) => $builder->addDefinition('counter', new CountingDefinition));
		for ($i = 0; $i < 5; $i++) {
			$this->hook(Phase::Modify, fn() => null);
		}
	}
}


test('Modify hooks that change nothing do not resolve again', function () {
	$compiler = new DI\Compiler;
	$compiler->addExtension('idle', new IdleHooksExtension);
	createContainer($compiler);

	Assert::same(2, CountingDefinition::$resolved); // before the phase and in ContainerBuilder::complete()
});


test('a definition added by a Modify hook is resolved for the next hook', function () {
	$extension = new class extends DI\CompilerExtension {
		public ?string $seen = null;


		#[Hook(Phase::Modify)]
		public function add(ContainerBuilder $builder): void
		{
			$builder->addDefinition('foo')->setCreator(ArrayObject::class);
		}


		#[Hook(Phase::Modify)]
		public function inspect(ContainerBuilder $builder): void
		{
			$this->seen = $builder->getDefinition('foo')->getType();
		}
	};

	$compiler = new DI\Compiler;
	$compiler->addExtension('x', $extension);
	createContainer($compiler);

	Assert::same(ArrayObject::class, $extension->seen);
});


test('a type cleared by a Modify hook is resolved again, even when not autowired', function () {
	$extension = new class extends DI\CompilerExtension {
		public ?string $seen = null;


		#[Hook(Phase::Modify)]
		public function change(ContainerBuilder $builder): void
		{
			$def = $builder->getDefinition('foo');
			assert($def instanceof DI\Definitions\ServiceDefinition);
			$def->setType(null);
		}


		#[Hook(Phase::Modify)]
		public function inspect(ContainerBuilder $builder): void
		{
			$this->seen = $builder->getDefinition('foo')->getType();
		}
	};

	$compiler = new DI\Compiler;
	$compiler->addExtension('x', $extension);
	createContainer($compiler, '
	services:
		foo: {create: stdClass, autowired: false}
	');

	Assert::same(stdClass::class, $extension->seen);
});


test('a creator changed by a Modify hook is resolved again', function () {
	$extension = new class extends DI\CompilerExtension {
		#[Hook(Phase::Modify)]
		public function change(ContainerBuilder $builder): void
		{
			$def = $builder->getDefinition('b');
			assert($def instanceof DI\Definitions\ServiceDefinition);
			$def->setCreator('@a'); // an alias is not autowired
		}
	};

	$compiler = new DI\Compiler;
	$compiler->addExtension('x', $extension);
	$container = createContainer($compiler, '
	services:
		a: stdClass
		b: stdClass
	');

	Assert::same($container->getService('a'), $container->getByType(stdClass::class));
});
