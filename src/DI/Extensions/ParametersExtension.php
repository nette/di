<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\DI\Extensions;

use Nette;
use Nette\DI\Attributes\Hook;
use Nette\DI\Compiler\DynamicParameter;
use Nette\DI\{ContainerBuilder, DynamicValue, Helpers, Phase, SecretValue};
use Nette\Utils\Arrays;
use function array_key_exists, count, is_array;


/**
 * Processes container parameters and injects them into the generated container.
 */
final class ParametersExtension extends Nette\DI\CompilerExtension
{
	/** @var array<string|list<string>> names of dynamic parameters set by Compiler; a list addresses a nested value by its key path */
	public array $dynamicParams = [];

	/** @var list<array{DynamicParameter, string, list<int|string>}> */
	public array $dynamicValidators = [];

	/** @var array<string, mixed> */
	protected $config = [];

	/** @var list<string> */
	private array $secretParams = [];


	public function __construct(
		/** @var array<string, array<mixed[]>> */
		private array &$compilerConfig,
	) {
	}


	public function getConfigSchema(): Nette\Schema\Schema
	{
		// parameters are a free-form tree merged deeply across layers
		return Nette\Schema\Expect::array()->mergeWith(Nette\DI\Config\Helpers::merge(...));
	}


	#[Hook(Phase::Setup, before: '*')]
	private function expandParameters(ContainerBuilder $builder): void
	{
		$this->loadConfiguration();
	}


	public function loadConfiguration(): void
	{
		$builder = $this->getContainerBuilder();
		$params = $this->config;
		$paths = self::findDynamicValues($params);
		$this->dynamicParams = [...$this->dynamicParams, ...$paths];
		foreach ($paths as $path) {
			$marker = Arrays::get($params, $path);
			if ($marker instanceof SecretValue) {
				$name = implode('.', $path);
				if ($marker->value !== null) {
					throw new Nette\InvalidStateException("Secret parameter '$name' cannot have a value in the configuration, it is supplied when the container is created.");
				}
				$this->secretParams[] = $name;
			}
		}

		foreach ($this->dynamicParamPaths() as $name => $path) {
			$ref = &Arrays::getRef($params, $path);
			$ref = new DynamicParameter('$this->getParameter(' . var_export($name, return: true) . ')');
		}

		unset($ref);
		$builder->parameters = Helpers::expand($params, $params, recursive: true, path: ['parameters']);
		foreach ($this->compilerConfig as $section => $layers) {
			foreach ($layers as $i => $layer) {
				$this->compilerConfig[$section][$i] = Helpers::expand($layer, $builder->parameters, path: [$section]);
			}
		}
	}


	/**
	 * Maps runtime names of dynamic parameters to their key paths. A string entry stands for
	 * itself (a plain top-level name, dots have no special meaning), a list entry addresses
	 * a nested value and its runtime name is the dot-joined path.
	 * @return array<string, list<string>>
	 */
	private function dynamicParamPaths(): array
	{
		$paths = [];
		foreach ($this->dynamicParams as $key) {
			$path = is_array($key) ? array_map(strval(...), $key) : [$key];
			$name = implode('.', $path);
			if (is_array($key) && array_filter($path, fn(string $k): bool => str_contains($k, '.'))) {
				throw new Nette\InvalidStateException("Dynamic parameter cannot be used under a key containing a dot ('$name').");
			} elseif (isset($paths[$name]) && $paths[$name] !== $path) { // a nested value named also by its runtime name
				if (array_key_exists($name, $this->config)) {
					throw new Nette\InvalidStateException("Dynamic parameter '$name' is ambiguous, it is both a top-level parameter and a nested key path.");
				}
				$path = count($path) > 1 ? $path : $paths[$name];
			}
			$paths[$name] = $path;
		}

		foreach ($paths as $name => $path) {
			foreach ($paths as $inner => $innerPath) {
				if (count($innerPath) > count($path) && array_slice($innerPath, 0, count($path)) === $path) {
					throw new Nette\InvalidStateException("Dynamic parameter '$inner' cannot be nested inside dynamic parameter '$name'.");
				}
			}
		}

		return $paths;
	}


	#[Hook(Phase::Compile)]
	private function generateParameters(Nette\PhpGenerator\ClassType $class): void
	{
		$builder = $this->getContainerBuilder();
		$paths = $this->dynamicParamPaths();
		$dynamicParams = $this->collectDynamicParams($builder, $paths);

		$manipulator = new Nette\PhpGenerator\ClassManipulator($class);
		$manipulator->inheritMethod('getStaticParameters')
			->addBody('return ?;', [array_diff_key($builder->parameters, $dynamicParams)]);

		if ($dynamicParams) {
			$this->generateDynamicParameters($manipulator, $dynamicParams, $paths);
		}

		if ($this->secretParams) {
			$manipulator->inheritMethod('getSecretParameterNames')
				->addBody('return ?;', [$this->secretParams]);
		}

		$this->addDynamicValidators();
	}


	/**
	 * @param  array<string, bool>  $dynamicParams
	 * @param  array<string, list<string>>  $paths
	 */
	private function generateDynamicParameters(
		Nette\PhpGenerator\ClassManipulator $manipulator,
		array $dynamicParams,
		array $paths,
	): void
	{
		$builder = $this->getContainerBuilder();
		$resolver = new Nette\DI\Compiler\Resolver($builder);
		$generator = new Nette\DI\Compiler\PhpGenerator($builder);

		$method = $manipulator->inheritMethod('getDynamicParameter');
		$method->addBody('return match($key) {');
		foreach ($dynamicParams as $key => $foo) {
			if ($path = $paths[$key] ?? null) {
				// an explicitly named parameter falls back to its config default
				$default = Arrays::get($this->config, $path, null);
				$value = Helpers::expand($default instanceof DynamicValue ? $default->value : $default, $builder->parameters);
			} else {
				// a key promoted by collectDynamicParams() regenerates its already-expanded subtree
				$value = $builder->parameters[$key] ?? null;
			}
			try {
				$value = $generator->convertArguments($resolver->completeArguments(Helpers::filterArguments([$value])))[0];
				$method->addBody("\t? => ?,", [$key, $value]);
			} catch (Nette\DI\ServiceCreationException $e) {
				$method->addBody("\t? => throw new Nette\\DI\\ServiceCreationException(?),", [$key, $e->getMessage()]);
			}
		}
		$method->addBody("\tdefault => parent::getDynamicParameter(\$key),\n};");

		$preload = array_keys(array_filter($dynamicParams));
		// a nested value is listed within its parent, not under the dotted name holding its runtime value
		$nested = array_keys(array_filter($paths, fn(array $path): bool => count($path) > 1));
		if ($preload || $nested) {
			$method = $manipulator->inheritMethod('getParameters');
			if ($preload) {
				$method->addBody('array_map($this->getParameter(...), ?);', [$preload]);
			}
			if ($nested) {
				$method->addBody('return array_diff_key(parent::getParameters(), array_flip(?));', [$nested]);
			} else {
				$method->addBody('return parent::getParameters();');
			}
		}
	}


	private function addDynamicValidators(): void
	{
		foreach ($this->dynamicValidators as [$param, $expected, $path]) {
			if ($param instanceof DynamicParameter) {
				$this->initialization->addBody(
					'Nette\Utils\Validators::assert(?, ?, ?);',
					[$param, $expected, "dynamic parameter used in '" . implode("\u{a0}›\u{a0}", $path) . "'"],
				);
			}
		}
	}


	/**
	 * Returns the names of dynamic parameters, mapped to whether getParameters() preloads them.
	 * @param  array<string, list<string>>  $paths
	 * @return array<string, bool>
	 */
	private function collectDynamicParams(ContainerBuilder $builder, array $paths): array
	{
		$dynamicParams = array_map(fn(array $path): bool => count($path) === 1, $paths);
		foreach ($builder->parameters as $key => $value) {
			$value = [$value];
			array_walk_recursive($value, function ($val) use (&$dynamicParams, $key): void {
				if ($val instanceof DynamicParameter) {
					$dynamicParams[$key] ??= true;
				} elseif ($val instanceof Nette\DI\Expression) {
					$dynamicParams[$key] = false;
				}
			});
		}
		return $dynamicParams;
	}


	/**
	 * Finds DynamicValue markers anywhere in the tree and returns their key paths.
	 * @param  array<string|int, mixed>  $params
	 * @param  list<string>  $path
	 * @return list<list<string>>
	 */
	private static function findDynamicValues(array $params, array $path = []): array
	{
		$found = [];
		foreach ($params as $key => $value) {
			$keyPath = [...$path, (string) $key];
			if ($value instanceof DynamicValue) {
				$found[] = $keyPath;
			} elseif (is_array($value)) {
				$found = [...$found, ...self::findDynamicValues($value, $keyPath)];
			}
		}

		return $found;
	}
}
