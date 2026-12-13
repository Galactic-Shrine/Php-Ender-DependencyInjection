<?php

declare(strict_types=1);

namespace GalacticShrine\Ender\DependencyInjection;

use Closure;
use GalacticShrine\Ender\DependencyInjection\Exception\ContainerException;
use GalacticShrine\Ender\DependencyInjection\Exception\ServiceNotFoundException;
use ReflectionClass;
use ReflectionNamedType;

/** Lazy, shared-by-default container with opt-in constructor autowiring. */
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
    /** @var array<string, class-string> */
    private array $Types = [];
    /** @var array<class-string, true> Discovered classes already registered under explicit service IDs. */
    private array $NamedTypes = [];

    public function Set(string $Id, mixed $Instance): void
    {
        $this->AssertId($Id);
        $this->Instances[$Id] = $Instance;
        unset($this->Factories[$Id], $this->Types[$Id]);
    }

    /** @param Closure(self): mixed $Factory */
    public function Factory(string $Id, Closure $Factory, bool $Shared = true, ?string $Class = null): void
    {
        $this->AssertId($Id);
        $this->Factories[$Id] = $Shared ? static function (self $Container) use ($Factory, $Id): mixed {
            $Value = $Factory($Container);
            $Container->Instances[$Id] = $Value;
            return $Value;
        } : $Factory;
        unset($this->Instances[$Id]);
        if ($Class === null) { unset($this->Types[$Id]); }
        else { $this->Types[$Id] = ltrim($Class, '\\'); }
    }

    /** Explicit service cleanup for dynamically scoped integrations. */
    public function Remove(string $Id): void
    {
        $this->AssertId($Id);
        unset($this->Factories[$Id], $this->Instances[$Id], $this->Aliases[$Id], $this->Types[$Id], $this->NamedTypes[$Id]);
    }

    public function Alias(string $Alias, string $Target): void
    {
        $this->AssertId($Alias);
        $this->AssertId($Target);
        $this->Aliases[$Alias] = $Target;
    }

    public function Has(string $Id): bool
    {
        try {
            $Id = $this->ResolveAlias($Id);
            return $this->HasDefinition($Id) || isset($this->NamedTypes[$Id]) && $this->FindType($Id) !== null;
        } catch (ContainerException) { return false; }
    }

    public function Get(string $Id): mixed
    {
        $Id = $this->ResolveAlias($Id);
        if (array_key_exists($Id, $this->Instances)) {
            return $this->Instances[$Id];
        }
        if (!isset($this->Factories[$Id]) && isset($this->NamedTypes[$Id])) {
            return $this->GetByType($Id);
        }
        $Factory = $this->Factories[$Id] ?? throw ServiceNotFoundException::ForPublicMessage('ender.container.service_missing', 'The requested service is unavailable.', 'Service not found: ' . $Id);
        if (isset($this->Resolving[$Id])) {
            throw ContainerException::ForPublicMessage('ender.container.circular_service', 'Services form a circular dependency.', 'Circular service dependency: ' . implode(' -> ', [...array_keys($this->Resolving), $Id]));
        }
        $this->Resolving[$Id] = true;
        try { return $Factory($this); }
        finally { unset($this->Resolving[$Id]); }
    }

    /** Registers an application class without resolving its dependencies. */
    public function Autowire(ReflectionClass $Class): void
    {
        $Name = $Class->getName();
        if (!$Class->isInstantiable() || $this->Has($Name) || isset($this->Aliases[$Name])) { return; }
        foreach ($this->ServiceTypes() as $Type) {
            if (strcasecmp($Type, $Name) === 0) {
                $this->NamedTypes[$Name] = true;
                return;
            }
        }

        $this->Factory($Name, static function (self $Services) use ($Class): object {
            $Arguments = [];
            foreach ($Class->getConstructor()?->getParameters() ?? [] as $Parameter) {
                if ($Parameter->isVariadic()) { continue; }
                $Type = $Parameter->getType();
                if ($Type instanceof ReflectionNamedType && !$Type->isBuiltin() && !$Parameter->isPassedByReference()) {
                    $DeclaringClass = $Parameter->getDeclaringClass();
                    $Name = match ($Type->getName()) {
                        'self' => $DeclaringClass->getName(),
                        'parent' => $DeclaringClass->getParentClass()->getName(),
                        default => $Type->getName(),
                    };
                    $Id = $Services->FindType($Name);
                    if ($Id !== null) {
                        $Arguments[] = $Services->GetTyped($Id, $Name);
                        continue;
                    }
                }
                if ($Parameter->isDefaultValueAvailable() && !$Parameter->isPassedByReference()) {
                    $Arguments[] = $Parameter->getDefaultValue();
                    continue;
                }
                throw ContainerException::ForPublicMessage(
                    'ender.container.autowire_missing',
                    'A constructor dependency requires explicit configuration.',
                    sprintf('Cannot wire %s::__construct($%s). Define the argument or register a service for its type.',
                        $Class->getName(), $Parameter->getName()),
                );
            }
            return $Class->newInstanceArgs($Arguments);
        }, Class: $Name);
    }

    public function GetByType(string $Type): object
    {
        $Id = $this->FindType($Type) ?? throw ServiceNotFoundException::ForPublicMessage(
            'ender.container.service_missing', 'The requested service is unavailable.', 'No service implements ' . $Type,
        );
        return $this->GetTyped($Id, $Type);
    }

    private function FindType(string $Type): ?string
    {
        if ($this->HasDefinition($Type) || isset($this->Aliases[$Type])) { return $Type; }
        $Types = $this->ServiceTypes();
        if (isset($this->NamedTypes[$Type])) {
            $Declared = array_filter($Types, static fn (string $Class): bool => strcasecmp($Class, $Type) === 0);
            if ($Declared !== []) { $Types = $Declared; }
        }
        $Matches = [];
        foreach ($Types as $Id => $Class) {
            if (is_a($Class, $Type, true)) { $Matches[] = $Id; }
        }
        if (count($Matches) > 1) {
            sort($Matches, SORT_STRING);
            throw ContainerException::ForPublicMessage(
                'ender.container.autowire_ambiguous',
                'Multiple services match a constructor dependency.',
                sprintf('Multiple services implement %s: %s. Bind the type explicitly.', $Type, implode(', ', $Matches)),
            );
        }
        return $Matches[0] ?? null;
    }

    private function GetTyped(string $Id, string $Type): object
    {
        $Value = $this->Get($Id);
        if (!$Value instanceof $Type) {
            throw ContainerException::ForPublicMessage(
                'ender.container.autowire_type_mismatch',
                'A configured service is incompatible with its required type.',
                sprintf('Service %s must provide %s, got %s.', $Id, $Type, get_debug_type($Value)),
            );
        }
        return $Value;
    }

    private function ServiceTypes(): array
    {
        $Types = $this->Types;
        foreach ($this->Instances as $Id => $Instance) {
            if (!isset($this->Factories[$Id]) && is_object($Instance)) { $Types[$Id] = $Instance::class; }
        }
        return array_diff_key($Types, $this->Aliases);
    }

    private function HasDefinition(string $Id): bool
    {
        return array_key_exists($Id, $this->Instances) || isset($this->Factories[$Id]);
    }

    private function ResolveAlias(string $Id): string
    {
        $Seen = [];
        while (isset($this->Aliases[$Id])) {
            if (isset($Seen[$Id])) {
                throw ContainerException::ForPublicMessage('ender.container.circular_alias', 'Service aliases form a cycle.', 'Circular alias: ' . $Id);
            }
            $Seen[$Id] = true;
            $Id = $this->Aliases[$Id];
        }
        return $Id;
    }

    private function AssertId(string $Id): void
    {
        if ($Id === '') { throw ContainerException::ForPublicMessage('ender.container.service_id_empty', 'A service identifier is required.', 'Service identifier cannot be empty.'); }
    }
}
