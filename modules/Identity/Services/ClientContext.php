<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

/**
 * Where this request keeps what lasts between requests: the browser session,
 * or the row of the device whose token signed the request. A token request
 * never opens a session.
 */
class ClientContext
{
    private ?Device $device = null;

    /** @var array<string, mixed> the device's state as changed by this request */
    private array $state = [];

    /**
     * Keeps this request's state on the device instead of in the session.
     */
    public function useDevice(Device $device): void
    {
        $this->device = $device;
        $this->state  = $device->state;
    }

    /** The device that signed this request; null for a browser. */
    public function device(): ?Device
    {
        return $this->device;
    }

    public function get(string $key): mixed
    {
        if ($this->device === null) {
            return session($key);
        }

        return $this->state[$key] ?? null;
    }

    /**
     * @param array<string, mixed> $values
     */
    public function set(array $values): void
    {
        if ($this->device === null) {
            session()->set($values);

            return;
        }

        $this->state = array_replace($this->state, $values);
        $this->save();
    }

    public function remove(string $key): void
    {
        if ($this->device === null) {
            session()->remove($key);

            return;
        }

        if (array_key_exists($key, $this->state)) {
            unset($this->state[$key]);
            $this->save();
        }
    }

    /**
     * A new session id after a change of privilege. A device has no id to
     * steal: its token is the credential.
     */
    public function renew(): void
    {
        if ($this->device === null) {
            session()->regenerate(true);
        }
    }

    private function save(): void
    {
        service('devices')->saveState($this->device->id, $this->state);
    }
}
