<?php

declare(strict_types=1);

namespace Preflow\Analytics\Events;

/**
 * What an event may be called and carry. The limits keep events counts of things that happened,
 * not a channel for personal data: a short name, at most five short properties, nothing nested.
 *
 * - name: 1 to 64 of a-z, 0-9, _ . - (lower case only, so 'Signup' and 'signup' never split one
 *   count in two). outbound and download are the page script's own events: the app can't send them.
 * - properties: at most 5; names 1 to 32 of a-z, 0-9, _; values strings of valid UTF-8, at most
 *   200 characters.
 *
 * A reason never quotes the name, a property name or a value: an invalid call may well be the one
 * that put an email address there, and the reason goes to the log.
 *
 * @since 0.107.0
 */
final class EventRules
{
    /** The script's own events. */
    public const array SCRIPT_NAMES = ['outbound', 'download'];

    public const int MAX_PROPERTIES = 5;

    public const int MAX_VALUE = 200;

    /**
     * Null when the event may be recorded, else why not.
     *
     * Any value is accepted (AnalyticsEvents::record() passes on what the app gave it): a name that
     * is no string or properties that are no array are refused like any other invalid event.
     *
     * @param mixed $name
     * @param mixed $properties
     * @param bool $script whether the page script sends it (only it may use SCRIPT_NAMES)
     */
    public static function check(mixed $name, mixed $properties, bool $script = false): ?string
    {
        if (!is_string($name) || preg_match('/^[a-z0-9_.-]{1,64}$/D', $name) !== 1) {
            return 'the name must be 1 to 64 of a-z, 0-9, _ . -';
        }
        if (!is_array($properties)) {
            return 'the properties must be an array of names and string values';
        }
        if (!$script && in_array($name, self::SCRIPT_NAMES, true)) {
            return 'outbound and download are reserved for the page script';
        }
        if (count($properties) > self::MAX_PROPERTIES) {
            return 'at most ' . self::MAX_PROPERTIES . ' properties';
        }
        foreach ($properties as $key => $value) {
            if (!is_string($key) || preg_match('/^[a-z0-9_]{1,32}$/D', $key) !== 1) {
                return 'property names must be 1 to 32 of a-z, 0-9, _';
            }
            if (!is_string($value)) {
                return 'property values must be strings';
            }
            if (preg_match('//u', $value) !== 1) {
                return 'property values must be valid UTF-8';
            }
            if (mb_strlen($value, 'UTF-8') > self::MAX_VALUE) {
                return 'property values must be at most ' . self::MAX_VALUE . ' characters';
            }
        }

        return null;
    }
}
