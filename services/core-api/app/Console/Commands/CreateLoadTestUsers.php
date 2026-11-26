<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Customers for the load test (requirement 5): loadtest1@shop.test ... loadtestN@shop.test.
 *
 * Why several users: the API allows 120 requests per minute PER USER (rate limiting from
 * requirement 1). 500 requests from a single account would mostly get 429 "too many requests",
 * which tests the rate limiter, not the replicas. Real traffic comes from many users, so the
 * load test spreads its requests over these accounts. Safe to run many times.
 */
#[Signature('loadtest:users {--count=20 : How many accounts} {--password=LoadTest@123 : Their password}')]
#[Description('Create the customer accounts used by the load test')]
class CreateLoadTestUsers extends Command
{
    public function handle(): int
    {
        $count = max(1, (int) $this->option('count'));

        for ($i = 1; $i <= $count; $i++) {
            User::firstOrCreate(
                ['email' => "loadtest{$i}@shop.test"],
                ['name' => "Load Test {$i}", 'password' => $this->option('password')],
            );
        }

        $this->info("{$count} load-test customers ready (loadtest1..{$count}@shop.test).");

        return self::SUCCESS;
    }
}
