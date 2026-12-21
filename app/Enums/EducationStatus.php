<?php

namespace App\Enums;

enum EducationStatus: string
{
    case GRADUATE      = 'graduate';
    case UNDERGRADUATE = 'undergraduate';
    case ONGOING       = 'ongoing';

    public static function values(): array
    {
        return array_map(fn ($case) => $case->value, self::cases());
    }

    public function label(): string
    {
        return match ($this) {
            self::GRADUATE      => 'Graduate',
            self::UNDERGRADUATE => 'Undergraduate',
            self::ONGOING       => 'Ongoing',
        };
    }

    /**
     * Resilient parser mapping variations (e.g. "Graduated", "Undergrad")
     * to the exact enum case.
     */
    public static function tryFromString(?string $value): ?self
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $clean = strtolower(trim($value));

        // 1. Direct match with backing value ('graduate', 'undergraduate', 'ongoing')
        if ($direct = self::tryFrom($clean)) {
            return $direct;
        }

        // 2. Normalized alphanumeric match
        $normalized = preg_replace('/[^a-z0-9]/', '', $clean);

        return match ($normalized) {
            'graduate', 'graduated', 'grad', 'completed', 'complete' => self::GRADUATE,
            'undergraduate', 'undergrad', 'incomplete', 'dropped'     => self::UNDERGRADUATE,
            'ongoing', 'enrolled', 'current', 'attending', 'studying' => self::ONGOING,
            default => null,
        };
    }
}