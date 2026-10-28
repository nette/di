<?php declare(strict_types=1);

/**
 * Test: Nette\DI\Helpers::expand()
 */

use Nette\DI\Definitions\Statement;
use Nette\DI\{DynamicParameter, Helpers};
use Nette\DI\Expressions\{Call, PartialCall};
use Nette\PhpGenerator\Literal;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


Assert::same('item', Helpers::expand('item', []));
Assert::same(123, Helpers::expand(123, []));
Assert::same('%', Helpers::expand('%%', []));
Assert::same('item', Helpers::expand('%key%', ['key' => 'item']));
Assert::same(123, Helpers::expand('%key%', ['key' => 123]));
Assert::same('a123b123c', Helpers::expand('a%key%b%key%c', ['key' => 123]));
Assert::same(123, Helpers::expand('%key1.key2%', ['key1' => ['key2' => 123]]));
Assert::same(123, Helpers::expand('%key1.key2.key3%', ['key1' => (object) ['key2' => (object) ['key3' => 123]]]));
Assert::same('%key2%', Helpers::expand('%key1%', ['key1' => '%key2%', 'key2' => 123]));
Assert::same(123, Helpers::expand('%key1%', ['key1' => '%key2%', 'key2' => 123], true));
Assert::same([123], Helpers::expand(['%key1%'], ['key1' => '%key2%', 'key2' => 123], true));
Assert::same(['hello' => 123], Helpers::expand(['%key1%' => '%key2%'], ['key1' => 'hello', 'key2' => 123], true));
Assert::same(
	['key1' => 123, 'key2' => 'abc'],
	Helpers::expand('%keyA%', [
		'keyA' => ['key1' => 123, 'key2' => '%keyB%'],
		'keyB' => 'abc',
	], recursive: true),
);
Assert::same( // no double expand
	'%foo%',
	Helpers::expand('%string%', ['string' => '%%foo%'], true),
);
Assert::same( // no double expand
	'%foo%',
	Helpers::expand('%ref.a%', [
		'ref' => '%array%',
		'array' => ['a' => '%%foo%'],
	], true),
);

Assert::equal(
	new Literal('func()'),
	Helpers::expand('%key%', ['key' => new Literal('func()')]),
);

Assert::equal(
	new DynamicParameter("func()['foo']"),
	Helpers::expand('%key.foo%', ['key' => new DynamicParameter('func()')]),
);
Assert::equal(
	new Call(null, 'implode', [['text', new DynamicParameter('func()'), '']]),
	Helpers::expand('text%key%', ['key' => new DynamicParameter('func()')]),
);

// %param% is expanded in every slot of a Statement (entity + arguments)
Assert::equal(
	new Statement('Foo', ['hello', 2]),
	Helpers::expand(new Statement('%cls%', ['%arg%', 2]), ['cls' => 'Foo', 'arg' => 'hello']),
);

// %param% is expanded in every slot of a first-class callable (target + name)
Assert::equal(
	new PartialCall('Foo', 'bar'),
	Helpers::expand(new PartialCall('%cls%', '%m%'), ['cls' => 'Foo', 'm' => 'bar']),
);

Assert::same(
	'own',
	Helpers::expand('%parameters%', ['key1' => 'hello', 'parameters' => 'own']),
);

// spread items shift the positions that follow, including a gap left by an omitted argument
Assert::same(
	[0 => 'a', 'k' => 'v', 1 => 'b', 3 => 'c'],
	Helpers::expand([new Statement('...', ['%list%']), 2 => 'c'], ['list' => ['a', 'k' => 'v', 'b']]),
);
Assert::same(
	[0 => 'x', 2 => 'c'],
	Helpers::expand(['x', new Statement('...', ['%list%']), 3 => 'c'], ['list' => []]),
);


Assert::exception(
	fn() => Helpers::expand('%parameters%', ['key1' => 'hello']),
	Nette\DeprecatedException::class,
	'%parameters% is deprecated, use @container::getParameters()',
);

Assert::exception(
	fn() => Helpers::expand('%missing%', []),
	Nette\InvalidArgumentException::class,
	"Missing parameter 'missing'.",
);

Assert::exception(
	fn() => Helpers::expand(['services' => ['foo' => new Statement('Foo', ['%missing%'])]], []),
	Nette\InvalidArgumentException::class,
	"Missing parameter 'missing' in 'services\u{a0}›\u{a0}foo\u{a0}›\u{a0}0'.",
);

Assert::exception(
	fn() => Helpers::expand(['a' => '%b%'], ['b' => '%missing%'], true, ['parameters']),
	Nette\InvalidArgumentException::class,
	"Missing parameter 'missing' in 'parameters\u{a0}›\u{a0}a'.",
);

Assert::exception(
	fn() => Helpers::expand(['a' => 'x%b%'], ['b' => 'y%missing%'], true, ['parameters']),
	Nette\InvalidArgumentException::class,
	"Missing parameter 'missing' in 'parameters\u{a0}›\u{a0}a'.",
);

Assert::exception(
	fn() => Helpers::expand('%key1%a', ['key1' => ['key2' => 123]]),
	Nette\InvalidArgumentException::class,
	"Unable to concatenate non-scalar parameter 'key1' into '%key1%a'.",
);

Assert::exception(
	fn() => Helpers::expand('%key1%', ['key1' => '%key2%', 'key2' => '%key1%'], true),
	Nette\InvalidArgumentException::class,
	'Circular reference detected for parameters: %key1%, %key2%',
);

Assert::exception(
	fn() => Helpers::expand('%exp%', [
		'array' => ['a' => '%array%'],
		'exp' => '%array.a%',
	], true),
	Nette\InvalidArgumentException::class,
	'Circular reference detected for parameters: %exp%, %array.a%, %array%',
);
