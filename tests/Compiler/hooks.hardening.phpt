<?php declare(strict_types=1);

/**
 * Test: Compiler fails loudly instead of silently dropping mis-scheduled hooks.
 * (a) a hook scheduled into the phase currently running would be dropped -> exception;
 * (b) a hook scheduled into a phase that has already finished would be dropped -> exception;
 * (c) a Register hook ordered relative to ServicesExtension can never be honoured -> exception;
 * (f) manual hook(Setup, before/after) can never affect extension ordering -> exception;
 * (g) a Setup constraint between an extension registered during Setup and an earlier one
 *     that cannot be honoured -> exception.
 */

use Nette\DI;
use Nette\DI\Attributes\Hook;
use Nette\DI\{ContainerBuilder, Phase};
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


// (a) scheduling into the running phase throws
class SchedulesIntoRunningPhase extends DI\CompilerExtension
{
	#[Hook(Phase::Register)]
	public function doRegister(ContainerBuilder $builder): void
	{
		$this->hook(Phase::Register, fn() => null); // same phase, mid-drain
	}
}

Assert::exception(
	function () {
		$compiler = new DI\Compiler;
		$compiler->addExtension('x', new SchedulesIntoRunningPhase);
		$compiler->compile();
	},
	Nette\InvalidStateException::class,
	'%a%phase Register while it is running%a%',
);


// (b) scheduling into a phase that has already finished throws
class SchedulesIntoFinishedPhase extends DI\CompilerExtension
{
	#[Hook(Phase::Modify)]
	public function doModify(ContainerBuilder $builder): void
	{
		$this->hook(Phase::Register, fn() => null);
	}
}

Assert::exception(
	function () {
		$compiler = new DI\Compiler;
		$compiler->addExtension('x', new SchedulesIntoFinishedPhase);
		$compiler->compile();
	},
	Nette\InvalidStateException::class,
	'Cannot schedule a hook into phase Register, which has already finished (it would be silently dropped); schedule it into a later phase.',
);


class SchedulesIntoLaterPhase extends DI\CompilerExtension
{
	public static array $log = [];


	#[Hook(Phase::Register)]
	public function doRegister(ContainerBuilder $builder): void
	{
		$this->hook(Phase::Modify, function () {
			self::$log[] = 'modify';
		});
	}
}

$compiler = new DI\Compiler;
$compiler->addExtension('x', new SchedulesIntoLaterPhase);
$compiler->compile();
Assert::same(['modify'], SchedulesIntoLaterPhase::$log);


// (c) the services: section is loaded after the Register phase, so a Register hook cannot be ordered relative to it
class RegisterAfterServices extends DI\CompilerExtension
{
	#[Hook(Phase::Register, after: Nette\DI\Extensions\ServicesExtension::class)]
	public function doRegister(ContainerBuilder $builder): void
	{
	}
}

Assert::exception(
	function () {
		$compiler = new DI\Compiler;
		$compiler->addExtension('x', new RegisterAfterServices);
		$compiler->compile();
	},
	Nette\InvalidStateException::class,
	"A Register hook cannot be ordered relative to ServicesExtension, which loads section 'services' only after the Register phase; use phase Discover or Modify instead.",
);


class RegisterBeforeServices extends DI\CompilerExtension
{
	public function registerHooks(): void
	{
		$this->hook(Phase::Register, fn() => null, before: [Nette\DI\Extensions\ServicesExtension::class]);
	}
}

Assert::exception(
	function () {
		$compiler = new DI\Compiler;
		$compiler->addExtension('x', new RegisterBeforeServices);
		$compiler->compile();
	},
	Nette\InvalidStateException::class,
	'A Register hook cannot be ordered relative to ServicesExtension%a%',
);


// (d) a constraint referring to a non-existent class similar to a present one warns (typo);
// a non-existent class with no similar counterpart stays silent (absent optional extension)
class WellKnownExtension extends DI\CompilerExtension
{
	#[Hook(Phase::Modify)]
	public function doModify(ContainerBuilder $builder): void
	{
	}
}

class TypoConstraint extends DI\CompilerExtension
{
	#[Hook(Phase::Modify, before: 'WellKnovnExtension')]
	public function doModify(ContainerBuilder $builder): void
	{
	}
}

Assert::error(
	function () {
		$compiler = new DI\Compiler;
		$compiler->addExtension('known', new WellKnownExtension);
		$compiler->addExtension('typo', new TypoConstraint);
		$compiler->compile();
	},
	E_USER_WARNING,
	"Hook ordering constraint 'before: WellKnovnExtension' refers to a class that does not exist and was ignored, did you mean 'WellKnownExtension'?",
);


class OptionalConstraint extends DI\CompilerExtension
{
	#[Hook(Phase::Modify, after: 'Acme\NotInstalled\AcmeExtension')]
	public function doModify(ContainerBuilder $builder): void
	{
	}
}

Assert::noError(function () {
	$compiler = new DI\Compiler;
	$compiler->addExtension('known', new WellKnownExtension);
	$compiler->addExtension('optional', new OptionalConstraint);
	$compiler->compile();
});


// (e) handler signature must match the phase: Compile passes ClassType, others the builder
class WrongCompileSignature extends DI\CompilerExtension
{
	#[Hook(Phase::Compile)]
	public function doCompile(ContainerBuilder $builder): void
	{
	}
}

Assert::exception(
	function () {
		$compiler = new DI\Compiler;
		$compiler->addExtension('x', new WrongCompileSignature);
		$compiler->compile();
	},
	Nette\InvalidStateException::class,
	'WrongCompileSignature::doCompile() is a Compile phase handler, so its parameter must accept Nette\PhpGenerator\ClassType, but Nette\DI\ContainerBuilder is declared.',
);


class WrongModifySignature extends DI\CompilerExtension
{
	#[Hook(Phase::Modify)]
	public function doModify(Nette\PhpGenerator\ClassType $class): void
	{
	}
}

Assert::exception(
	function () {
		$compiler = new DI\Compiler;
		$compiler->addExtension('x', new WrongModifySignature);
		$compiler->compile();
	},
	Nette\InvalidStateException::class,
	'%a%doModify() is a Modify phase handler, so its parameter must accept Nette\DI\ContainerBuilder%a%',
);


// handler typed against the Definitions interface (implemented by the builder) is fine
class DefinitionsSignature extends DI\CompilerExtension
{
	#[Hook(Phase::Modify)]
	public function doModify(Nette\DI\Definitions $di): void
	{
	}
}

Assert::noError(function () {
	$compiler = new DI\Compiler;
	$compiler->addExtension('x', new DefinitionsSignature);
	$compiler->compile();
});


class WrongSetupSignature extends DI\CompilerExtension
{
	#[Hook(Phase::Setup)]
	public function doSetup(Nette\PhpGenerator\ClassType $class): void
	{
	}
}

Assert::exception(
	function () {
		$compiler = new DI\Compiler;
		$compiler->addExtension('x', new WrongSetupSignature);
		$compiler->compile();
	},
	Nette\InvalidStateException::class,
	'%a%doSetup() is a Setup phase handler, so its parameter must accept Nette\DI\ContainerBuilder%a%',
);


// (f) manual hook(Setup, before:) throws - Setup ordering is extension-level only
class ManualSetupConstraint extends DI\CompilerExtension
{
	public function registerHooks(): void
	{
		$this->hook(Phase::Setup, fn() => null, before: 'y');
	}
}

Assert::exception(
	function () {
		$compiler = new DI\Compiler;
		$compiler->addExtension('x', new ManualSetupConstraint);
		$compiler->compile();
	},
	Nette\InvalidStateException::class,
	'Setup phase ordering is declared via #[Hook] attributes (which order the extensions), not via before/after on a manual hook() call.',
);


// attribute Setup before/after is fine, and so is a manual Setup hook without constraints
class SetupOrdered extends DI\CompilerExtension
{
	public static array $log = [];


	public function registerHooks(): void
	{
		parent::registerHooks();
		$this->hook(Phase::Setup, function () {
			self::$log[] = 'manual setup';
		});
	}


	#[Hook(Phase::Setup, before: '*')]
	public function doSetup(ContainerBuilder $builder): void
	{
		self::$log[] = 'setup';
	}


	#[Hook(Phase::Register)]
	public function doRegister(ContainerBuilder $builder): void
	{
		self::$log[] = 'register';
	}
}

$compiler = new DI\Compiler;
$compiler->addExtension('x', new SetupOrdered);
$compiler->compile();
Assert::same(['setup', 'manual setup', 'register'], SetupOrdered::$log);


// the Setup phase is finished once all extensions are initialised
class SchedulesIntoSetup extends DI\CompilerExtension
{
	#[Hook(Phase::Register)]
	public function doRegister(ContainerBuilder $builder): void
	{
		$this->hook(Phase::Setup, fn() => null);
	}
}

Assert::exception(
	function () {
		$compiler = new DI\Compiler;
		$compiler->addExtension('x', new SchedulesIntoSetup);
		$compiler->compile();
	},
	Nette\InvalidStateException::class,
	'Cannot schedule a hook into phase Setup, which has already finished%a%',
);


// (g) an extension registered during Setup with a 'before' constraint that already ran throws;
// an 'after' constraint pointing at an already initialised extension is naturally satisfied
class LateFirstBird extends DI\CompilerExtension
{
	#[Hook(Phase::Setup, before: '*')]
	public function doSetup(ContainerBuilder $builder): void
	{
	}
}

class AddsLateExtension extends DI\CompilerExtension
{
	public function __construct(
		private DI\CompilerExtension $late,
	) {
	}


	#[Hook(Phase::Setup)]
	public function doSetup(ContainerBuilder $builder): void
	{
		$this->compiler->addExtension('late', $this->late);
	}
}

Assert::exception(
	function () {
		$compiler = new DI\Compiler;
		$compiler->addExtension('adder', new AddsLateExtension(new LateFirstBird));
		$compiler->compile();
	},
	Nette\InvalidStateException::class,
	"Extension 'late' declares a Setup hook with before: '*', but it was registered too late - the targeted Setup hooks have already run. Register the extension directly instead of dynamically.",
);


class LateFollower extends DI\CompilerExtension
{
	#[Hook(Phase::Setup, after: AddsLateExtension::class)]
	public function doSetup(ContainerBuilder $builder): void
	{
	}
}

Assert::noError(function () {
	$compiler = new DI\Compiler;
	$compiler->addExtension('adder', new AddsLateExtension(new LateFollower));
	$compiler->compile();
});


// an 'after' constraint of an already initialised extension pointing at an extension registered later throws
class WaitsForLateFollower extends DI\CompilerExtension
{
	#[Hook(Phase::Setup, after: LateFollower::class)]
	public function doSetup(ContainerBuilder $builder): void
	{
	}
}

Assert::exception(
	function () {
		$compiler = new DI\Compiler;
		$compiler->addExtension('adder', new AddsLateExtension(new LateFollower));
		$compiler->addExtension('waiting', new WaitsForLateFollower);
		$compiler->compile();
	},
	Nette\InvalidStateException::class,
	"Extension 'waiting' declares a Setup hook with after: LateFollower, but extension 'late' was registered too late - the Setup hooks of 'waiting' have already run. Register extension 'late' directly instead of dynamically.",
);


class LastBird extends DI\CompilerExtension
{
	#[Hook(Phase::Setup, after: '*')]
	public function doSetup(ContainerBuilder $builder): void
	{
	}
}

Assert::exception(
	function () {
		$compiler = new DI\Compiler;
		$compiler->addExtension('adder', new AddsLateExtension(new LateFollower));
		$compiler->addExtension('last', new LastBird);
		$compiler->compile();
	},
	Nette\InvalidStateException::class,
	"Extension 'last' declares a Setup hook with after: '*', but extension 'late' was registered too late%a%",
);


// the extensions: section registers extensions in the Setup phase too
Assert::exception(
	function () {
		$compiler = new DI\Compiler;
		$compiler->addExtension('extensions', new DI\Extensions\ExtensionsExtension);
		$compiler->addExtension('waiting', new WaitsForLateFollower);
		$compiler->addConfig(['extensions' => ['late' => LateFollower::class]]);
		$compiler->compile();
	},
	Nette\InvalidStateException::class,
	"Extension 'waiting' declares a Setup hook with after: LateFollower, but extension 'late' was registered too late%a%",
);
