<?php

declare(strict_types=1);

namespace GalacticShrine\Ender\DependencyInjection;

use Closure;
use GalacticShrine\Ender\DependencyInjection\Exception\ContainerException;
use GalacticShrine\Ender\DependencyInjection\Exception\ServiceNotFoundException;

/** Explicit, lazy, shared-by-default container. No autowiring or global state. */
final class Container
{
    /** @var array<string, Closure(self): mixed> */
    private array $Factories = [];
    /** @var array<string, mixed> */
    private array $Instances = [];
    /** @var array<string, string> */
    private array $Aliases = [];
    /** @var array<string, bool> */
    private array $Resolving = [];

    public function Set(string $Id, mixed $Instance): void
    {
        $this->AssertId($Id);
        $this->Instances[$Id] = $Instance;
        unset($this->Factories[$Id]);
    }

    /** @param Closure(self): mixed $Factory */
    public function Factory(string $Id, Closure $Factory, bool $Shared = true): void
    {
        $this->AssertId($Id);
        $this->Factories[$Id] = $Shared ? static function (self $Container) use ($Factory, $Id): mixed {
            $Value = $Factory($Container);
            $Container->Instances[$Id] = $Value;
            return $Value;
        } : $Factory;
        unset($this->Instances[$Id]);
    }

    /** Explicit service cleanup for dynamically scoped integrations. */
    public function Remove(string $Id): void
    {
        $this->AssertId($Id);
        unset($this->Factories[$Id], $this->Instances[$Id], $this->Aliases[$Id]);
    }

    public function Alias(string $Alias, string $Target): void
    {
        $this->AssertId($Alias);
        $this->AssertId($Target);
        $this->Aliases[$Alias] = $Target;
    }

    public function Has(string $Id): bool
    {
        try { $Id = $this->ResolveAlias($Id); }
        catch (ContainerException) { return false; }
        return array_key_exists($Id, $this->Instances) || isset($this->Factories[$Id]);
    }

    public function Get(string $Id): mixed
    {
        $Id = $this->ResolveAlias($Id);
        if (array_key_exists($Id, $this->Instances)) {
            return $this->Instances[$Id];
        }
        $Factory = $this->Factories[$Id] ?? throw new ServiceNotFoundException('Service not found: ' . $Id);
        if (isset($this->Resolving[$Id])) {
            throw new ContainerException('Circular service dependency: ' . implode(' -> ', [...array_keys($this->Resolving), $Id]));
        }
        $this->Resolving[$Id] = true;
        try { return $Factory($this); }
        finally { unset($this->Resolving[$Id]); }
    }

    private function ResolveAlias(string $Id): string
    {
        $Seen = [];
        while (isset($this->Aliases[$Id])) {
            if (isset($Seen[$Id])) {
                throw new ContainerException('Circular alias: ' . $Id);
            }
            $Seen[$Id] = true;
            $Id = $this->Aliases[$Id];
        }
        return $Id;
    }

    private function AssertId(string $Id): void
    {
        if ($Id === '') { throw new ContainerException('Service identifier cannot be empty.'); }
    }
}
