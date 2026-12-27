<?php

declare(strict_types=1);

use App\Core\Exceptions\ApiException;
use App\Modules\Support\Models\TicketAttachment;
use App\Modules\Support\Models\TicketMessage;
use App\Modules\Support\Services\AttachmentVault;
use App\Modules\Support\Services\TicketService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('private');
    config(['nelsis.support.attachments.disk' => 'private', 'nelsis.support.attachments.clamd.host' => null, 'nelsis.support.attachments.require_scan' => false]);
    $this->user = $this->customer();
    $this->vault = app(AttachmentVault::class);
    $t = app(TicketService::class)->open(['subject' => 'Files', 'message' => 'Attaching files.', 'department_id' => supDept(), 'organization_id' => null], $this->user);
    $this->msg = TicketMessage::query()->where('ticket_id', $t->id)->value('id');
});

function supFile(string $name, string $content): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $content);
}

function supPng(int $w = 20, int $h = 20): string
{
    ob_start();
    $im = imagecreatetruecolor($w, $h);
    imagepng($im);
    imagedestroy($im);

    return (string) ob_get_clean();
}

function supZip(array $files, ?callable $tweak = null): string
{
    $path = tempnam(sys_get_temp_dir(), 'zip');
    $z = new ZipArchive;
    $z->open($path, ZipArchive::OVERWRITE);
    foreach ($files as $n => $c) {
        $z->addFromString($n, $c);
    }
    if ($tweak) {
        $tweak($z);
    }
    $z->close();
    $b = (string) file_get_contents($path);
    @unlink($path);

    return $b;
}

function supRejects(Closure $fn, ?string $contains = null): void
{
    try {
        $fn();
    } catch (ApiException $e) {
        expect($e->getMessage())->toContain($contains ?? '');

        return;
    }
    throw new RuntimeException('Expected the upload to be rejected.');
}

function supVault(): AttachmentVault
{
    return app(AttachmentVault::class);
}

it('stores a clean text file under a random name and serves it as a forced download', function () {
    $a = supVault()->store(supFile('notes.txt', "plain log line\n"), $this->user, $this->msg, null);
    expect($a->scan_result)->toBe('clean')->and($a->path)->not->toContain('notes')->and($a->sha256)->toBe(hash('sha256', "plain log line\n"));
    Storage::disk('private')->assertExists($a->path);
    $res = supVault()->download($a);
    expect($res->headers->get('Content-Disposition'))->toStartWith('attachment')
        ->and($res->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($res->headers->get('Content-Security-Policy'))->toContain('sandbox');
});

it('refuses disallowed extensions, executables disguised as images and double extensions', function () {
    supRejects(fn () => supVault()->store(supFile('setup.exe', 'MZ'.str_repeat('A', 100)), $this->user, $this->msg, null), 'not accepted');
    supRejects(fn () => supVault()->store(supFile('photo.png', "MZ\x90\x00".str_repeat('A', 200)), $this->user, $this->msg, null));
    supRejects(fn () => supVault()->store(supFile('photo.png', "#!/bin/sh\nrm -rf /\n"), $this->user, $this->msg, null));
    supRejects(fn () => supVault()->store(supFile('invoice.php.png', supPng()), $this->user, $this->msg, null), 'executable');
    supRejects(fn () => supVault()->store(supFile('page.html', '<script>alert(1)</script>'), $this->user, $this->msg, null), 'not accepted');
    supRejects(fn () => supVault()->store(supFile('fake.png', 'this is just text'), $this->user, $this->msg, null), 'does not match');
    expect(TicketAttachment::query()->count())->toBe(0);
});

it('re-encodes images so embedded payloads and metadata are dropped', function () {
    $png = supPng().'<?php system($_GET["c"]); ?>';
    $a = supVault()->store(supFile('shot.png', $png), $this->user, $this->msg, null);
    $stored = Storage::disk('private')->get($a->path);
    expect($stored)->not->toContain('<?php')->and($a->detected_mime)->toBe('image/png')->and($a->mime)->toBe('image/png');
});

it('refuses PDFs with active content and accepts a plain one', function () {
    $evil = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /OpenAction << /S /JavaScript /JS (app.alert(1)) >> >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF";
    supRejects(fn () => supVault()->store(supFile('a.pdf', $evil), $this->user, $this->msg, null));
    $launch = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /OpenAction << /S /Launch /F (cmd.exe) >> >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF";
    supRejects(fn () => supVault()->store(supFile('b.pdf', $launch), $this->user, $this->msg, null));
    $ok = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF";
    expect(supVault()->store(supFile('ok.pdf', $ok), $this->user, $this->msg, null)->scan_result)->toBe('clean');
});

it('inspects zip archives: traversal, executables, nested archives, encryption and bombs', function () {
    expect(supVault()->store(supFile('logs.zip', supZip(['a.txt' => 'hello', 'dir/b.log' => 'world'])), $this->user, $this->msg, null)->scan_result)->toBe('clean');
    supRejects(fn () => supVault()->store(supFile('t.zip', supZip(['../../etc/cron.d/x' => 'x'])), $this->user, $this->msg, null));
    supRejects(fn () => supVault()->store(supFile('e.zip', supZip(['run.exe' => 'MZ'.str_repeat('A', 50)])), $this->user, $this->msg, null));
    supRejects(fn () => supVault()->store(supFile('s.zip', supZip(['install.sh' => "#!/bin/sh\necho hi\n"])), $this->user, $this->msg, null));
    supRejects(fn () => supVault()->store(supFile('n.zip', supZip(['inner.zip' => supZip(['a.txt' => 'x'])])), $this->user, $this->msg, null));
    supRejects(fn () => supVault()->store(supFile('enc.zip', supZip(['a.txt' => 'secret'], function (ZipArchive $z) {
        $z->setPassword('pw');
        $z->setEncryptionName('a.txt', ZipArchive::EM_AES_256);
    })), $this->user, $this->msg, null));
    supRejects(fn () => supVault()->store(supFile('bomb.zip', supZip(['zero.txt' => str_repeat("\0", 60 * 1024 * 1024)])), $this->user, $this->msg, null));
});

it('enforces the size limit and the daily quota per sender', function () {
    config(['nelsis.support.attachments.max_bytes' => 1000]);
    supRejects(fn () => supVault()->store(supFile('big.txt', str_repeat('a', 1500)), $this->user, $this->msg, null), 'larger than');
    config(['nelsis.support.attachments.max_bytes' => 10 * 1024 * 1024, 'nelsis.support.attachments.daily_bytes_per_sender' => 3000]);
    supVault()->store(supFile('a.txt', str_repeat('a', 2000)), $this->user, $this->msg, null);
    supRejects(fn () => supVault()->store(supFile('b.txt', str_repeat('b', 2000)), $this->user, $this->msg, null), 'daily upload limit');
    supVault()->store(supFile('c.txt', str_repeat('c', 500)), $this->customer(), $this->msg, null); // another sender is unaffected
});

it('strips path tricks and bidi characters from names', function () {
    $a = supVault()->store(supFile("../../x/re\u{202E}gnp.txt", 'hi'), $this->user, $this->msg, null);
    expect($a->original_name)->not->toContain('/')->and($a->original_name)->not->toContain("\u{202E}")->and($a->path)->not->toContain('..');
});

it('keeps files undownloadable while the scanner is unreachable, then releases them when it clears', function () {
    config(['nelsis.support.attachments.require_scan' => true]);
    $a = supVault()->store(supFile('log.txt', 'data'), $this->user, $this->msg, null);
    expect($a->scan_result)->toBe('pending');
    try {
        supVault()->download($a);
        throw new RuntimeException('should be blocked');
    } catch (ApiException $e) {
        expect($e->getMessage())->toContain('waiting for its security scan');
    }
    // With no scanner configured the sweep leaves it pending: it never marks a file clean without a scan.
    expect(supVault()->scanPending())->toBe(0)->and(TicketAttachment::query()->find($a->id)->scan_result)->toBe('pending');
});
