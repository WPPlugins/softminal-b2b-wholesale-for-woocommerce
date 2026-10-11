<?php

namespace SoftminalB2B\Integrations\FluentCRM;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Models\Group;
use SoftminalB2B\Registration\Applicant;
use SoftminalB2B\Services\Settings;
use SoftminalB2B\Support\Tier;

/**
 * The B2B state of a contact, expressed as FluentCRM tags.
 *
 * Four families, each switchable in Settings → Integrations: the customer
 * group, the application status, company membership and credit hold. Tags are
 * created on demand under the merchant's prefix and remembered in a map, and
 * the sync only ever attaches/detaches tags *in that map* — a tag the
 * merchant made themselves is never touched, even if it happens to share a
 * name family.
 */
class Tags
{
    public const MAP_OPTION = '_smb2b_tag_map';

    private const STATUS_LABELS = [
        Applicant::STATUS_PENDING  => 'Pending Approval',
        Applicant::STATUS_APPROVED => 'Approved',
        Applicant::STATUS_REJECTED => 'Rejected',
    ];

    public static function prefix(): string
    {
        $prefix = trim((string) Settings::get('crm_tag_prefix', 'B2B'));

        return $prefix === '' ? 'B2B' : $prefix;
    }

    public static function title(string $label): string
    {
        return self::prefix() . ': ' . $label;
    }

    /**
     * The tag titles this contact should carry, from their payload.
     *
     * @param array<string, mixed> $payload
     * @return string[]
     */
    public static function desiredFor(array $payload): array
    {
        $titles = [];

        if (self::familyOn('groups') && !empty($payload['group']['name'])) {
            $titles[] = self::title((string) $payload['group']['name']);
        }

        if (self::familyOn('status')) {
            $status = (string) ($payload['approval']['status'] ?? '');
            if (isset(self::STATUS_LABELS[$status])) {
                $titles[] = self::title(self::STATUS_LABELS[$status]);
            }
        }

        if (self::familyOn('company') && !empty($payload['company'])) {
            $titles[] = self::title('Company Member');
        }

        if (self::familyOn('credit_hold') && !empty($payload['credit']['on_hold'])) {
            $titles[] = self::title('On Credit Hold');
        }

        return $titles;
    }

    /**
     * Every title the enabled families could produce — the full set the sync
     * is allowed to detach from a contact when it no longer applies. Group
     * titles come from the groups that exist now; a renamed group leaves its
     * old tag behind (in the map) until the merchant tidies it.
     *
     * @return string[]
     */
    public static function managed(): array
    {
        $titles = [];

        if (self::familyOn('groups')) {
            foreach (Group::all() as $group) {
                $titles[] = self::title((string) $group->name);
            }
        }

        if (self::familyOn('status')) {
            foreach (self::STATUS_LABELS as $label) {
                $titles[] = self::title($label);
            }
        }

        if (self::familyOn('company')) {
            $titles[] = self::title('Company Member');
        }

        if (self::familyOn('credit_hold')) {
            $titles[] = self::title('On Credit Hold');
        }

        return $titles;
    }

    /**
     * Make the contact's tags match $desired within the managed set.
     *
     * @param object   $subscriber A FluentCrm\App\Models\Subscriber.
     * @param string[] $desired
     */
    public static function sync(object $subscriber, array $desired): void
    {
        $desiredIds = array_values(self::ensure($desired));

        // Only tags we created are candidates for removal; the map is the
        // record of what is ours, so an unmapped (merchant-made) tag that
        // matches a family name is left alone.
        $map        = self::map();
        $managedIds = [];
        foreach (self::managed() as $title) {
            if (isset($map[$title])) {
                $managedIds[] = (int) $map[$title];
            }
        }

        $current = [];
        foreach ($subscriber->tags ?? [] as $tag) {
            $current[] = (int) $tag->id;
        }

        $detach = array_values(array_diff(array_intersect($managedIds, $current), $desiredIds));
        $attach = array_values(array_diff($desiredIds, $current));

        if ($detach) {
            $subscriber->detachTags($detach);
        }

        if ($attach) {
            $subscriber->attachTags($attach);
        }
    }

    /**
     * Tag ids for the given titles, creating any that do not exist yet.
     *
     * @param string[] $titles
     * @return array<string, int> title => id
     */
    public static function ensure(array $titles): array
    {
        $map = self::map();
        $ids = [];
        $missing = [];

        foreach (array_unique($titles) as $title) {
            if (isset($map[$title]) && self::exists((int) $map[$title])) {
                $ids[$title] = (int) $map[$title];
            } else {
                $missing[] = $title;
            }
        }

        if ($missing) {
            $rows = [];
            foreach ($missing as $title) {
                // A pre-existing tag with this exact title is adopted rather
                // than duplicated — the merchant may have made it by hand.
                $existing = \FluentCrm\App\Models\Tag::where('title', $title)->first();
                if ($existing) {
                    $ids[$title] = (int) $existing->id;
                    $map[$title] = (int) $existing->id;
                    continue;
                }
                $rows[] = ['title' => $title, 'slug' => sanitize_title($title)];
            }

            if ($rows) {
                foreach (FluentCrmApi('tags')->importBulk($rows) as $tag) {
                    $ids[(string) $tag->title] = (int) $tag->id;
                    $map[(string) $tag->title] = (int) $tag->id;
                }
            }

            fluentcrm_update_option(self::MAP_OPTION, $map);
        }

        return $ids;
    }

    /**
     * @return array<string, int>
     */
    public static function map(): array
    {
        $map = fluentcrm_get_option(self::MAP_OPTION, []);

        return is_array($map) ? $map : [];
    }

    private static function exists(int $tagId): bool
    {
        static $known = [];

        if (!isset($known[$tagId])) {
            $known[$tagId] = \FluentCrm\App\Models\Tag::where('id', $tagId)->first() !== null;
        }

        return $known[$tagId];
    }

    private static function familyOn(string $family): bool
    {
        $pro = in_array($family, ['company', 'credit_hold'], true);

        if ($pro && !Tier::isPro()) {
            return false;
        }

        return Settings::get('crm_tag_' . $family, 'yes') === 'yes';
    }
}
