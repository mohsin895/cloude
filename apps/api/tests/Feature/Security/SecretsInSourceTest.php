<?php

declare(strict_types=1);

// A fast, dependency-free guard that runs with every test run. The deeper scan (scripts/security/scan-secrets.sh, detect-secrets) runs in CI.
it('contains no private keys, live provider keys or cloud credentials in application source, config, migrations or tests', function () {
    $patterns = [
        'private key block' => '/-----BEGIN (?:RSA |EC |OPENSSH |DSA |PGP )?PRIVATE KEY-----/',
        'AWS access key id' => '/\bAKIA[0-9A-Z]{16}\b/',
        'Stripe live secret' => '/\b(?:sk|rk)_live_[0-9a-zA-Z]{16,}\b/',
        'Slack token' => '/\bxox[abprs]-[0-9A-Za-z-]{10,}\b/',
        'GitHub token' => '/\bgh[pousr]_[0-9A-Za-z]{30,}\b/',
        'Google API key' => '/\bAIza[0-9A-Za-z_-]{35}\b/',
        'Bearer literal' => '/Authorization["\']?\s*[:=]>?\s*["\']Bearer\s+[A-Za-z0-9._-]{30,}["\']/',
    ];
    // Deliberately fake values that prove the secret redactor and the private-key upload check work. Reviewed 2026-12-24.
    $fixtures = ['tests/Unit/SecretRedactorTest.php', 'tests/Feature/Ai/ProvidersTest.php', 'tests/Feature/Compute/InputsAndStaffTest.php'];
    $hits = [];
    $files = 0;
    $roots = [app_path(), config_path(), database_path(), base_path('routes'), base_path('tests'), base_path('bootstrap/app.php')];
    foreach ($roots as $root) {
        $it = is_file($root) ? [new SplFileInfo($root)] : new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (! $f->isFile() || ! in_array($f->getExtension(), ['php', 'json', 'env', 'yml', 'yaml'], true) || str_ends_with($f->getPathname(), 'SecretsInSourceTest.php')) {
                continue;
            }
            $files++;
            if (in_array(str_replace(base_path().'/', '', $f->getPathname()), $fixtures, true)) {
                continue;
            }
            $body = (string) file_get_contents($f->getPathname());
            foreach ($patterns as $name => $re) {
                if (preg_match($re, $body)) {
                    $hits[] = $name.' in '.str_replace(base_path().'/', '', $f->getPathname());
                }
            }
        }
    }
    fwrite(STDERR, "\n[secrets] files scanned: {$files}\n");
    expect($hits)->toBe([])->and($files)->toBeGreaterThan(500);
});

it('ships only placeholder values in .env.example and no real keys', function () {
    $env = (string) file_get_contents(base_path('.env.example'));
    expect($env)->toMatch('/^APP_KEY=\s*$/m')->and($env)->toMatch('/^APP_DEBUG=false\s*$/m');
    foreach (['STRIPE', 'SECRET', 'PASSWORD', 'TOKEN', 'KEY'] as $word) {
        foreach (preg_grep('/^[A-Z0-9_]*'.$word.'[A-Z0-9_]*=.+$/m', explode("\n", $env)) as $line) {
            [$k, $v] = explode('=', $line, 2);
            expect(strlen(trim($v, "\"' ")) < 24 || str_contains(strtolower($v), 'change'), "{$k} must be empty or an obvious placeholder")->toBeTrue();
        }
    }
});
