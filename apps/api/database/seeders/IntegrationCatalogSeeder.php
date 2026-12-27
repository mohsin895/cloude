<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Integrations\Catalog\ProviderCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Loads the built-in provider directory. Safe to repeat: a provider that is already there is never touched, so corrections an
 * administrator made in the console (health path, base URL, versions, enabled) survive a deploy.
 */
class IntegrationCatalogSeeder extends Seeder
{
    public function run(): void
    {
        $existing = DB::table('integration_providers')->pluck('slug')->all();
        foreach (ProviderCatalog::all() as $p) {
            if (in_array($p['slug'], $existing, true)) {
                continue;
            }
            DB::table('integration_providers')->insert([
                'id' => (string) Str::ulid(), 'slug' => $p['slug'], 'name' => $p['name'], 'category' => $p['category'], 'description' => $p['description'],
                'website' => $p['website'], 'docs_url' => $p['docs_url'], 'auth' => json_encode($p['auth']), 'base_url' => $p['base_url'],
                'versions' => json_encode($p['versions']), 'default_version' => $p['default_version'], 'health' => $p['health'] === null ? null : json_encode($p['health']),
                'probes' => json_encode($p['probes']), 'capabilities' => json_encode($p['capabilities']), 'webhook' => $p['webhook'] === null ? null : json_encode($p['webhook']),
                'linked' => $p['linked'] === null ? null : json_encode($p['linked']), 'enabled' => true, 'is_custom' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
}
