<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\ShouldQueue;

// A queue hands a job to a second worker if the first has not finished within retry_after. For jobs that call a payment, registrar,
// hosting or compute provider, a second concurrent run is a duplicate charge, refund or server. So: every job declares a timeout, runs on a queue
// that a Horizon supervisor consumes, and its timeout is shorter than the re-delivery window of that supervisor's connection.
it('keeps every queued job shorter than its queue re-delivery window and on a supervised queue', function () {
    $supervisors = config('horizon.defaults');
    $queueToConn = [];
    foreach ($supervisors as $s) {
        foreach ((array) $s['queue'] as $q) {
            $queueToConn[$q] = $s['connection'];
        }
    }
    $problems = [];
    $checked = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), '/Notifications/')) {
            continue;
        }
        $src = (string) file_get_contents($file->getPathname());
        if (! preg_match('/^namespace ([^;]+);/m', $src, $ns) || ! preg_match('/^(?:final |abstract )?class (\w+)[^{]*implements[^{]*ShouldQueue/m', $src, $cl)) {
            continue;
        }
        $class = $ns[1].'\\'.$cl[1];
        $ref = new ReflectionClass($class);
        if (! $ref->implementsInterface(ShouldQueue::class)) {
            continue;
        }
        $checked++;
        $timeout = $ref->getDefaultProperties()['timeout'] ?? null;
        preg_match("/onQueue\\('(\\w+)'\\)/", $src, $q);
        $queue = $q[1] ?? 'default';
        if (! is_int($timeout)) {
            $problems[] = "{$class} declares no \$timeout";

            continue;
        }
        $conn = $queueToConn[$queue] ?? null;
        if ($conn === null) {
            $problems[] = "{$class} uses queue '{$queue}' which no Horizon supervisor consumes";

            continue;
        }
        $retryAfter = (int) config("queue.connections.{$conn}.retry_after");
        if ($timeout >= $retryAfter) {
            $problems[] = "{$class} timeout {$timeout}s >= retry_after {$retryAfter}s on '{$conn}' (would be delivered twice)";
        }
    }
    foreach ($supervisors as $name => $s) {
        $retryAfter = (int) config("queue.connections.{$s['connection']}.retry_after");
        if ($s['timeout'] >= $retryAfter) {
            $problems[] = "supervisor {$name}: timeout {$s['timeout']}s >= retry_after {$retryAfter}s";
        }
    }
    fwrite(STDERR, "\n[queue] job classes checked: {$checked}\n");
    expect($problems)->toBe([])->and($checked)->toBeGreaterThanOrEqual(8);
});
