<?php

declare(strict_types=1);

namespace Modules\Admin\Services;

use Config\Pms;
use Modules\Identity\Services\AuditLog;
use Modules\Playback\Config\Services as Playback;
use Modules\Playback\Services\CastSupport;
use Modules\Playback\Services\Decision\CastDevice;
use Modules\Playback\Services\PlaybackLimits;
use Modules\Playback\Services\TranscodeSettings;
use Modules\Playback\Services\VideoEncoder;

/**
 * The settings an administrator can change while the server runs (ADM-01).
 * What is saved overrides Config\Pms; paths, programs and secrets stay in .env.
 */
class ServerSettings
{
    private const GIB = 1_073_741_824;

    /** Property of Config\Pms => [seconds or bytes in one unit of the form, lowest, highest]. */
    public const FIELDS = [
        'maxStreams'            => [1, 1, 16],
        'streamIdleSeconds'     => [1, 30, 3600],
        'completedCacheSeconds' => [60, 0, 1440],
        'grantIdleSeconds'      => [3600, 1, 168],
        'grantLifetimeSeconds'  => [3600, 1, 720],
        'cacheLimitBytes'       => [self::GIB, 1, 10000],
        'cacheHardLimitBytes'   => [self::GIB, 1, 10000],
    ];

    /** A field that may not be smaller than another one. */
    private const NOT_BELOW = [
        'grantLifetimeSeconds' => 'grantIdleSeconds',
        'cacheHardLimitBytes'  => 'cacheLimitBytes',
    ];

    public function __construct(private readonly AuditLog $audit)
    {
    }

    /**
     * @return array<string, int> the values in force, in the units of the form
     */
    public function values(): array
    {
        $limits = PlaybackLimits::current();
        $values = [];

        foreach (self::FIELDS as $name => [$unit]) {
            $values[$name] = (int) round($limits->{$name} / $unit);
        }

        return $values;
    }

    /**
     * Saves every field, or nothing.
     *
     * @param array<string, string> $input values as typed, in the units of the form
     *
     * @return array<string, string> messages by field; empty when saved
     */
    public function save(int $actorId, array $input, ?string $address = null): array
    {
        $values = [];
        $errors = [];

        foreach (self::FIELDS as $name => [, $minimum, $maximum]) {
            $text = trim($input[$name] ?? '');

            if (preg_match('/\A\d{1,9}\z/', $text) !== 1 || (int) $text < $minimum || (int) $text > $maximum) {
                $errors[$name] = lang('Admin.settings.range', [lang('Admin.settings.fields.' . $name), (string) $minimum, (string) $maximum]);
            } else {
                $values[$name] = (int) $text;
            }
        }

        foreach (self::NOT_BELOW as $upper => $lower) {
            if (isset($values[$lower], $values[$upper]) && $values[$upper] < $values[$lower]) {
                $errors[$upper] = lang('Admin.settings.notBelow', [lang('Admin.settings.fields.' . $upper), lang('Admin.settings.fields.' . $lower)]);
            }
        }

        if ($errors !== []) {
            return $errors;
        }

        $before  = $this->values();
        $changed = [];
        $db      = db_connect();
        $db->transException(true)->transStart();

        foreach ($values as $name => $value) {
            if ($value !== $before[$name]) {
                service('settings')->set(Pms::class . '.' . $name, $value * self::FIELDS[$name][0]);
                $changed[$name] = $value;
            }
        }

        if ($changed !== []) {
            $this->audit->record('settings.changed', $actorId, address: $address, context: $changed);
        }

        $db->transComplete();

        return [];
    }

    /**
     * Switches casting on or off and chooses the device it is prepared for.
     * Switching it off ends the cast sessions that are running.
     *
     * @return string|null a message when nothing was saved
     */
    public function saveCast(int $actorId, bool $enabled, string $device, ?string $address = null): ?string
    {
        if (CastDevice::tryFrom($device) === null) {
            return lang('Admin.settings.cast.unknownDevice');
        }

        $cast    = Playback::castSupport();
        $changed = [];
        $db      = db_connect();
        $db->transException(true)->transStart();

        if ($enabled !== $cast->enabled()) {
            service('settings')->set(Pms::class . '.castEnabled', $enabled);
            $changed['castEnabled'] = $enabled;
        }

        if ($device !== $cast->device()->value) {
            service('settings')->set(Pms::class . '.castDevice', $device);
            $changed['castDevice'] = $device;
        }

        if (! $enabled) {
            Playback::grants()->revokeCasts();
        }

        if ($changed !== []) {
            $this->audit->record('settings.changed', $actorId, address: $address, context: $changed);
        }

        $db->transComplete();

        return null;
    }

    /**
     * Switches video conversion on or off and says how it is done. Switching it
     * off ends the sessions that convert video.
     *
     * @return string|null a message when nothing was saved
     */
    public function saveTranscoding(int $actorId, bool $enabled, string $maxHeight, string $encoder, ?string $address = null): ?string
    {
        $height  = in_array($maxHeight, array_map(strval(...), TranscodeSettings::HEIGHTS), true) ? (int) $maxHeight : null;
        $encoder = VideoEncoder::tryFrom($encoder);

        if ($height === null || $encoder === null) {
            return lang('Admin.settings.transcode.unknownChoice');
        }

        $before = TranscodeSettings::current();
        $values = array_filter([
            'videoTranscodeEnabled'   => $enabled === $before->enabled ? null : $enabled,
            'videoTranscodeMaxHeight' => $height === $before->maxHeight ? null : $height,
            'videoEncoder'            => $encoder === $before->encoder ? null : $encoder->value,
        ], static fn (bool|int|string|null $value): bool => $value !== null);

        $db = db_connect();
        $db->transException(true)->transStart();

        foreach ($values as $name => $value) {
            service('settings')->set(Pms::class . '.' . $name, $value);
        }

        if (! $enabled) {
            Playback::grants()->revokeVideoTranscodes();
        }

        if ($values !== []) {
            $this->audit->record('settings.changed', $actorId, address: $address, context: $values);
        }

        $db->transComplete();

        return null;
    }

    /** Returns every setting to the value of the server's configuration. */
    public function reset(int $actorId, ?string $address = null): void
    {
        $db = db_connect();
        $db->transException(true)->transStart();

        foreach ([...PlaybackLimits::NAMES, ...CastSupport::SETTINGS, ...TranscodeSettings::NAMES] as $name) {
            service('settings')->forget(Pms::class . '.' . $name);
        }

        if (! Playback::castSupport()->enabled()) {
            Playback::grants()->revokeCasts();
        }

        if (! TranscodeSettings::current()->enabled) {
            Playback::grants()->revokeVideoTranscodes();
        }

        $this->audit->record('settings.reset', $actorId, address: $address);
        $db->transComplete();
    }
}
