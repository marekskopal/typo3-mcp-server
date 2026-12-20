<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Service;

/**
 * Turns a `sys_log` row's `details` + `log_data` into the message core's Log module shows. Decoding
 * and substitution follow core's `TYPO3\CMS\Core\Log\LogDataTrait` step for step (`%s` first,
 * then `{placeholder}`, then leftover `%s` dropped), so the text matches the backend.
 */
readonly class LogMessageFormatter
{
    /**
     * Decodes `log_data`: JSON for current rows, `serialize()` for old ones (read with
     * `allowed_classes: false`, as core does). Anything that is not a plain value or array is
     * replaced by its type name, so a legacy row cannot put an incomplete object on the wire.
     *
     * @return array<array-key, mixed>|null
     */
    public function decodeData(mixed $logData): ?array
    {
        if (!is_string($logData) || $logData === '') {
            return null;
        }

        // `allowed_classes: false` as in core: a legacy row cannot instantiate anything.
        $data = @unserialize($logData, ['allowed_classes' => false]);
        if ($data === false) {
            $data = json_decode($logData, true);
        }

        return is_array($data) ? self::normalize($data) : null;
    }

    /** @param array<array-key, mixed>|null $data */
    public function format(string $details, ?array $data): string
    {
        // Core would hand nested arrays to vsprintf()/the placeholder callback as well, which
        // yields "Array" or a TypeError; only plain values can stand in for a placeholder.
        $substitutes = array_filter(
            $data ?? [],
            static fn(mixed $value): bool => is_scalar($value) || $value === null,
        );

        try {
            $details = vsprintf($details, $substitutes);
        } catch (\ValueError) {
            // Fewer substitutes than `%` placeholders: keep the format string, as core does.
        }

        $details = (string) preg_replace_callback(
            '/{([A-z]+)}/',
            static fn(array $matches): string => isset($substitutes[$matches[1]])
                ? (string) $substitutes[$matches[1]]
                : $matches[0],
            $details,
        );

        return str_replace('%s', '', $details);
    }

    /**
     * A PSR-3 record's message (core's `DatabaseWriter` rows): `{placeholder}` interpolation only, as
     * PSR-3 defines it — running vsprintf() over it would mangle a literal `%` in the message.
     *
     * @param array<array-key, mixed>|null $data
     */
    public function interpolate(string $message, ?array $data): string
    {
        return (string) preg_replace_callback(
            '/{([A-Za-z0-9_.]+)}/',
            static function (array $matches) use ($data): string {
                $value = $data[$matches[1]] ?? null;

                return is_scalar($value) ? (string) $value : $matches[0];
            },
            $message,
        );
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private static function normalize(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::normalize($value);
            } elseif (!is_scalar($value) && $value !== null) {
                $data[$key] = get_debug_type($value);
            }
        }

        return $data;
    }
}
