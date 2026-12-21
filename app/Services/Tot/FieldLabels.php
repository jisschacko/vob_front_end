<?php

namespace App\Services\Tot;

use Illuminate\Support\Str;

/**
 * Field labels for messages. The Admin's validation messages name the field the way Laravel does ("The business terms.grievance
 * email field must be a valid email address."); the vendor must see the label shown on the form ("Email Address") instead.
 */
class FieldLabels
{
    /** @var array<string,string>|null */
    private static ?array $labels = null;

    /** Label of a field path such as `business_terms.grievance_email`; row numbers are ignored (`margins.0.name` = `margins.name`). */
    public static function for(string $path): string
    {
        $labels = self::all();
        $plain = (string) preg_replace('/\.\d+(?=\.|$)/', '', $path);

        return $labels[$path] ?? $labels[$plain] ?? Str::headline(Str::afterLast($plain, '.'));
    }

    /**
     * For the list shown after a failed Submit: the message always names the field. A generic message ("This field is required.") gets the
     * label in front ("GST Type: This field is required."); a message that already names it is only translated to the label.
     */
    public static function named(string $path, string $message): string
    {
        $message = self::friendly($path, $message);
        $plain = (string) preg_replace('/\.\d+(?=\.|$)/', '', $path);
        $label = self::all()[$path] ?? self::all()[$plain] ?? null;

        if ($label === null || $message === '' || stripos($message, $label) !== false) {
            return $message;
        }

        return $label.': '.$message;
    }

    /** Replaces the database-style field name inside an Admin message by the label. */
    public static function friendly(string $path, string $message): string
    {
        $label = self::for($path);
        $plain = (string) preg_replace('/\.\d+(?=\.|$)/', '', $path);
        $names = array_unique([
            str_replace('_', ' ', $path),   // "business terms.grievance email" (Laravel's attribute name)
            str_replace('_', ' ', $plain),
            $path,
            $plain,
        ]);
        usort($names, fn ($a, $b) => strlen($b) <=> strlen($a));

        foreach ($names as $name) {
            if ($name !== '' && stripos($message, $name) !== false) {
                return (string) preg_replace('/'.preg_quote($name, '/').'/i', addcslashes($label, '\\$'), $message, 1);
            }
        }

        return $message;
    }

    /** @return array<string,string> */
    private static function all(): array
    {
        if (self::$labels === null) {
            self::$labels = [];
            self::collect(TotLayout::cards());
        }

        return self::$labels;
    }

    private static function collect(mixed $node): void
    {
        if (! is_array($node)) {
            return;
        }
        if (isset($node['path'], $node['label']) && is_string($node['path']) && is_string($node['label'])) {
            self::$labels[$node['path']] ??= $node['label'];
        }
        foreach ($node as $child) {
            self::collect($child);
        }
    }
}
