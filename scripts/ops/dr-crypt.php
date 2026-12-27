<?php
// Helper for the DR drill. Usage: php dr-crypt.php seed|verify <db> [key]    (key = base64:... ; default APP_KEY from apps/api/.env)
require __DIR__.'/../../apps/api/vendor/autoload.php';
use Illuminate\Encryption\Encrypter;

[$_, $mode, $db] = $argv;
$key = $argv[3] ?? null;
if ($key === null) {
    preg_match('/^APP_KEY=(.+)$/m', (string) file_get_contents(__DIR__.'/../../apps/api/.env'), $m);
    $key = trim($m[1] ?? '');
}
$enc = new Encrypter(base64_decode(substr($key, 7)), 'AES-256-CBC');
$pdo = new PDO("pgsql:host=127.0.0.1;dbname={$db}", 'nelsis', getenv('PGPASSWORD') ?: 'nelsis', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if ($mode === 'seed') {
    $roleId = $pdo->query("select id from roles where guard='staff' and slug='support'")->fetchColumn();
    $ins = $pdo->prepare("insert into staff_users (id,name,email,password,status,mfa_secret,mfa_enabled_at,created_at,updated_at) values (?,?,?,?,?,?,now(),now(),now())");
    for ($i = 0; $i < 200; $i++) {
        $id = strtoupper(substr(md5("dr-staff-$i"), 0, 26));
        $ins->execute([$id, "DR Staff $i", "dr$i@example.test", password_hash('x', PASSWORD_BCRYPT, ['cost' => 4]), 'active', $enc->encrypt("SECRET{$i}ABCDEFGHIJKLMNOP", false)]);
    }
    echo "seeded 200 staff users with encrypted MFA secrets\n";
} else {
    $ok = 0; $bad = 0;
    foreach ($pdo->query("select mfa_secret from staff_users where email like 'dr%@example.test'") as $r) {
        try { $enc->decrypt($r['mfa_secret'], false); $ok++; } catch (Throwable) { $bad++; }
    }
    echo json_encode(['decrypted' => $ok, 'failed' => $bad])."\n";
}
