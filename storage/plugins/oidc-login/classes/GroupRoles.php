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
    private const RANK = ['standard' => 0, 'premium' => 1, 'staff' => 2, 'admin' => 3];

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
        return is_array($value) ? array_values(array_filter($value, static fn (mixed $g): bool => is_string($g) && $g !== '')) : [];
    }

    /**
     * What the user type becomes.
     *
     * A type set by a librarian is never lowered: only a type this plugin gave
     * ($managed equals the current one) goes away with its group, and only
     * when the setting says so.
     *
     * @param list<string> $groups
     * @param array<string, list<string>> $map user type => group names
     * @return array{role: string, managed: ?string}
     */
    public static function decide(string $current, ?string $managed, array $groups, array $map, bool $allowAdmin, bool $removeOnLoss): array
    {
        $target = null;
        foreach (self::RANK as $role => $rank) {
            if (($role !== 'admin' || $allowAdmin) && array_intersect($map[$role] ?? [], $groups) !== []) {
                $target = $role;
            }
        }
        $managed = $managed === $current ? $managed : null;
        $currentRank = self::RANK[$current] ?? 0;

        if ($target !== null && self::RANK[$target] > $currentRank) {
            return ['role' => $target, 'managed' => $target];
        }
        if ($managed !== null && $removeOnLoss && $target !== $current) {
            return ['role' => $target ?? 'standard', 'managed' => $target];
        }
        return ['role' => $current, 'managed' => $managed];
    }
}
