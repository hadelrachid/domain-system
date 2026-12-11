<?php

declare(strict_types=1);

namespace DomainSystem\Core\Plugin;

use DomainSystem\Core\Contracts\ContainerInterface;
use DomainSystem\Core\Contracts\OsRuntimeInterface;
use Exception;

/**
 * OsRuntime (A Ponte de Execução)
 *
 * Utilizado pelos plugins na Fase 2 para pedir os recursos.
 * Aplica o Princípio do Menor Privilégio: se o plugin não pediu na Fase 1, o Runtime barra!
 */
class OsRuntime implements OsRuntimeInterface
{
    private ContainerInterface $container;
    private OsConnector $connectorManifest;
    private LinkRegistry $linkRegistry;
    private \DomainSystem\Core\Contracts\EventDispatcherInterface $eventDispatcher;

    private string $pluginNamespace = '';

    public function __construct(
        ContainerInterface $container,
        OsConnector $connectorManifest,
        LinkRegistry $linkRegistry,
        \DomainSystem\Core\Contracts\EventDispatcherInterface $eventDispatcher,
        string $pluginNamespace = ''
    ) {
        $this->pluginNamespace = $pluginNamespace;
        $this->container = $container;
        $this->connectorManifest = $connectorManifest;
        $this->linkRegistry = $linkRegistry;
        $this->eventDispatcher = $eventDispatcher;
    }

    /**
     * Entrega a instância de um Link (Serviço) ao Plugin.
     */
    public function getLink(string $linkName)
    {
        $isRequired = in_array($linkName, $this->connectorManifest->getRequiredLinks(), true);
        $isOptional = in_array($linkName, $this->connectorManifest->getOptionalLinks(), true);

        // 🚨 O GUARDIÃO DE PERMISSÕES 🚨
        if (!$isRequired && !$isOptional) {
            throw new Exception("Auditoria de Segurança (Bloqueio): O plugin tentou acessar o Link '{$linkName}', mas não o requisitou durante a Fase de Registro.");
        }

        if ($isOptional) {
            if (!$this->linkRegistry->hasLink($linkName)) {
                return null;
            }
            try {
                return $this->linkRegistry->resolve($linkName);
            } catch (\Throwable) {
                return null;
            }
        }

        return $this->linkRegistry->resolve($linkName);
    }

    /**
     * Permite ao plugin injetar visual/dado em um Slot que ele pediu acesso.
     */
    public function contributeTo(string $slotName, mixed $payload): void
    {
        // 🚨 O GUARDIÃO DE PERMISSÕES 🚨
        if (!in_array($slotName, $this->connectorManifest->getRequestedSlots(), true)) {
            throw new Exception("Auditoria de Segurança (Bloqueio): O plugin tentou modificar o Slot visual '{$slotName}', mas não pediu permissão no registro.");
        }
    }

    /**
     * Permite ao plugin executar um código (callback) quando o evento acontecer.
     */
    public function onHook(string $hookName, callable $callback, int $priority = 0): void
    {
        // 🚨 O GUARDIÃO DE PERMISSÕES 🚨
        if (!in_array($hookName, $this->connectorManifest->getListenedHooks(), true)) {
            throw new Exception("Auditoria de Segurança (Bloqueio): O plugin tentou escutar o Evento/Hook '{$hookName}', mas não declarou intenção no registro.");
        }

        // Repassa para o EventDispatcher real do Kernel
        $this->eventDispatcher->addListener($hookName, $callback, $priority);
    }

    /**
     * Permite ao plugin avisar o sistema que algo aconteceu.
     */
    public function dispatchHook(string $hookName, mixed ...$payload): void
    {
        // 🚨 O GUARDIÃO DE PERMISSÕES 🚨
        if (!in_array($hookName, $this->connectorManifest->getProvidedHooks(), true)) {
            throw new Exception("Auditoria de Segurança (Bloqueio): O plugin tentou disparar o Evento/Hook '{$hookName}', mas não declarou que o forneceria no registro.");
        }

        // Repassa para o EventDispatcher real do Kernel
        $this->eventDispatcher->dispatch($hookName, ...$payload);
    }

    /**
     * Permite ao plugin aplicar modificações sobre um valor usando filtros.
     */
    public function applyFilter(string $filterName, mixed $value, mixed ...$args): mixed
    {
        // 🚨 O GUARDIÃO DE PERMISSÕES 🚨
        if (!in_array($filterName, $this->connectorManifest->getProvidedHooks(), true)) {
            throw new Exception("Auditoria de Segurança (Bloqueio): O plugin tentou aplicar o filtro '$filterName', mas não declarou que o forneceria no registro.");
        }

        // Repassa para o EventDispatcher real do Kernel
        if (method_exists($this->eventDispatcher, 'applyFilters')) {
            return $this->eventDispatcher->applyFilters($filterName, $value, ...$args);
        }

        return $value;
    }

    public function bind(string $abstract, callable|string $concrete): void
    {
        $normalized = $this->assertPluginNamespaceBoundary($abstract, 'bind', false);
        $this->container->bind($normalized, $concrete);
    }

    public function singleton(string $abstract, callable|string $concrete): void
    {
        $normalized = $this->assertPluginNamespaceBoundary($abstract, 'singleton', false);
        $this->container->singleton($normalized, $concrete);
    }

    public function make(string $class)
    {
        $normalized = $this->assertPluginNamespaceBoundary($class, 'make', true);
        return $this->container->make($normalized);
    }

    /** Plugins oficiais de plataforma (Ring 2) autorizados a implementar contratos de extensão do Core */
    private const PLATFORM_RING2_PLUGINS = [
        'domainsystem\\plugins\\pages\\',
        'domainsystem\\plugins\\settings\\',
        'domainsystem\\plugins\\cookie_consent\\',
        'domainsystem\\plugins\\nobreak_shield\\',
        'domainsystem\\plugins\\visual_themes\\',
        'domainsystem\\plugins\\flextheme\\',
        'domainsystem\\plugins\\seo\\',
        'domainsystem\\plugins\\marketplace\\',
    ];

    /** Contratos críticos do Kernel que NENHUM plugin (Ring 2 ou Ring 3) pode sobrescrever via bind/singleton */
    private const PROTECTED_CORE_CONTRACTS = [
        'domainsystem\\core\\contracts\\containerinterface',
        'domainsystem\\core\\contracts\\sessionmanagerinterface',
        'domainsystem\\core\\contracts\\authserviceinterface',
        'domainsystem\\core\\contracts\\accesscontrolinterface',
        'domainsystem\\core\\contracts\\eventdispatcherinterface',
        'domainsystem\\core\\contracts\\databaseconnectioninterface',
        'domainsystem\\core\\contracts\\jsonstoreinterface',
        'domainsystem\\core\\contracts\\osruntimeinterface',
        'domainsystem\\core\\contracts\\osconnectorinterface',
    ];

    /**
     * Barreira de isolamento Ring 3 case-insensitive: impede sobrescrita ou acesso direto
     * ao núcleo (`DomainSystem\Core\*`), SystemApps ou namespaces de outros plugins.
     * SystemApps Ring 1 (`DomainSystem\SystemApps\*`) preservam permissão de registrar contratos do Core,
     * e plugins oficiais de plataforma (Ring 2) podem registrar contratos de extensão não-críticos
     * em `DomainSystem\Core\Contracts\*` e `DomainSystem\Core\Theme\Parts\Contracts\*`.
     */
    private function assertPluginNamespaceBoundary(string $class, string $operation, bool $enforceWhenEmptyNamespace): string
    {
        $normalized = ltrim($class, '\\');
        $lower = strtolower($normalized);
        $ownPrefix = strtolower(ltrim($this->pluginNamespace, '\\'));
        if ($ownPrefix !== '') {
            if (!str_contains($ownPrefix, '\\')) {
                $ownPrefix = 'domainsystem\\plugins\\' . $ownPrefix . '\\';
            } else {
                $ownPrefix = rtrim($ownPrefix, '\\') . '\\';
            }
        }

        $isRingOneSystemApp = $ownPrefix !== '' && str_starts_with($ownPrefix, 'domainsystem\\systemapps\\');
        if ($isRingOneSystemApp && !$enforceWhenEmptyNamespace) {
            return $normalized;
        }
        if ($ownPrefix === '' && !$enforceWhenEmptyNamespace) {
            return $normalized;
        }

        $isPlatformRingTwo = $ownPrefix !== '' && in_array($ownPrefix, self::PLATFORM_RING2_PLUGINS, true);
        $isExtensibleCoreContract = str_starts_with($lower, 'domainsystem\\core\\contracts\\')
            || str_starts_with($lower, 'domainsystem\\core\\theme\\parts\\contracts\\');
        if (
            $isPlatformRingTwo
            && !$enforceWhenEmptyNamespace
            && $isExtensibleCoreContract
            && !in_array($lower, self::PROTECTED_CORE_CONTRACTS, true)
        ) {
            return $normalized;
        }

        if (str_starts_with($lower, 'domainsystem\\core\\')) {
            throw new \Exception("Auditoria de Seguranca: Um Plugin Ring 3 nao pode executar {$operation}() em Core classes diretamente. Use getLink().");
        }

        $ringZeroAppsPrefix = 'domainsystem\\systemapps\\';
        if (str_starts_with($lower, $ringZeroAppsPrefix) || str_starts_with($lower, 'domainsystem\\plugins\\')) {
            if ($ownPrefix === '' || !str_starts_with($lower, $ownPrefix)) {
                throw new \Exception("Auditoria de Seguranca: Isolamento quebrado. Nao e permitido executar {$operation}() em classes de outros plugins ou SystemApps diretamente ($class). Use getLink().");
            }
        }

        return $normalized;
    }

    public function has(string $abstract): bool
    {
        return $this->container->has($abstract);
    }

    public function hasLink(string $linkName): bool
    {
        return $this->linkRegistry->hasLink($linkName);
    }

    public function registerCapability(string $slug, string $context = ''): void
    {
        try {
            $repo = $this->container->make(\DomainSystem\Core\Contracts\CapabilityRegistrarInterface::class);
            $repo->registerCapability($slug, $context);
        } catch (\Exception $e) {
            // Silently ignore if Auth plugin is not active/available yet
        }
    }
}
