<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\DI;

use Nette;
use Nette\DI\Compiler\{DependencyChecker, PhpGenerator};
use Nette\Schema;
use function array_key_exists, count, in_array, is_array, sprintf;


/**
 * DI container compiler.
 * @phpstan-type HookEntry array{callback: \Closure, extension: CompilerExtension|null, before: string|string[]|null, after: string|string[]|null}
 */
class Compiler
{
	private const
		Services = 'services',
		Parameters = 'parameters',
		DI = 'di';

	/** @var CompilerExtension[] */
	private array $extensions = [];

	/** @var array<string, mixed> */
	private array $config = [];

	/** @var array<string, array<mixed[]>> [section => array[]] */
	private array $configs = [];
	private string $sources = '';
	private DependencyChecker $dependencies;
	private string $className = 'Container';

	/** @var array<string, list<HookEntry>> */
	private array $hooks = [];

	/** the phase whose hooks are currently being drained, or null */
	private ?Phase $runningPhase = null;

	/** @var array<string, true> phases whose hooks have been drained */
	private array $finishedPhases = [];

	private ?Nette\PhpGenerator\ClassType $class = null;


	public function __construct(
		private readonly ContainerBuilder $builder = new ContainerBuilder,
	) {
		$this->dependencies = new DependencyChecker;
		$this->addExtension(self::Services, new Extensions\ServicesExtension);
		$this->addExtension(self::Parameters, new Extensions\ParametersExtension($this->configs));
	}


	/**
	 * Adds a compiler extension. Pass null as name to auto-assign a name.
	 */
	public function addExtension(?string $name, CompilerExtension $extension): static
	{
		if ($name === null) {
			$name = '_' . count($this->extensions);
		} elseif (isset($this->extensions[$name])) {
			throw new Nette\InvalidArgumentException(sprintf("Name '%s' is already used or reserved.", $name));
		}

		$lname = strtolower($name);
		foreach (array_keys($this->extensions) as $nm) {
			if ($lname === strtolower((string) $nm)) {
				throw new Nette\InvalidArgumentException(sprintf(
					"Name of extension '%s' has the same name as '%s' in a case-insensitive manner.",
					$name,
					$nm,
				));
			}
		}

		$this->extensions[$name] = $extension->setCompiler($this, $name);
		return $this;
	}


	/**
	 * Returns all registered extensions, optionally filtered by class or interface.
	 * @template T of object
	 * @param  class-string<T>|null  $type
	 * @return ($type is null ? array<string, CompilerExtension> : array<string, CompilerExtension&T>)
	 */
	public function getExtensions(?string $type = null): array
	{
		return $type
			? array_filter($this->extensions, fn($item): bool => $item instanceof $type)
			: $this->extensions;
	}


	/**
	 * Registers a hook for given phase. Hooks run in registration order unless before/after constraints dictate otherwise.
	 * @param  string|string[]|null  $before
	 * @param  string|string[]|null  $after
	 * @internal
	 */
	public function addHook(
		Phase $phase,
		\Closure $callback,
		?CompilerExtension $extension = null,
		string|array|null $before = null,
		string|array|null $after = null,
	): void
	{
		$targets = [...(array) $before, ...(array) $after];
		if ($phase === $this->runningPhase) {
			throw new Nette\InvalidStateException("Cannot schedule a hook into phase {$phase->name} while it is running (it would be silently dropped); schedule it into a later phase.");
		} elseif (isset($this->finishedPhases[$phase->value])) {
			throw new Nette\InvalidStateException("Cannot schedule a hook into phase {$phase->name}, which has already finished (it would be silently dropped); schedule it into a later phase.");
		} elseif ($phase === Phase::Setup && $targets) {
			throw new Nette\InvalidStateException('Setup phase ordering is declared via #[Hook] attributes (which order the extensions), not via before/after on a manual hook() call.');
		} elseif (
			$phase === Phase::Register
			&& array_filter($targets, fn($target) => is_a($target, Extensions\ServicesExtension::class, allow_string: true))
		) {
			throw new Nette\InvalidStateException("A Register hook cannot be ordered relative to ServicesExtension, which loads section 'services' only after the Register phase; use phase Discover or Modify instead.");
		}

		$this->hooks[$phase->value][] = [
			'callback' => $callback,
			'extension' => $extension,
			'before' => $before,
			'after' => $after,
		];
	}


	public function getContainerBuilder(): ContainerBuilder
	{
		return $this->builder;
	}


	/**
	 * Sets the class name of the generated container.
	 */
	public function setClassName(string $className): static
	{
		$this->className = $className;
		return $this;
	}


	/**
	 * Adds new configuration. Once the parameters are expanded, the configuration is expanded on adding.
	 * @param  array<string, mixed>  $config
	 */
	public function addConfig(array $config): static
	{
		if (isset($this->config[self::Parameters])) { // the parameters are expanded as soon as their section is processed
			if (array_key_exists(self::Parameters, $config)) {
				throw new Nette\InvalidStateException("Section 'parameters' cannot be added once the parameters are expanded.");
			}

			$config = Helpers::expand($config, $this->builder->parameters);
		}

		foreach ($config as $section => $data) {
			$this->configs[$section][] = $data;
		}

		$this->sources .= "// source: array\n";
		return $this;
	}


	/**
	 * Adds new configuration from file.
	 */
	public function loadConfig(string $file, ?Config\Loader $loader = null): static
	{
		$sources = $this->sources . "// source: $file\n";
		$loader ??= new Config\Loader;
		foreach ($loader->load($file, merge: false) as $data) {
			$this->addConfig($data);
		}

		$this->dependencies->add($loader->getDependencies());
		$this->sources = $sources;
		return $this;
	}


	/**
	 * Returns configuration.
	 * @return array<string, mixed>
	 * @deprecated
	 */
	public function getConfig(): array
	{
		return $this->config;
	}


	/**
	 * Sets the names of dynamic parameters. A name given as a list of keys addresses
	 * a value nested inside a parameter (its runtime name is the dot-joined path).
	 * @param  array<string|list<string>>  $names
	 */
	public function setDynamicParameterNames(array $names): static
	{
		assert($this->extensions[self::Parameters] instanceof Extensions\ParametersExtension);
		$this->extensions[self::Parameters]->dynamicParams = $names;
		return $this;
	}


	/**
	 * Adds dependencies to the list.
	 * @param array<\ReflectionClass<object>|\ReflectionFunctionAbstract|string>  $deps
	 */
	public function addDependencies(array $deps): static
	{
		$this->dependencies->add(array_filter($deps));
		return $this;
	}


	/**
	 * Exports dependencies.
	 * @return array{int, array<string, int|false>, array<string, int|false>, string[], string[], string}
	 */
	public function exportDependencies(): array
	{
		return $this->dependencies->export();
	}


	/**
	 * Adds a tag to export from the container.
	 */
	public function addExportedTag(string $tag): static
	{
		if (isset($this->extensions[self::DI])) {
			assert($this->extensions[self::DI] instanceof Extensions\DIExtension);
			$this->extensions[self::DI]->exportedTags[$tag] = true;
		}

		return $this;
	}


	/**
	 * Adds a type to export from the container.
	 * @param  class-string  $type
	 */
	public function addExportedType(string $type): static
	{
		if (isset($this->extensions[self::DI])) {
			assert($this->extensions[self::DI] instanceof Extensions\DIExtension);
			$this->extensions[self::DI]->exportedTypes[$type] = true;
		}

		return $this;
	}


	/**
	 * Compiles the container and returns the generated PHP code.
	 */
	public function compile(): string
	{
		$this->hooks = $this->finishedPhases = [];
		$this->processExtensions();

		foreach ([Phase::Discover, Phase::Modify] as $phase) {
			$this->runPhase($phase);
		}

		$this->builder->complete();
		return $this->generateCode();
	}


	/**
	 * Processes extensions: validates config, calls registerHooks() and runs the Setup and
	 * Register phases. Extensions are initialised in the order of their Setup hooks, each running
	 * its Setup hooks right away; a Setup hook may add extensions, hence the loop. The services:
	 * section is loaded last, once all definitions of extensions are visible.
	 * @internal
	 */
	public function processExtensions(): void
	{
		$initialized = [];
		while ($new = array_diff_key($this->extensions, $initialized, $this->getExtensions(Extensions\ServicesExtension::class))) {
			if ($initialized) {
				$this->checkLateSetupConstraints($initialized, $new);
			}

			foreach ($this->sortExtensionsBySetupHooks($new) as $name) {
				$this->initExtension($name);
				$this->runPhaseForExtension(Phase::Setup, $this->extensions[$name]);
			}

			$initialized += $new;
		}

		$this->finishedPhases[Phase::Setup->value] = true;
		$services = $this->getExtensions(Extensions\ServicesExtension::class);
		$this->runPhase(Phase::Register);

		if ($extra = array_diff_key($this->extensions, $initialized, $services)) {
			throw new Nette\DeprecatedException(sprintf(
				"Extensions '%s' were added while container was being compiled.",
				implode("', '", array_keys($extra)),
			));
		}

		foreach ($services as $name => $extension) {
			$this->initExtension($name);
			$extension->loadConfiguration();
		}

		foreach ($this->extensions as $extension) {
			$this->dependencies->add(array_filter([new \ReflectionClass($extension)->getFileName()]));
		}

		if ($extra = key(array_diff_key($this->configs, $this->extensions))) {
			$hint = Nette\Utils\Helpers::getSuggestion(array_keys($this->extensions), $extra);
			throw new InvalidConfigurationException(
				sprintf("Found section '%s' in configuration, but corresponding extension is missing", $extra)
				. ($hint ? ", did you mean '$hint'?" : '.'),
			);
		}
	}


	/**
	 * Validates extension config and calls its registerHooks().
	 */
	private function initExtension(string $name): void
	{
		$extension = $this->extensions[$name];
		$config = $this->processSchema(
			$extension->getConfigSchema(),
			$this->configs[$name] ?? [],
			$name,
			services: $extension instanceof Extensions\ServicesExtension,
		);
		$extension->setConfig($this->config[$name] = $config);
		$extension->registerHooks();
	}


	/**
	 * Extensions added during the Setup phase (e.g. via the extensions: section) are initialised
	 * after all the earlier ones; a Setup constraint demanding otherwise fails loudly instead
	 * of being silently violated.
	 * @param  array<string, CompilerExtension>  $initialized
	 * @param  array<string, CompilerExtension>  $late
	 */
	private function checkLateSetupConstraints(array $initialized, array $late): void
	{
		$matches = fn(CompilerExtension $extension, string $target, string $dir): bool => $target === '*'
			? !in_array('*', $this->getSetupConstraints($extension)[$dir], true)
			: is_a($extension, $target);

		foreach ($late as $name => $extension) {
			foreach ($this->getSetupConstraints($extension)['before'] as $target) {
				if (array_filter($initialized, fn($other) => $matches($other, $target, 'before'))) {
					throw new Nette\InvalidStateException(sprintf(
						"Extension '%s' declares a Setup hook with before: %s, but it was registered too late - the targeted Setup hooks have already run. Register the extension directly instead of dynamically.",
						$name,
						$target === '*' ? "'*'" : $target,
					));
				}
			}
		}

		foreach ($initialized as $name => $extension) {
			foreach ($this->getSetupConstraints($extension)['after'] as $target) {
				if ($found = array_filter($late, fn($other) => $matches($other, $target, 'after'))) {
					throw new Nette\InvalidStateException(sprintf(
						"Extension '%s' declares a Setup hook with after: %s, but extension '%s' was registered too late - the Setup hooks of '%s' have already run. Register extension '%s' directly instead of dynamically.",
						$name,
						$target === '*' ? "'*'" : $target,
						key($found),
						$name,
						key($found),
					));
				}
			}
		}
	}


	/**
	 * Orders extensions by the before/after constraints of their Setup hooks.
	 * @param  array<string, CompilerExtension>  $extensions
	 * @return string[]
	 */
	private function sortExtensionsBySetupHooks(array $extensions): array
	{
		$items = [];
		foreach ($extensions as $name => $extension) {
			$items[$name] = ['owner' => $extension] + $this->getSetupConstraints($extension);
		}

		return Helpers::sortByConstraints($items);
	}


	/**
	 * Collects before/after constraints from all Setup hooks declared via attributes.
	 * @return array{before: string[], after: string[]}
	 */
	private function getSetupConstraints(CompilerExtension $extension): array
	{
		$before = $after = [];
		foreach (Helpers::getHooks($extension) as [, $hook]) {
			if ($hook->phase === Phase::Setup) {
				$before = [...$before, ...(array) $hook->before];
				$after = [...$after, ...(array) $hook->after];
			}
		}

		return ['before' => $before, 'after' => $after];
	}


	/**
	 * Runs all hooks registered for given phase, in constraint order.
	 */
	private function runPhase(Phase $phase): void
	{
		$hooks = $this->sortHooks($this->hooks[$phase->value] ?? []);
		if ($phase === Phase::Modify) {
			$this->builder->resolve(); // so hooks see resolved types
		}

		$this->runningPhase = $phase;
		foreach ($hooks as $hook) {
			($hook['callback'])($phase === Phase::Compile ? $this->class : $this->builder);
			if ($phase === Phase::Modify) {
				$this->builder->resolve(); // re-resolve for definitions added by the hook
			}
		}

		$this->runningPhase = null;
		$this->finishedPhases[$phase->value] = true;
		$this->hooks[$phase->value] = [];
	}


	/**
	 * Runs the phase hooks belonging to a single extension instance, leaving the rest untouched.
	 */
	private function runPhaseForExtension(Phase $phase, CompilerExtension $extension): void
	{
		$run = $keep = [];
		foreach ($this->hooks[$phase->value] ?? [] as $hook) {
			$hook['extension'] === $extension ? $run[] = $hook : $keep[] = $hook;
		}

		$this->hooks[$phase->value] = $keep;
		$this->runningPhase = $phase;
		foreach ($run as $hook) {
			($hook['callback'])($this->builder);
		}

		$this->runningPhase = null;
	}


	/**
	 * Orders hooks by their before/after constraints.
	 * @param  list<HookEntry>  $hooks
	 * @return list<HookEntry>
	 */
	private function sortHooks(array $hooks): array
	{
		$items = array_map(fn($hook) => ['owner' => $hook['extension']] + $hook, $hooks);
		return array_map(fn($i) => $hooks[$i], Helpers::sortByConstraints($items));
	}


	/**
	 * Merges and validates configurations against scheme.
	 * @param  array<mixed[]>  $configs
	 * @return array<string, mixed>|object
	 */
	private function processSchema(
		Schema\Schema $schema,
		array $configs,
		?string $name = null,
		bool $services = false,
	): array|object
	{
		$configs = self::resolveMergingMarkers(array_values($configs), $services);
		$processor = new Schema\Processor;
		$processor->onNewContext[] = function (Schema\Context $context) use ($name) {
			$context->path = $name ? [$name] : [];
			$context->dynamics = &$this->extensions[self::Parameters]->dynamicValidators;
		};
		try {
			$res = $processor->processMultiple($schema, $configs);
		} catch (Schema\ValidationException $e) {
			throw new Nette\DI\InvalidConfigurationException($e->getMessage());
		}

		foreach ($processor->getWarnings() as $warning) {
			trigger_error($warning, E_USER_DEPRECATED);
		}

		return $res;
	}


	/**
	 * Resolves '!' merging markers: a marked key discards its value from earlier configuration layers.
	 * Inside service definitions the marker also translates to the 'reset' option.
	 * @param  list<mixed>  $configs
	 * @return list<mixed>
	 */
	private static function resolveMergingMarkers(array $configs, bool $services): array
	{
		$resets = []; // resets of services whose definition is not an array, so it cannot carry them
		foreach ($configs as $i => $config) {
			/** @var list<list<int|string>> $paths */
			$paths = [];
			if ($config instanceof Config\Replacement) {
				$config = $config->value;
				$paths[] = [];
			} elseif (is_array($config) && isset($config[Config\Helpers::PREVENT_MERGING])) {
				unset($config[Config\Helpers::PREVENT_MERGING]);
				$paths[] = [];
			}

			if (is_array($config)) { // empty section is null
				$config = self::stripMergingMarkers($config, [], $paths);
			}

			if ($services) {
				foreach ($paths as $path) {
					if (count($path) === 1) {
						if (is_array($config[$path[0]])) {
							$config[$path[0]]['reset']['all'] = true;
						} else {
							$resets[$path[0]]['reset']['all'] = true;
						}
					} elseif (count($path) === 2 && in_array($path[1], ['arguments', 'setup', 'tags'], true)) {
						$config[$path[0]]['reset'][$path[1]] = true;
					}
				}
			}

			$configs[$i] = $config;
			foreach ($paths as $path) {
				if (array_filter($path, is_int(...))) {
					continue; // items under a numeric key are appended, an earlier layer holds a different item there
				}

				for ($j = 0; $j < $i; $j++) {
					if ($path === []) {
						$configs[$j] = [];
					} elseif (is_array($configs[$j])) { // a section that is not an array has no path to drop
						self::unsetPath($configs[$j], $path);
					}
				}
			}
		}

		return $resets ? [$resets, ...$configs] : array_values($configs);
	}


	/**
	 * @param  array<mixed>  $config
	 * @param  list<int|string>  $path
	 * @param  list<list<int|string>>  $paths
	 * @return array<mixed>
	 */
	private static function stripMergingMarkers(array $config, array $path, array &$paths): array
	{
		foreach ($config as $key => $val) {
			if ($val instanceof Config\Replacement) {
				$val = $val->value;
				$paths[] = [...$path, $key];
			} elseif (is_array($val) && isset($val[Config\Helpers::PREVENT_MERGING])) {
				unset($val[Config\Helpers::PREVENT_MERGING]);
				$paths[] = [...$path, $key];
			}

			$config[$key] = is_array($val)
				? self::stripMergingMarkers($val, [...$path, $key], $paths)
				: $val;
		}

		return $config;
	}


	/**
	 * @param  array<mixed>  $config
	 * @param  non-empty-list<int|string>  $path
	 */
	private static function unsetPath(array &$config, array $path): void
	{
		$key = array_shift($path);
		if (!$path) {
			unset($config[$key]);
		} elseif (isset($config[$key]) && is_array($config[$key])) {
			self::unsetPath($config[$key], $path);
		}
	}


	/**
	 * Generates the container class from the builder state and runs the Compile phase.
	 * @internal
	 */
	public function generateCode(): string
	{
		$generator = $this->createPhpGenerator();
		$this->class = $class = $generator->generate($this->className);
		$this->dependencies->add($this->builder->getDependencies());

		$this->runPhase(Phase::Compile);

		foreach ($this->extensions as $extension) {
			$generator->addInitialization($class, $extension);
		}

		return $this->sources . "\n" . $generator->toString($class);
	}


	/**
	 * Loads list of service definitions from configuration.
	 * @param  array<mixed>  $configList
	 */
	public function loadDefinitionsFromConfig(array $configList): void
	{
		$configList = Helpers::expand($configList, $this->builder->parameters);
		$extension = $this->extensions[self::Services];
		assert($extension instanceof Extensions\ServicesExtension);
		$config = $this->processSchema($extension->getConfigSchema(), [$configList], services: true);
		assert(is_array($config));
		$extension->loadDefinitions($config);
	}


	protected function createPhpGenerator(): PhpGenerator
	{
		return new PhpGenerator($this->builder);
	}
}
