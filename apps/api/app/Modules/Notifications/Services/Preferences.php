<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Services;

use App\Core\Database\AuthModel;
use App\Modules\Notifications\Models\NotificationPreference;

/** A person's channel choices per topic group; mandatory channels of a topic cannot be switched off. */
final class Preferences
{
    public function enabled(AuthModel $who, string $topic, string $channel): bool
    {
        $def = Topics::get($topic);
        if ($def === null || ! in_array($channel, $def['channels'], true)) {
            return false;
        }
        if (in_array($channel, $def['mandatory'], true)) {
            return true;
        }
        $row = NotificationPreference::query()->where(['notifiable_type' => $who->getMorphClass(), 'notifiable_id' => $who->getKey(), 'topic_group' => $def['group'], 'channel' => $channel])->first();

        return $row ? $row->enabled : Topics::defaultOn($channel);
    }

    /** @return array<string, array<string, array{enabled:bool, locked:bool}>> group => channel => state */
    public function matrix(AuthModel $who): array
    {
        $saved = NotificationPreference::query()->where(['notifiable_type' => $who->getMorphClass(), 'notifiable_id' => $who->getKey()])->get()
            ->mapWithKeys(fn ($p) => [$p->topic_group.'|'.$p->channel => $p->enabled]);
        $out = [];
        foreach (Topics::ALL as $def) {
            foreach ($def['channels'] as $ch) {
                $locked = in_array($ch, $def['mandatory'], true);
                $key = $def['group'].'|'.$ch;
                $current = $out[$def['group']][$ch] ?? null;
                $value = ['enabled' => $locked ? true : (bool) ($saved[$key] ?? Topics::defaultOn($ch)), 'locked' => $locked && ($current['locked'] ?? true)];
                $out[$def['group']][$ch] = $current ? ['enabled' => $current['enabled'] || $value['enabled'], 'locked' => $current['locked'] && $value['locked']] : $value;
            }
        }
        unset($out['staff_support']);

        return $out;
    }

    public function set(AuthModel $who, string $group, string $channel, bool $enabled): void
    {
        NotificationPreference::query()->updateOrCreate(
            ['notifiable_type' => $who->getMorphClass(), 'notifiable_id' => $who->getKey(), 'topic_group' => $group, 'channel' => $channel],
            ['enabled' => $enabled],
        );
    }
}
