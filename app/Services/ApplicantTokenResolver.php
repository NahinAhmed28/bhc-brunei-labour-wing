<?php

namespace App\Services;

use App\Models\Token;
use Illuminate\Support\Collection;

/**
 * Finds the token an Applicant Entry applicant belongs to, from its free-text BHC reference.
 *
 * Applicant Entry stores references such as "BHC/209/2025; 20/03/2025", "BHC-243/25" or "209/2025";
 * tokens store e.g. "209/2025" or "BHC-209/2025; 20/03/2025". Both are reduced to "209/2025".
 * Every matching reference links: when several tokens share it, the one with the worker's company is
 * preferred, then the category priority, then the most recently received token. The worker pages show all of them.
 */
class ApplicantTokenResolver
{
    /** Preferred token categories when one BHC file has several tokens: workers belong to the demand letter first. */
    private const CATEGORY_PRIORITY = ['DLS', 'WR', 'VA'];

    /** @var Collection<string, Collection<int, object>>|null */
    private ?Collection $tokensByReference = null;

    public static function canonicalReference(?string $reference): ?string
    {
        $reference = strtoupper(trim(explode(';', BhcReferenceService::withoutDate(trim((string) $reference, " \t\n\r\"'")) ?? '', 2)[0]));

        if (preg_match('/^(?:BHC\s*[-\/:\s]?\s*)?0*(\d+)\s*\/\s*(\d{4}|\d{2})$/', $reference, $matches) !== 1) {
            return null;
        }

        $year = strlen($matches[2]) === 2 ? '20'.$matches[2] : $matches[2];

        return ((int) $matches[1]).'/'.$year;
    }

    public function resolve(?string $bhcNo, ?string $companyName): ?int
    {
        $reference = self::canonicalReference($bhcNo);
        if ($reference === null) {
            return null;
        }

        $candidates = $this->tokensByReference()->get($reference, collect());
        if ($candidates->count() > 1 && filled($companyName)) {
            $sameCompany = $candidates->filter(fn (object $token): bool => self::normalizeName($token->company_name) === self::normalizeName($companyName));
            if ($sameCompany->isNotEmpty()) {
                $candidates = $sameCompany;
            }
        }

        if ($candidates->count() > 1) {
            // Several tokens share this BHC No.: every worker is still linked, to one primary token
            // (all of them are shown on the worker). Demand letter first, then WR, then VA, then any
            // other category; within a category the most recently received token.
            $rank = fn (object $token): int => ($position = array_search($token->category_code, self::CATEGORY_PRIORITY, true)) === false ? count(self::CATEGORY_PRIORITY) : $position;
            $candidates = $candidates->sort(fn (object $a, object $b): int => [$rank($a), $b->received_on, $b->id] <=> [$rank($b), $a->received_on, $a->id])->values();
        }

        return $candidates->first()?->id;
    }

    /** Whether any non-cancelled token has this canonical reference (for reporting why a worker stays unlinked). */
    public function hasTokens(string $canonicalReference): bool
    {
        return $this->tokensByReference()->has($canonicalReference);
    }

    private static function normalizeName(?string $name): string

    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $name) ?? '');
    }

    /** @return Collection<string, Collection<int, object>> */
    private function tokensByReference(): Collection
    {
        return $this->tokensByReference ??= Token::query()
            ->join('token_categories', 'token_categories.id', '=', 'tokens.token_category_id')
            ->leftJoin('companies', 'companies.id', '=', 'tokens.company_id')
            ->whereNotNull('tokens.bhc_number')
            ->where('tokens.file_status', '!=', 'cancelled')
            ->get(['tokens.id', 'tokens.bhc_number', 'tokens.company_id', 'tokens.received_on', 'token_categories.code as category_code', 'companies.name as company_name'])
            ->map(fn (Token $token): object => (object) $token->getAttributes())
            ->groupBy(fn (object $token): string => self::canonicalReference($token->bhc_number) ?? '')
            ->forget('');
    }
}
