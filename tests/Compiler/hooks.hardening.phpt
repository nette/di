<?php declare(strict_types=1);

/**
 * Test: Compiler fails loudly instead of silently dropping mis-scheduled hooks.
 * (a) a hook scheduled into the phase currently running would be dropped -> exception;
 * (b) a hook scheduled into a phase that has already finished would be dropped -> exception;
 * (c) a Register hook ordered relative to ServicesExtension can never be honoured -> exception.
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
