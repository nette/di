<?php declare(strict_types=1);

/**
 * Test: Nette\DI\Compiler: ordering of phase hooks.
 */

use Nette\DI;
use Nette\DI\Attributes\Hook;
use Nette\DI\{ContainerBuilder, Phase};
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


class Notes
{
	public static array $notes = [];


	public static function add(string $message): void
	{
		self::$notes[] = $message;
	}


	public static function fetch(): array
	{
		$res = self::$notes;
		self::$notes = [];
		return $res;
	}
}


// legacy extensions run in registration order within each phase
class LegacyA extends DI\CompilerExtension
{
	public function loadConfiguration()
	{
		Notes::add('A::load');
	}


	public function beforeCompile()
	{
		Notes::add('A::before');
	}
}

class LegacyB extends DI\CompilerExtension
{
	public function loadConfiguration()
	{
		Notes::add('B::load');
	}


	public function beforeCompile()
	{
		Notes::add('B::before');
	}
}

class LegacyC extends DI\CompilerExtension
{
	public function loadConfiguration()
	{
		Notes::add('C::load');
	}


	public function beforeCompile()
	{
		Notes::add('C::before');
	}
}

test('legacy hooks keep extension registration order, not alphabetical', function () {
	$compiler = new DI\Compiler;
	$compiler->addExtension('c', new LegacyC);
	$compiler->addExtension('a', new LegacyA);
	$compiler->addExtension('b', new LegacyB);
	createContainer($compiler, '');

	Assert::same([
		'C::load',
		'A::load',
		'B::load',
		'C::before',
		'A::before',
		'B::before',
	], Notes::fetch());
});


// hook with a before constraint jumps ahead of the target regardless of registration order
class ModifyingExtension extends DI\CompilerExtension
{
	#[Hook(Phase::Modify, before: LegacyA::class)]
	public function doModify(ContainerBuilder $builder): void
	{
		Notes::add('Modifying::modify');
	}
}

test('before constraint overrides registration order', function () {
	$compiler = new DI\Compiler;
	$compiler->addExtension('c', new LegacyC);
	$compiler->addExtension('a', new LegacyA);
	$compiler->addExtension('modifying', new ModifyingExtension);
	createContainer($compiler, '');

	Assert::same([
		'C::load',
		'A::load',
		'C::before',
		'Modifying::modify',
		'A::before',
	], Notes::fetch());
});


// before/after constraints match subclasses of the target extension
class LegacyASubclass extends LegacyA
{
	public function loadConfiguration()
	{
		Notes::add('ASub::load');
	}


	public function beforeCompile()
	{
		Notes::add('ASub::before');
	}
}

test('before constraint matches subclasses of the target', function () {
	$compiler = new DI\Compiler;
	$compiler->addExtension('c', new LegacyC);
	$compiler->addExtension('aSub', new LegacyASubclass);
	$compiler->addExtension('modifying', new ModifyingExtension);
	createContainer($compiler, '');

	Assert::same([
		'C::load',
		'ASub::load',
		'C::before',
		'Modifying::modify',
		'ASub::before',
	], Notes::fetch());
});


// registerHooks() may add handlers manually via hook() instead of the #[Hook] attribute
class ManualExtension extends DI\CompilerExtension
{
	public function registerHooks(): void
	{
		$this->hook(Phase::Modify, $this->doSecond(...), after: LegacyA::class);
		$this->hook(Phase::Modify, $this->doFirst(...), before: LegacyA::class);
	}


	private function doFirst(ContainerBuilder $builder): void
	{
		Notes::add('Manual::first');
	}


	private function doSecond(ContainerBuilder $builder): void
	{
		Notes::add('Manual::second');
	}
}

test('registerHooks() can add handlers manually via hook() with constraints', function () {
	$compiler = new DI\Compiler;
	$compiler->addExtension('a', new LegacyA);
	$compiler->addExtension('manual', new ManualExtension);
	createContainer($compiler, '');

	Assert::same([
		'A::load',
		'Manual::first',
		'A::before',
		'Manual::second',
	], Notes::fetch());
});


// two instances of the same extension class are tracked separately
class RegisterExtension extends DI\CompilerExtension
{
	#[Hook(Phase::Register)]
	public function doRegister(ContainerBuilder $builder): void
	{
		Notes::add('Register::register ' . $this->name);
	}
}

test('multiple instances of the same extension class keep separate hooks', function () {
	$compiler = new DI\Compiler;
	$compiler->addExtension('first', new RegisterExtension);
	$compiler->addExtension('second', new RegisterExtension);
	createContainer($compiler, '');

	Assert::same([
		'Register::register first',
		'Register::register second',
	], Notes::fetch());
});


// a Register hook of an extension sees the parameters already expanded, a Discover hook sees the services: section
class StageObserver extends DI\CompilerExtension
{
	#[Hook(Phase::Register)]
	public function doRegister(ContainerBuilder $builder): void
	{
		Notes::add('register: ' . $builder->parameters['foo'] . ', ' . ($builder->hasDefinition('svc') ? 'svc' : 'no svc'));
	}


	#[Hook(Phase::Discover)]
	public function doDiscover(ContainerBuilder $builder): void
	{
		Notes::add('discover: ' . ($builder->hasDefinition('svc') ? 'svc' : 'no svc'));
	}
}

test('parameters are expanded before the Register phase, services are loaded after it', function () {
	$compiler = new DI\Compiler;
	$compiler->addExtension('observer', new StageObserver);
	createContainer($compiler, '
	parameters:
		foo: bar

	services:
		svc: stdClass
	');

	Assert::same([
		'register: bar, no svc',
		'discover: svc',
	], Notes::fetch());
});


// Setup hooks order the initialisation of extensions: each extension runs them right after its registerHooks()
class SetupA extends DI\CompilerExtension
{
	public function registerHooks(): void
	{
		Notes::add('init ' . $this->name);
		parent::registerHooks();
	}


	#[Hook(Phase::Setup)]
	public function doSetup(ContainerBuilder $builder): void
	{
		Notes::add('setup ' . $this->name . ': ' . $builder->parameters['foo']);
	}


	#[Hook(Phase::Register)]
	public function doRegister(ContainerBuilder $builder): void
	{
		Notes::add('register ' . $this->name);
	}
}

class SetupB extends SetupA
{
	#[Hook(Phase::Setup, before: SetupA::class)]
	public function doSetup(ContainerBuilder $builder): void
	{
		Notes::add('setup ' . $this->name . ' first');
	}
}

test('extensions are initialised in the order of their Setup hooks', function () {
	$compiler = new DI\Compiler;
	$compiler->addExtension('a', new SetupA);
	$compiler->addExtension('b', new SetupB);
	createContainer($compiler, '
	parameters:
		foo: bar
	');

	Assert::same([
		'init b',
		'setup b first',
		'init a',
		'setup a: bar',
		'register b',
		'register a',
	], Notes::fetch());
});


// a Setup hook may add extensions, which are initialised and run their Setup hooks afterwards
class AddsExtensionInSetup extends DI\CompilerExtension
{
	#[Hook(Phase::Setup)]
	private function addExtension(ContainerBuilder $builder): void
	{
		Notes::add('adding');
		$this->compiler->addExtension('added', new SetupA);
	}
}

test('Setup hook of an extension adds another extension', function () {
	$compiler = new DI\Compiler;
	$compiler->addExtension('adder', new AddsExtensionInSetup);
	$compiler->addExtension('a', new SetupA);
	createContainer($compiler, '
	parameters:
		foo: bar
	');

	Assert::same([
		'adding',
		'init a',
		'setup a: bar',
		'init added',
		'setup added: bar',
		'register a',
		'register added',
	], Notes::fetch());
});


// private handlers of a parent class are registered too
abstract class PrivateHookParent extends DI\CompilerExtension
{
	#[Hook(Phase::Register)]
	private function doRegister(ContainerBuilder $builder): void
	{
		Notes::add('parent register');
	}
}

class PrivateHookChild extends PrivateHookParent
{
	#[Hook(Phase::Register)]
	private function doRegister(ContainerBuilder $builder): void
	{
		Notes::add('child register');
	}
}

test('private handlers of a parent class are registered', function () {
	$compiler = new DI\Compiler;
	$compiler->addExtension('child', new PrivateHookChild);
	createContainer($compiler, '');

	Assert::same(['child register', 'parent register'], Notes::fetch());
});


// circular constraints are detected
class CycleX extends DI\CompilerExtension
{
	#[Hook(Phase::Modify, before: CycleY::class)]
	public function doModify(ContainerBuilder $builder): void
	{
	}
}

class CycleY extends DI\CompilerExtension
{
	#[Hook(Phase::Modify, before: CycleX::class)]
	public function doModify(ContainerBuilder $builder): void
	{
	}
}

testException('circular dependency is detected', function () {
	$compiler = new DI\Compiler;
	$compiler->addExtension('x', new CycleX);
	$compiler->addExtension('y', new CycleY);
	createContainer($compiler, '');
}, Nette\InvalidStateException::class, 'Circular dependency detected in extension hooks: CycleX, CycleY');
