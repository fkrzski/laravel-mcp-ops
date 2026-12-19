<?php

declare(strict_types=1);

use Illuminate\Process\Factory;
use Illuminate\Support\Facades\Process as ProcessFacade;
use Symfony\Component\Process\Process;

arch('the package never starts a process')
    ->expect('Fkrzski\LaravelMcpOps')
    ->not->toUse([Process::class, Factory::class, ProcessFacade::class, 'exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen', 'pcntl_exec']);
