<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

/**
 * Where this request keeps what lasts between requests: the browser session,
 * or the row of the device whose token signed the request. A token request
 * never opens a session.
 *
 * A browser's requests run one at a time (the session lock); a device's run in
 * parallel, so its row is written key by key, never as a whole.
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

        service('devices')->setState($this->device->id, $values);
        $this->state = array_replace($this->state, $values);
    }

    public function remove(string $key): void
    {
        if ($this->device === null) {
            session()->remove($key);

            return;
        }

        service('devices')->removeState($this->device->id, $key);
        unset($this->state[$key]);
    }

    /**
     * Changes fields of the array under $key while its $match fields still hold
     * these values, so that a request which started earlier cannot bring back
     * what another one changed meanwhile.
     *
     * @param array<string, int|string> $match
     * @param array<string, mixed>      $values
     *
     * @return bool false when the array is gone or changed
     */
    public function updateIf(string $key, array $match, array $values): bool
    {
        if ($this->device !== null) {
            if (! service('devices')->updateStateIf($this->device->id, $key, $match, $values)) {
                return false;
            }

            $this->state[$key] = array_replace($this->state[$key] ?? [], $values);

            return true;
        }

        $current = session($key);

        if (! is_array($current)) {
            return false;
        }

        foreach ($match as $field => $value) {
            if (($current[$field] ?? null) !== $value) {
                return false;
            }
        }

        session()->set($key, array_replace($current, $values));

        return true;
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
}
