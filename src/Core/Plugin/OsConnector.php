<?php

declare(strict_types=1);

namespace DomainSystem\Core\Plugin;

use DomainSystem\Core\Contracts\OsConnectorInterface;

/**
 * OsConnector (A Ponte de Negociação)
 *
 * Utilizado pelos plugins na Fase 1 para declarar suas intenções ao SO.
 * O SO guarda estas informações para auditar e aprovar os recursos.
 */
class OsConnector implements OsConnectorInterface
{
    private array $requiredLinks = [];
    private array $optionalLinks = [];
    private array $providedLinks = [];
    private array $requestedSlots = [];

    private array $listenedHooks = [];
    private array $providedHooks = [];

    /**
     * O Plugin avisa: "Eu PRECISO deste serviço de outro plugin/core para funcionar."
     */
    public function requireLink(string $linkName): self
    {
        $this->requiredLinks[] = $linkName;
        return $this;
    }

    /**
     * O Plugin avisa: "Eu POSSO consumir este serviço se o plugin provedor estiver ativo,
     * degradando graciosamente para null caso contrário."
     */
    public function optionalLink(string $linkName): self
    {
        $this->optionalLinks[] = $linkName;
        return $this;
    }

    /**
     * O Plugin avisa: "Eu FORNEÇO este serviço para o sistema."
     */
    public function provideLink(string $linkName, string $className): self
    {
        $this->providedLinks[$linkName] = $className;
        return $this;
    }

    /**
     * O Plugin avisa: "Eu QUERO renderizar algo nesta área visual."
     */
    public function requestSlot(string $slotName): self
    {
        $this->requestedSlots[] = $slotName;
        return $this;
    }

    /**
     * O Plugin avisa: "Eu QUERO ser notificado quando X acontecer."
     */
    public function listenHook(string $hookName): self
    {
        $this->listenedHooks[] = $hookName;
        return $this;
    }

    /**
     * O Plugin avisa: "Eu VOU DISPARAR este evento para os outros ouvirem."
     */
    public function provideHook(string $hookName): self
    {
        $this->providedHooks[] = $hookName;
        return $this;
    }

    public function getRequiredLinks(): array
    {
        return $this->requiredLinks;
    }

    public function getOptionalLinks(): array
    {
        return $this->optionalLinks;
    }

    public function getProvidedLinks(): array
    {
        return $this->providedLinks;
    }

    public function getRequestedSlots(): array
    {
        return $this->requestedSlots;
    }

    public function getListenedHooks(): array
    {
        return $this->listenedHooks;
    }

    public function getProvidedHooks(): array
    {
        return $this->providedHooks;
    }
}
