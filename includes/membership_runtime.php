<?php
// Shared membership rules for existing public directory and account routes.
function membershipPlanFor(PDO $pdo, int $id): array {
    $q = $pdo->prepare('SELECT * FROM subscription_types WHERE subscription_id = ?');
    $q->execute([$id]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: [];
}
function membershipVisibilitySql(string $alias = 'u'): string {
    // Existing members without a plan retain legacy visibility; explicitly disabled plans do not.
    return "NOT EXISTS (SELECT 1 FROM subscription_types mp WHERE mp.subscription_id = $alias.subscription_id AND mp.searchable = 0)";
}
function membershipPrioritySql(string $alias = 'u'): string {
    return "COALESCE((SELECT mp.search_priority FROM subscription_types mp WHERE mp.subscription_id = $alias.subscription_id), 2147483647) ASC";
}
function membershipCategoryLimit(array $plan): ?int {
    $value = strtolower(trim((string)($plan['service_limit'] ?? '')));
    return ctype_digit($value) ? (int)$value : null;
}
function membershipAccountForm(PDO $pdo, array $member, string $section, string $fallback): string {
    $keys = ['contact'=>'contact_details_form','listing'=>'listing_details_form','about'=>'about_form'];
    $plan = membershipPlanFor($pdo, (int)$member['subscription_id']);
    $name = trim((string)($plan[$keys[$section] ?? ''] ?? ''));
    if ($name !== '') {
        $resolved = resolveMemberFormName($pdo, $name);
        $q = $pdo->prepare('SELECT form_name FROM forms WHERE form_name = ?');
        $q->execute([$resolved]);
        if ($q->fetchColumn() !== false) return $resolved;
    }
    return resolveMemberFormName($pdo, $fallback);
}

// Use the same metadata source and defaults as the Membership Plans Manager.
function membershipDashboardSettings(PDO $pdo, int $planId): array {
    require_once __DIR__ . '/membership_plans.php';
    return $planId > 0 ? mpMeta($pdo, $planId) : [];
}
function membershipDashboardEnabled(array $settings, string $key): bool {
    return (string)($settings[$key] ?? '0') === '1';
}

// Optional member forms default to enabled, matching the plan editor defaults.
function membershipAccountSectionEnabled(array $settings, string $section): bool {
    $keys = ['listing' => 'show_listing_details', 'about' => 'show_about_tab'];
    return !isset($keys[$section]) || (string)($settings[$keys[$section]] ?? '1') === '1';
}

function membershipPhotoPermissions(array $settings): array {
    return ['photo' => (string)($settings['show_profile_photo'] ?? '1') === '1',
            'logo' => (string)($settings['show_logo_upload'] ?? '1') === '1'];
}
function memberPhotoDestinationRecord(PDO $pdo, int $memberId, array $permissions, bool $lock = false): ?array {
    foreach (['photo', 'logo'] as $type) {
        if (empty($permissions[$type])) continue;
        $q = $pdo->prepare('SELECT * FROM users_photo WHERE user_id = ? AND type = ? ORDER BY photo_id DESC LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute([$memberId, $type]);
        if ($row = $q->fetch(PDO::FETCH_ASSOC)) return $row;
    }
    return null;
}

function membershipProfileMessagesAllowed(PDO $pdo, int $planId): bool {
    $meta = membershipDashboardSettings($pdo, $planId);
    $plan = membershipPlanFor($pdo, $planId);
    return (string)($meta['show_send_message'] ?? '1') === '1' && (string)($plan['receive_messages'] ?? '1') === '1';
}
