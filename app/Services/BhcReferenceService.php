<?php

namespace App\Services;

use App\Models\Token;
use Illuminate\Database\Eloquent\Collection;

class BhcReferenceService
{
    /**
     * A BHC number without the date Applicant Entry often appends: "071/26;03/02/2026", "661/25:07/11/2025"
     * and "BHC-286/2024\n14/11/2025" become "071/26", "661/25" and "BHC-286/2024". Only a trailing date
     * after ";", ":", a line break or a space is removed; anything else is returned unchanged (trimmed).
     */
    public static function withoutDate(?string $reference): ?string
    {
        if ($reference === null) {
            return null;
        }
        // The date must come after ";", ":", a line break or a space, and after a "number/year" part.
        // Surrounding quote marks (from spreadsheet imports) are dropped, and an optional "DATE:" label too.
        $unquoted = trim(trim($reference), "\"'");
        $cleaned = preg_replace('~^(.*?\d+\s*/\s*\d{2,4})\s*(?:[;:]|\R|\s)\s*(?:DATE\s*:?\s*)?\d{1,2}\s*[/.\-]\s*\d{1,2}\s*[/.\-]\s*\d{2,4}\s*$~sui', '$1', trim($unquoted)) ?? $unquoted;
        $cleaned = trim($cleaned);

        return $cleaned === '' ? trim($reference) : $cleaned;
    }

    public static function normalize(?string $reference): string
    {
        $reference = strtoupper(trim(explode(';', self::withoutDate($reference) ?? '', 2)[0]));

        if (preg_match('/^(?:BHC\s*[-\/:\s]?\s*)?0*(\d+)\s*\/\s*(\d{2}|\d{4})$/', $reference, $matches) === 1) {
            $year = strlen($matches[2]) === 2 ? '20'.$matches[2] : $matches[2];

            return 'BHC-'.((int) $matches[1]).'/'.$year;
        }

        return $reference;
    }

    /**
     * Tokens for several BHC numbers at once (one query, for list pages), keyed by normalized number.
     *
     * @param  iterable<string>  $bhcNumbers
     * @return array<string, Collection<int, Token>>
     */
    public static function tokensByReference(iterable $bhcNumbers): array
    {
        $wanted = collect($bhcNumbers)->map(fn ($number) => self::normalize($number))->filter()->unique();
        if ($wanted->isEmpty()) {
            return [];
        }

        return Token::query()
            ->whereNotNull('bhc_number')
            ->orderByDesc('received_on')
            ->orderByDesc('id')
            ->get(['id', 'token_number', 'bhc_number'])
            ->toBase()
            ->groupBy(fn (Token $token): string => self::normalize($token->bhc_number))
            ->only($wanted->all())
            ->map(fn ($tokens) => new Collection($tokens->all()))
            ->all();
    }

    /**
     * @return Collection<int, Token>
     */
    public static function matchingTokens(?string $bhcNumber): Collection
    {
        $reference = self::normalize($bhcNumber);

        if ($reference === '') {
            return new Collection;
        }

        return Token::query()
            ->whereNotNull('bhc_number')
            ->orderByDesc('received_on')
            ->orderByDesc('id')
            ->get(['id', 'token_number', 'bhc_number'])
            ->filter(fn (Token $token): bool => self::normalize($token->bhc_number) === $reference)
            ->values();
    }
}
