<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Recorders\SlowQueryRecorder;

arch('laravel preset')->preset()->laravel();

// The recorder takes the stack of a slow query, without its arguments, to tell where in the application it ran.
arch('php preset')->preset()->php()->ignoring(SlowQueryRecorder::class);

arch('security preset')->preset()->security();

arch('strict preset')->preset()->strict();
