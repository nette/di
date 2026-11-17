<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\Bridges\DITracy;

use Nette;
use Nette\DI\Container;
use Tracy;


/**
 * Dependency injection container panel for Debugger Bar.
 */
class ContainerPanel implements Tracy\IBarPanel
{
	public static ?float $compilationTime = null;
	private readonly Nette\DI\Container $container;
	private readonly ?float $elapsedTime;


	public function __construct(Container $container)
	{
		$this->container = $container;
		$this->elapsedTime = self::$compilationTime
			? microtime(as_float: true) - self::$compilationTime
			: null;
	}


	/**
	 * Renders tab.
	 */
	public function getTab(): string
	{
		return Nette\Utils\Helpers::capture(function () {
			$elapsedTime = $this->elapsedTime;
			require __DIR__ . '/dist/tab.phtml';
		});
	}


	/**
	 * Renders panel.
	 */
	public function getPanel(): string
	{
		$rc = new \ReflectionClass($this->container);

		$services = $this->container->getServiceDescriptors();
		ksort($services, SORT_NATURAL);

		return Nette\Utils\Helpers::capture(function () use ($rc, $services) {
			$container = $this->container;
			$file = $rc->getFileName();
			$parameters = $rc->getMethod('getStaticParameters')->getDeclaringClass()->getName() === Container::class
				? null
				: self::hideSecrets($container->getParameters(), $container->getSecretParameterNames());
			$keysToHide = Tracy\Debugger::getBlueScreen()->keysToHide;
			require __DIR__ . '/dist/panel.phtml';
		});
	}


	/**
	 * Wraps the values of secret parameters so that the dump does not show them.
	 * @param  mixed[]  $parameters
	 * @param  list<string>  $names
	 * @return mixed[]
	 */
	private static function hideSecrets(array $parameters, array $names): array
	{
		foreach ($names as $name) {
			$ref = &Nette\Utils\Arrays::getRef($parameters, explode('.', $name));
			$ref = new \SensitiveParameterValue($ref);
			unset($ref);
		}

		return $parameters;
	}
}
