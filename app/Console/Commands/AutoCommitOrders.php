<?php

namespace App\Console\Commands;

use App\Http\Services\AutoCommitService;
use App\Jobs\SendCommitVarianceEmails;
use App\Models\Entity;
use App\Support\EntityContext;
use Illuminate\Console\Command;

/**
 * Commits every order CS did not finish committing by its commit cutoff (AutoCommitService), one
 * entity at a time. Run every two minutes by startup.sh, and by the scheduler where there is one;
 * running it twice commits nothing twice.
 */
class AutoCommitOrders extends Command
{
    protected $signature = 'orders:auto-commit';

    protected $description = 'Commit the orders CS has not committed by their commit cutoff';

    public function handle(AutoCommitService $autoCommit, EntityContext $entities): int
    {
        $failed = false;

        foreach (Entity::orderBy('id')->get(['id', 'name']) as $entity) {
            try {
                $entities->runAs((int) $entity->id, function () use ($autoCommit, $entity) {
                    $result = $autoCommit->runDue();

                    if ($result['orders'] > 0) {
                        $this->info('['.now()->toDateTimeString()."] {$entity->name}: {$result['orders']} order(s) auto-committed, {$result['lines']} item(s).");
                    }

                    if ($result['variances'] !== []) {
                        SendCommitVarianceEmails::dispatchSync($result['variances']);
                    }
                });
            } catch (\Throwable $e) {
                // One entity's problem must not keep the others' orders waiting.
                $failed = true;
                report($e);
                $this->error('['.now()->toDateTimeString()."] {$entity->name}: {$e->getMessage()}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
