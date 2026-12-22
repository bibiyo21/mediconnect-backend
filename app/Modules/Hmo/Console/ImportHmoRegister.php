<?php

namespace App\Modules\Hmo\Console;

use App\Modules\Hmo\Exceptions\HmoRefused;
use App\Modules\Hmo\Services\HmoImports;
use App\Modules\Users\Models\User;
use Illuminate\Console\Command;

/** Stages a register CSV for review (§12.2). Never applies it: that needs an administrator with step-up in the admin API. */
final class ImportHmoRegister extends Command
{
    protected $signature = 'hmo:import {file : Path to the CSV} {--published= : Publication date stated by the source, YYYY-MM-DD} {--by= : Email of the administrator running it}';

    protected $description = 'Stage the official HMO register CSV for administrator review';

    public function handle(HmoImports $imports): int
    {
        $admin = User::query()->where('email', (string) $this->option('by'))->first();
        if ($admin === null || ! $admin->isActive() || ! $admin->can('hmos.import')) {
            $this->error('--by must be the email of an active account that holds hmos.import.');

            return self::FAILURE;
        }
        $published = (string) $this->option('published');
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $published);
        if ($date === false || $date->format('Y-m-d') !== $published || $date > now()) {
            $this->error('--published must be a past or present date, YYYY-MM-DD.');

            return self::FAILURE;
        }
        $file = (string) $this->argument('file');
        if (! is_file($file) || ! is_readable($file) || filesize($file) > (int) config('hmo.import.max_kilobytes') * 1024) {
            $this->error('The file is missing, unreadable or too large.');

            return self::FAILURE;
        }

        try {
            $result = $imports->start($admin, (string) file_get_contents($file), $published);
        } catch (HmoRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info(($result['created'] ? 'Staged' : 'Already uploaded as').' import '.$result['batch']->id.' '.$result['batch']->counts);

        return self::SUCCESS;
    }
}
