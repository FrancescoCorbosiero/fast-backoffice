<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Schema\Builder as Schema;

/**
 * The database half of "bin/prod reset" (docs/runbook.md §8), which stops
 * the services and takes a verified copy first: on its own this command
 * only shows what a reset would empty. Fiscal documents must be kept by
 * law, so with one in the database it refuses, whatever is passed.
 *
 * Every table is in one of the two lists: a new one belongs in either
 * (ResetDataTest checks it). Ids don't start over: files, checkouts and
 * links made before the reset are named after them.
 */
class ResetData extends Command
{
    /** Access, configuration and reference data. */
    public const array KEPT = [
        'cash_categories', 'job_overrides', 'migrations', 'oauth_access_tokens', 'oauth_auth_codes', 'oauth_clients',
        'oauth_refresh_tokens', 'password_reset_tokens', 'settings', 'users',
    ];

    public const array EMPTIED = [
        'audit_entries', 'bookings', 'cache', 'cache_locks', 'calendar_webhook_events', 'campaign_recipients', 'campaigns',
        'cash_accounts', 'cash_movements', 'cash_recurring_expenses', 'catalog_services', 'change_request_attachments',
        'change_requests', 'contacts', 'domains', 'failed_jobs', 'income_invoicings', 'invoices', 'job_batches', 'job_runs',
        'jobs', 'journal_entries', 'lead_requests', 'leads', 'mail_events', 'number_sequences', 'payment_requests', 'pec_messages',
        'portal_sign_ins', 'quotes', 'recurring_invoices', 'repositories', 'sdi_transmissions', 'sessions', 'stored_files',
        'supplier_invoices', 'website_pipelines', 'websites',
    ];

    protected $signature = 'data:reset
        {--copy= : The verified copy bin/prod reset took; without it nothing is emptied}';

    protected $description = 'Show what "bin/prod reset" would empty (the reset itself starts from there)';

    public function handle(ConnectionInterface $db, Schema $schema): int
    {
        $unknown = array_diff($schema->getTableListing('public', schemaQualified: false), self::KEPT, self::EMPTIED);
        if ($unknown !== []) {
            $this->error('Neither kept nor emptied, so nothing was touched: '.implode(', ', $unknown).'.');

            return self::FAILURE;
        }

        $fiscal = $db->table('invoices')->where('status', '<>', 'draft')->count()
            + $db->table('supplier_invoices')->count()
            + $db->table('sdi_transmissions')->count();
        if ($fiscal > 0) {
            $this->error('There are issued or received invoices: they must be kept by law, so a reset is refused.');

            return self::FAILURE;
        }

        $copy = $this->option('copy');
        if (! is_string($copy) || $copy === '') {
            $rows = [];
            foreach (self::EMPTIED as $table) {
                $count = $db->table($table)->count();
                if ($count > 0) {
                    $rows[] = [$table, $count];
                }
            }
            $rows === [] ? $this->info('There is nothing to empty.') : $this->table(['Table', 'Rows to delete'], $rows);
            $this->line('Kept: '.implode(', ', self::KEPT).'.');

            return self::SUCCESS;
        }

        // One statement, so all or nothing. No CASCADE: it would reach kept tables.
        $db->statement('TRUNCATE TABLE '.implode(', ', self::EMPTIED));
        $this->info("Emptied. The copy from before: {$copy}");

        return self::SUCCESS;
    }
}
