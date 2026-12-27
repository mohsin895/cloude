<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Cms\Models\Faq;
use App\Modules\Cms\Models\KbArticle;
use App\Modules\Cms\Models\KbCategory;
use Illuminate\Database\Seeder;

/** Local development only. Generic how-to text so the help centre has something to render; not Nelsis policy or product claims. */
class DemoSupportContentSeeder extends Seeder
{
    public function run(): void
    {
        abort_unless(app()->environment(['local', 'testing']), 1, 'Demo content seeds only in local or testing.');
        $cat = KbCategory::query()->updateOrCreate(['slug' => 'troubleshooting'], ['name' => 'Troubleshooting', 'description' => 'Step-by-step guides for common problems (demo content).', 'sort' => 90]);
        $note = "\n\n> **Demo content for development.** Written as a layout example, not as official Nelsis guidance.\n";
        $guides = [
            ['website-not-loading', 'My website is not loading', 'Check DNS, the server and your browser, in that order.', 'hosting',
                "## Check these in order\n\n1. Open the site from another network or device to rule out your own connection.\n2. Look up the domain's A record and confirm it points at your hosting IP.\n3. Check the [service status page](/status) for an open incident.\n4. If the page shows an error code, note it and include it in your ticket."],
            ['cannot-send-email', 'I cannot send or receive email', 'Verify MX, SPF and your mail client settings.', 'email',
                "## Check these in order\n\n1. Confirm the domain's MX records point at your mail provider.\n2. Confirm the mailbox is not over quota.\n3. Check your mail client uses the server name, port and encryption shown in the mailbox setup page.\n4. Send a test message to another provider and note any bounce text."],
            ['ssh-connection-refused', 'SSH says connection refused or timed out', 'Check the server is running and the port is reachable.', 'vps',
                "## Check these in order\n\n1. Confirm the server shows as running in your dashboard.\n2. Confirm you are using the right IP address and port.\n3. Check that a firewall rule or security group allows your IP on the SSH port.\n4. Use the console in the dashboard, if available, to inspect the SSH service."],
        ];
        foreach ($guides as $i => [$slug, $title, $summary, $scope, $body]) {
            KbArticle::query()->updateOrCreate(['slug' => $slug], ['kb_category_id' => $cat->id, 'title' => $title, 'summary' => $summary, 'body_md' => $body.$note, 'status' => 'published', 'published_at' => now(), 'sort' => $i, 'kind' => 'troubleshooting', 'product_scope' => $scope]);
        }
        Faq::query()->updateOrCreate(['scope' => 'support', 'question' => 'How do I contact support?'], ['answer_md' => 'Open a ticket from your account, start a live chat when an agent is online, or use the contact form when we are offline. (Demo content.)', 'sort' => 0, 'published' => true]);
    }
}
