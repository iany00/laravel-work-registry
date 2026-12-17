<?php

declare(strict_types=1);

use Iany00\WorkRegistry\Tests\TestCase;

pest()->extend(TestCase::class)->in('Unit', 'Feature', 'Concurrency');
