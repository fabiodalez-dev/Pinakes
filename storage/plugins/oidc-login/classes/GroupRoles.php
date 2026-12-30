<?php
declare(strict_types=1);

namespace App\Plugins\OidcLogin;

/**
 * From the groups of the provider to a Pinakes user type. Pure decisions: the
 * database side is AccountLinker::applyGroups().
 */
final class GroupRoles
{
    /** User types from the lowest to the highest. */
    public const RANK = ['standard' => 0, 'premium' => 1, 'staff' => 2, 'admin' => 3];

    /**
     * The groups in a claim. A dot reaches inside ("realm_access.roles"), but
     * a claim with that exact name wins.
     *
     * @param array<string, mixed> $claims
     * @return list<string>|null null when the claim is absent
     */
    public static function fromClaims(array $claims, string $claim): ?array
    {
        if (array_key_exists($claim, $claims)) {
            $value = $claims[$claim];
        } else {
            $value = $claims;
            foreach (explode('.', $claim) as $step) {
                if (!is_array($value) || !array_key_exists($step, $value)) {
                    return null;
                }
                $value = $value[$step];
            }
        }
        $value = is_string($value) ? [$value] : $value;
        return is_array($value) && array_is_list($value) ? array_values(array_filter($value, static fn (mixed $g): bool => is_string($g) && $g !== '')) : [];
    }

    /**
     * What the user type becomes.
     *
     * A type set by a librarian is never lowered: only a type this plugin gave
     * ($granted equals the current one) goes away with its group, and only
     * when the setting says so. What comes back then is the type the account
     * had before ($own), or that of another of its groups when it is higher.
     *
     * @param string|null $granted type given by a group, null when none was
     * @param string|null $own type the account had before the groups raised it
     * @param list<string> $groups
     * @param array<string, list<string>> $map user type => group names
     * @return array{role: string, granted: ?string, own: ?string}
     */
    public static function decide(string $current, ?string $granted, ?string $own, array $groups, array $map, bool $allowAdmin, bool $removeOnLoss): array
    {
        $target = null;
        foreach (self::RANK as $role => $rank) {
            if (($role !== 'admin' || $allowAdmin) && array_intersect($map[$role] ?? [], $groups) !== []) {
                $target = $role;
            }
        }
        if ($granted !== $current) {
            $granted = $own = null;
        }
        $targetRank = $target === null ? -1 : self::RANK[$target];

        if ($target !== null && $targetRank > (self::RANK[$current] ?? 0)) {
            return ['role' => $target, 'granted' => $target, 'own' => $own ?? $current];
        }
        if ($granted !== null && $removeOnLoss && $target !== $current) {
            $own ??= 'standard';
            return $target !== null && $targetRank > (self::RANK[$own] ?? 0)
                ? ['role' => $target, 'granted' => $target, 'own' => $own]
                : ['role' => $own, 'granted' => null, 'own' => null];
        }
        return ['role' => $current, 'granted' => $granted, 'own' => $own];
    }
}
