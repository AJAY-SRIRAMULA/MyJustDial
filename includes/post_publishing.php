<?php

/**
 * Resolve the membership plan's post-publishing permissions using the same
 * metadata format written by the Membership Plans editor.
 */
function memberPostTypes(PDO $pdo, array $member): array
{
    $planId = (int)($member['subscription_id'] ?? 0);
    $plan = membershipPlanFor($pdo, $planId);
    $meta = membershipDashboardSettings($pdo, $planId);

    $allowedPostTypes = mpIds($plan['data_settings'] ?? '');
    $viewRules = mpMap($meta['mp_view_rules'] ?? '');
    $freeLimits = mpMap($meta['data_settings_limit'] ?? '');
    $postingRules = mpMap($meta['data_post_limitted'] ?? '');
    $extraPrices = mpMap($meta['data_price_limit'] ?? '');

    // data_settings_read='0' is the editor's legacy representation of Can View All.
    $legacyViewSetting = (string)($plan['data_settings_read'] ?? '0');
    $legacyCanViewAll = $legacyViewSetting === '' || $legacyViewSetting === '0';
    $legacyViewedTypes = mpIds($legacyViewSetting);

    $countQuery = $pdo->prepare(
        'SELECT data_id, COUNT(*) AS post_count
         FROM data_posts
         WHERE user_id = ?
         GROUP BY data_id'
    );
    $countQuery->execute([(int)($member['user_id'] ?? 0)]);
    $postCounts = $countQuery->fetchAll(PDO::FETCH_KEY_PAIR);

    $categoryQuery = $pdo->query(
        "SELECT data_id, system_name, data_name, data_type, feature_categories
         FROM data_categories
         WHERE data_active = 1
           AND system_name <> ''
           AND data_type NOT IN ('10','21','13','28','29')
         ORDER BY display_order, data_id"
    );

    $labels = [
        'community_article' => 'Community Articles',
        'event' => 'Events',
        'classified' => 'Classifieds',
        'coupon' => 'Coupons',
        'job_listing' => 'Job Listings',
        'product' => 'Products',
        'property' => 'Properties',
        'discussion' => 'Discussions',
    ];

    $result = [];
    foreach ($categoryQuery as $category) {
        $id = (int)$category['data_id'];
        $systemName = (string)$category['system_name'];
        $isAdminOnly = in_array($systemName, ['website_blog_article', 'website_digital_product'], true);

        $post = in_array($id, $allowedPostTypes, true) && !$isAdminOnly;
        $viewValue = strtolower(trim((string)($viewRules[$id] ?? 'default')));
        if ($viewValue === 'allow') {
            $view = true;
        } elseif ($viewValue === 'deny') {
            $view = false;
        } else {
            $view = $legacyCanViewAll || in_array($id, $legacyViewedTypes, true);
        }

        $count = (int)($postCounts[$id] ?? 0);
        $limit = max(0, (int)($freeLimits[$id] ?? 0));

        // The editor stores these two settings as nested objects, not scalars.
        $ruleValue = $postingRules[$id] ?? '0';
        if (is_array($ruleValue)) {
            $ruleValue = $ruleValue['post_limitted'] ?? '0';
        }
        $rule = (string)$ruleValue;

        $priceValue = $extraPrices[$id] ?? '1';
        if (is_array($priceValue)) {
            $priceValue = $priceValue['price'] ?? '1';
        }
        $priceRupees = is_numeric($priceValue) ? max(1, (float)$priceValue) : 1.0;

        $charge = $post && ($rule === '1' || ($limit > 0 && $count >= $limit));

        $category['post'] = $post;
        $category['view'] = $view;
        $category['count'] = $count;
        $category['limit'] = $limit;
        $category['free_remaining'] = $limit > 0 ? max(0, $limit - $count) : null;
        $category['rule'] = $rule;
        $category['price'] = (int)round($priceRupees * 100);
        $category['charge'] = $charge;
        $category['label'] = $labels[$systemName] ?? (string)$category['data_name'];
        $result[$id] = $category;
    }

    return $result;
}


/** Build the public member route from the active post type, not a numeric ID. */
function memberPostTypeSlug(array $postType): string
{
    $systemName = strtolower(trim((string)($postType['system_name'] ?? '')));
    $systemName = preg_replace('/^community_/', '', $systemName);
    $systemName = preg_replace('/[^a-z0-9]+/', '-', $systemName);
    $systemName = trim($systemName, '-');
    if ($systemName === '') return '';
    if (!str_ends_with($systemName, 's')) $systemName .= 's';
    return $systemName;
}

function memberPostTypeUrl(array $postType, string $action = 'view', array $query = []): string
{
    $slug = memberPostTypeSlug($postType);
    if ($slug === '') return '#';
    $path = '/account/' . rawurlencode($slug) . '/' . ($action === 'add' ? 'add' : 'view');
    return $path . ($query ? '?' . http_build_query($query) : '');
}
