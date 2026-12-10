<?php

declare(strict_types=1);

namespace DomainSystem\Core\Events;

use DomainSystem\Core\Contracts\EventDispatcherInterface;
use DomainSystem\Core\Exceptions\DomainSystemException;

class EventDispatcher implements EventDispatcherInterface
{
    private const MAX_RECURSION_DEPTH = 16;

    private array $listeners = [];

    /** @var array<string, int> */
    private array $dispatchDepth = [];

    public function addListener(string $eventName, callable $listener, int $priority = 10): void
    {
        $this->listeners[$eventName][$priority][] = $listener;
    }

    public function removeListener(string $eventName, callable $listener): void
    {
        if (!isset($this->listeners[$eventName])) {
            return;
        }

        foreach ($this->listeners[$eventName] as $priority => $listenersGroup) {
            foreach ($listenersGroup as $key => $registeredListener) {
                if ($registeredListener === $listener) {
                    unset($this->listeners[$eventName][$priority][$key]);
                }
            }
        }
    }

    public function dispatch(string $eventName, ...$args): void
    {
        if (!isset($this->listeners[$eventName])) {
            return;
        }

        $depth = ($this->dispatchDepth[$eventName] ?? 0) + 1;
        if ($depth > self::MAX_RECURSION_DEPTH) {
            error_log("[EventDispatcher] Recursion depth limit (" . self::MAX_RECURSION_DEPTH . ") reached for event '{$eventName}'.");
            return;
        }
        $this->dispatchDepth[$eventName] = $depth;

        try {
            ksort($this->listeners[$eventName]);

            foreach ($this->listeners[$eventName] as $priority => $listenersGroup) {
                foreach ($listenersGroup as $listener) {
                    call_user_func_array($listener, $args);
                }
            }
        } finally {
            $this->dispatchDepth[$eventName] = max(0, ($this->dispatchDepth[$eventName] ?? 1) - 1);
            if ($this->dispatchDepth[$eventName] === 0) {
                unset($this->dispatchDepth[$eventName]);
            }
        }
    }

    public function applyFilters(string $filterName, mixed $value, ...$args): mixed
    {
        if (!isset($this->listeners[$filterName])) {
            return $value;
        }

        $depth = ($this->dispatchDepth[$filterName] ?? 0) + 1;
        if ($depth > self::MAX_RECURSION_DEPTH) {
            error_log("[EventDispatcher] Recursion depth limit (" . self::MAX_RECURSION_DEPTH . ") reached for filter '{$filterName}'.");
            return $value;
        }
        $this->dispatchDepth[$filterName] = $depth;

        try {
            ksort($this->listeners[$filterName]);

            foreach ($this->listeners[$filterName] as $priority => $listenersGroup) {
                foreach ($listenersGroup as $listener) {
                    $argsToPass = array_merge([$value], $args);
                    $value = call_user_func_array($listener, $argsToPass);
                }
            }
            return $value;
        } finally {
            $this->dispatchDepth[$filterName] = max(0, ($this->dispatchDepth[$filterName] ?? 1) - 1);
            if ($this->dispatchDepth[$filterName] === 0) {
                unset($this->dispatchDepth[$filterName]);
            }
        }
    }
}
