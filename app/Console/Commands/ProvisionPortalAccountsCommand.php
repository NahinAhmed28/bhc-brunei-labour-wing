<?php

namespace App\Console\Commands;

use App\Models\Agency;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class ProvisionPortalAccountsCommand extends Command
{
    protected $signature = 'portal:provision-accounts
        {--reset-passwords : Reset eligible existing portal passwords to the default}
        {--dry-run : Report planned changes without changing users or audit records}
        {--report= : Relative local-disk CSV report path}';

    protected $description = 'Provision portal logins from saved agency and company emails, leaving ambiguous records pending';

    public function handle(): int
    {
        $reportPath = $this->reportPath();
        if ($reportPath === false) {
            $this->error('The report path must be a relative local-disk path without parent traversal.');

            return self::INVALID;
        }

        $dryRun = (bool) $this->option('dry-run');
        $resetPasswords = (bool) $this->option('reset-passwords');
        $counts = ['created' => 0, 'reset' => 0, 'existing' => 0, 'pending' => 0];
        $rows = [];

        foreach ([Agency::class, Company::class] as $model) {
            foreach ($model::query()->orderBy('id')->lazyById(200) as $record) {
                try {
                    $row = DB::transaction(fn (): array => $this->provision($record, $dryRun, $resetPasswords), attempts: 3);
                } catch (UniqueConstraintViolationException) {
                    $row = $this->result($record, 'pending', 'A concurrent account creation claimed this owner or email.');
                }
                $counts[$row['status']]++;
                $rows[] = $row;
                if (count($rows) % 100 === 0) {
                    $this->line('Processed '.count($rows).' records.');
                }
            }
        }

        $this->info(($dryRun ? 'Dry run - would create: ' : 'Created: ').$counts['created'].'; reset: '.$counts['reset'].'; existing: '.$counts['existing'].'; pending: '.$counts['pending'].'.');
        $pending = array_values(array_filter($rows, fn (array $row): bool => $row['status'] === 'pending'));
        if ($pending !== []) {
            $this->warn('Pending records need email or account corrections; no login was created or reset for them.');
            $this->table(['Type', 'ID', 'Name', 'Saved email', 'Reason'], array_map(fn (array $row): array => [$row['type'], $row['id'], $row['name'], $row['saved_email'], $row['reason']], $pending));
        }

        if ($reportPath !== null && ! $this->writeReport($reportPath, $rows, $dryRun)) {
            $this->error('The CSV report could not be written.');

            return self::FAILURE;
        }
        if ($reportPath !== null) {
            $this->info('CSV report written to local disk: '.$reportPath);
        }

        return self::SUCCESS;
    }

    /** @return array{id: int, name: string, type: string, saved_email: string, login_email: string, status: string, reason: string} */
    private function provision(Agency|Company $record, bool $dryRun, bool $resetPasswords): array
    {
        $current = $record->newQuery()->whereKey($record->id)->lockForUpdate()->first();
        if ($current === null) {
            return $this->result($record, 'pending', 'The record was deleted during provisioning.');
        }
        $record = $current;
        $user = $record->portalUser()->with('role')->lockForUpdate()->first();
        $loginEmail = $user?->email ?? '';
        $normalizedEmail = mb_strtolower(trim((string) $record->email));

        if ($normalizedEmail === '') {
            return $this->result($record, 'pending', 'No email is saved on this record.', $loginEmail);
        }
        if (Validator::make(['email' => $record->email], ['email' => ['required', 'string', 'email', 'max:255']])->fails()) {
            return $this->result($record, 'pending', 'The saved email is invalid.', $loginEmail);
        }

        $matchingMasters = Agency::whereRaw('LOWER(TRIM(email)) = ?', [$normalizedEmail])->count()
            + Company::whereRaw('LOWER(TRIM(email)) = ?', [$normalizedEmail])->count();
        if ($matchingMasters > 1) {
            return $this->result($record, 'pending', 'The saved email is shared by multiple agency/company records.', $loginEmail);
        }

        if ($user !== null) {
            $correctLink = $record instanceof Agency
                ? $user->isAgency() && $user->agency_id === $record->id && $user->company_id === null
                : $user->isCompany() && $user->company_id === $record->id && $user->agency_id === null;
            if (! $correctLink) {
                return $this->result($record, 'pending', 'The linked account has an invalid portal role or owner link.', $loginEmail);
            }
            if ($user->email !== $record->email) {
                return $this->result($record, 'pending', 'The saved email differs from the locked login email.', $loginEmail);
            }
        }

        $emailUsers = User::whereRaw('LOWER(TRIM(email)) = ?', [$normalizedEmail])
            ->when($user !== null, fn (Builder $query): Builder => $query->whereKeyNot($user->id))->exists();
        if ($emailUsers) {
            return $this->result($record, 'pending', 'The saved email is already used by another user.', $loginEmail);
        }

        if ($user !== null) {
            if (! $resetPasswords) {
                return $this->result($record, 'existing', 'Existing login retained.', $loginEmail);
            }
            if (! $dryRun) {
                $user->forceFill(['password' => 'password', 'remember_token' => Str::random(60)])->save();
                AuditService::record('reset-password', 'portal-access', $user);
            }

            return $this->result($record, 'reset', $dryRun ? 'Would reset the existing login password.' : 'Existing login password reset.', $loginEmail);
        }

        $roleName = $record instanceof Agency ? 'agency' : 'company';
        $role = Role::where('name', $roleName)->first();
        if ($role === null) {
            return $this->result($record, 'pending', 'The portal role is missing; run the portal migrations.');
        }
        if (! $dryRun) {
            $user = User::create([
                'name' => $record->name, 'email' => $record->email, 'password' => 'password',
                'role_id' => $role->id, $roleName.'_id' => $record->id, 'is_active' => true,
            ]);
            AuditService::record('create', 'portal-access', $user, [], $user->only('name', 'email', 'role_id', 'agency_id', 'company_id', 'is_active'));
        }

        return $this->result($record, 'created', $dryRun ? 'Would create a portal login.' : 'Portal login created.', $record->email);
    }

    /** @return array{id: int, name: string, type: string, saved_email: string, login_email: string, status: string, reason: string} */
    private function result(Agency|Company $record, string $status, string $reason, string $loginEmail = ''): array
    {
        return [
            'id' => $record->id, 'name' => $record->name, 'type' => $record instanceof Agency ? 'agency' : 'company',
            'saved_email' => (string) $record->email, 'login_email' => $loginEmail, 'status' => $status, 'reason' => $reason,
        ];
    }

    private function reportPath(): string|false|null
    {
        $path = $this->option('report');
        if ($path === null) {
            return null;
        }
        $path = str_replace('\\', '/', (string) $path);

        return $path === '' || str_starts_with($path, '/') || str_contains($path, ':')
            || str_contains($path, "\0") || in_array('..', explode('/', $path), true) ? false : $path;
    }

    /** @param list<array{id: int, name: string, type: string, saved_email: string, login_email: string, status: string, reason: string}> $rows */
    private function writeReport(string $path, array $rows, bool $dryRun): bool
    {
        $csv = fopen('php://temp', 'w+');
        fputcsv($csv, ['id', 'name', 'type', 'saved_email', 'login_email', 'status', 'reason'], escape: '');
        foreach ($rows as $row) {
            if ($dryRun && in_array($row['status'], ['created', 'reset'], true)) {
                $row['status'] = $row['status'] === 'created' ? 'would-create' : 'would-reset';
            }
            fputcsv($csv, array_values($row), escape: '');
        }
        rewind($csv);
        $written = Storage::disk('local')->put($path, $csv);
        fclose($csv);

        return $written;
    }
}
