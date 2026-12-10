<?php

declare(strict_types=1);

namespace OCA\InventoryCheck;

use OCP\Capabilities\IPublicCapability;

class Capabilities implements IPublicCapability
{
	public function getCapabilities(): array
	{
		return ['check' => ['attention' => ['facadeVersion' => 1]]];
	}
}
