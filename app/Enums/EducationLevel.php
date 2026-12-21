<?php

namespace App\Enums;

enum EducationLevel: string
{
    case ELEMENTARY    = 'elementary';
    case HIGH_SCHOOL   = 'high_school';
    case SENIOR_HIGH   = 'senior_high';
    case VOCATIONAL    = 'vocational';
    case COLLEGE       = 'college';
    case POST_GRADUATE = 'post_graduate';

    public static function values(): array
    {
        return array_map(fn ($case) => $case->value, self::cases());
    }

    public function label(): string
    {
        return match ($this) {
            self::ELEMENTARY    => 'Elementary',
            self::HIGH_SCHOOL   => 'High School',
            self::SENIOR_HIGH   => 'Senior High School',
            self::VOCATIONAL    => 'Vocational (TESDA)',
            self::COLLEGE       => 'College',
            self::POST_GRADUATE => 'Post Graduate',
        };
    }

    /**
     * Resilient parser that maps labels, title case, uppercase, or variants to enum.
     */
    public static function tryFromString(?string $value): ?self
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $trimmed = trim($value);

        // 1. Direct backing value match (e.g. 'college')
        if ($direct = self::tryFrom(strtolower($trimmed))) {
            return $direct;
        }

        // 2. Normalized alphanumeric match
        $normalized = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $trimmed));

        return match ($normalized) {
            'elementary', 'primary', 'gradeschool'                            => self::ELEMENTARY,
            'highschool', 'secondary', 'juniorhigh', 'juniorhighschool'       => self::HIGH_SCHOOL,
            'seniorhigh', 'seniorhighschool', 'shs'                           => self::SENIOR_HIGH,
            'vocational', 'vocationaltesda', 'tesda', 'technical', 'techvoc'  => self::VOCATIONAL,
            'college', 'tertiary', 'university', 'bachelor', 'undergraduate'  => self::COLLEGE,
            'postgraduate', 'master', 'masters', 'doctorate', 'phd'           => self::POST_GRADUATE,
            default                                                           => null,
        };
    }
}