<?php
$section = 'reviews';
require __DIR__ . '/_bootstrap.php';

$settings = $member['dashboard_settings'];
$hideRatings = membershipDashboardEnabled($settings, 'hide_reviews_rating_options');
$canModerate = !$isAdminPreview && membershipDashboardEnabled($settings, 'accept_delete_reviews');
$adminFirst = membershipDashboardEnabled($settings, 'admin_accept_delete_reviews');
$statuses = [0=>'Pending', 1=>'Accepted'];
$sizes = [25, 50, 100];
$size = in_array((int)($_GET['size'] ?? 0), $sizes, true) ? (int)$_GET['size'] : 25;
$status = in_array($_GET['status'] ?? '', ['0','1'], true) ? $_GET['status'] : '';
$keyword = is_string($_GET['keyword'] ?? null) ? trim($_GET['keyword']) : '';
$page = max(1, (int)($_GET['page'] ?? 1));
$args = compact('size','status','keyword','page');
if ($isAdminPreview) $args['admin_member'] = $memberId;
$back = '?' . http_build_query($args);
$view = isset($_GET['view']) ? (int)$_GET['view'] : null;
$scope = ' FROM users_reviews WHERE user_id=? AND review_status IN (0,1)';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = $_POST['action'] ?? '';
    if (!$canModerate || !$view || !in_array($action, ['accept','delete'], true)) {
        http_response_code(403);
        exit('Review action unavailable.');
    }
    $now = date('YmdHis');
    if ($action === 'accept' && !$adminFirst) {
        $update = $pdo->prepare('UPDATE users_reviews SET review_status=1,review_approved=?,review_updated=?
            WHERE review_id=? AND user_id=? AND review_status=0');
        $update->execute([$now,$now,$view,$memberId]);
    } elseif ($action === 'delete' && ($_POST['confirmed'] ?? '') === '1') {
        $update = $pdo->prepare('UPDATE users_reviews SET review_status=-1,review_updated=?
            WHERE review_id=? AND user_id=? AND review_status IN (0,1)');
        $update->execute([$now,$view,$memberId]);
    } else {
        http_response_code(403);
        exit('Review action unavailable.');
    }
    if (!$update->rowCount()) {
        http_response_code(404);
        exit('Review unavailable.');
    }
    flash('success', $action === 'accept' ? 'Review accepted.' : 'Review hidden.');
    header('Location: '.$back, true, 303);
    exit;
}

function accountReviewDate(string $value, string $format): string
{
    $date = DateTimeImmutable::createFromFormat('!YmdHis', $value);
    return $date ? $date->format($format) : '';
}

function accountReviewStars(int $rating): string
{
    $rating = max(0,min(5,$rating));
    return '<span class="review-stars" role="img" aria-label="'.$rating.' out of 5">'
        .str_repeat('<i class="fa fa-star" aria-hidden="true"></i>', $rating)
        .str_repeat('<i class="fa fa-star-o" aria-hidden="true"></i>', 5-$rating).'</span>';
}

if ($view !== null) {
    $query = $pdo->prepare('SELECT review_name,review_title,review_description,review_added,review_status,formname,
        rating_overall,rating_service,rating_response,rating_expertise,rating_results,rating_language'
        .$scope.' AND review_id=?');
    $query->execute([$memberId,$view]);
    $review = $query->fetch(PDO::FETCH_ASSOC);
    if (!$review) {
        http_response_code(404);
        exit('Review not found.');
    }
    $ratings = ['rating_overall'=>'Overall Rating','rating_service'=>'Service','rating_response'=>'Responsiveness',
        'rating_expertise'=>'Expertise','rating_results'=>'Results','rating_language'=>'Communication'];
    $labels = $pdo->prepare("SELECT field_name,field_text FROM form_fields WHERE form_name=? AND field_name LIKE 'rating_%' ORDER BY field_order");
    $labels->execute([$review['formname']]);
    foreach ($labels as $field) {
        $key = $field['field_name'];
        if (isset($ratings[$key]) && trim((string)$field['field_text']) !== '') $ratings[$key] = $field['field_text'];
    }
    $pending = (int)$review['review_status'] === 0;
} else {
    $params = [$memberId];
    if ($status !== '') {
        $scope .= ' AND review_status=?';
        $params[] = $status;
    }
    if ($keyword !== '') {
        $scope .= " AND LOCATE(?,CONCAT_WS(' ',review_name,review_title,review_description))>0";
        $params[] = $keyword;
    }
    $count = $pdo->prepare('SELECT COUNT(*)'.$scope);
    $count->execute($params);
    $pages = max(1,(int)ceil($count->fetchColumn()/$size));
    $args['page'] = $page = min($page,$pages);
    $offset = ($page-1)*$size;
    $query = $pdo->prepare('SELECT review_id,review_name,review_title,review_added,review_status,rating_overall'
        .$scope." ORDER BY review_added DESC,review_id DESC LIMIT $size OFFSET $offset");
    $query->execute($params);
    $rows = $query->fetchAll(PDO::FETCH_ASSOC);
}
memberAccountHeader($member, $section, $config, $isAdminPreview);
?>
<section class="lead-box reviews">
    <h1><i class="fa fa-star-o"></i> Manage Reviews</h1>
    <div class="lead-content">
    <?php if ($view !== null): ?>
        <a class="review-back" href="<?= e($back) ?>"><i class="fa fa-reply"></i> Back</a>
        <article class="review-card">
            <div>
                <header>Submitted by <?= e($review['review_name']) ?> on <?= e(accountReviewDate($review['review_added'], 'l, M d, Y g:i a')) ?></header>
                <h2><?= e($review['review_title']) ?></h2>
                <?php if (!$hideRatings): ?>
                <div class="review-ratings">
                    <?php foreach ($ratings as $key=>$label): ?>
                        <div><?= e(rtrim($label, ':')) ?>: <?= accountReviewStars((int)$review[$key]) ?></div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                <p><?= e($review['review_description']) ?></p>
            </div>
            <form method="post" class="review-controls" onsubmit="if(event.submitter.value==='delete'){if(!confirm('Hide this review from Manage Reviews?')) return false; this.elements.confirmed.value='1';}">
                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                <input type="hidden" name="confirmed" value="0">
                <?php if ($pending): ?>
                    <button name="action" value="accept" <?= !$canModerate || $adminFirst ? 'disabled' : '' ?>>Accept</button>
                <?php endif; ?>
                <button name="action" value="delete" <?= !$canModerate ? 'disabled' : '' ?>>Delete</button>
                <?php if ($isAdminPreview): ?><small>Preview is read-only.</small>
                <?php elseif (!$canModerate): ?><small>Your plan does not allow review moderation.</small>
                <?php elseif ($pending && $adminFirst): ?><small>Admin approval is required.</small><?php endif; ?>
            </form>
        </article>
    <?php else: ?>
        <form method="get">
            <?php if ($isAdminPreview): ?><input type="hidden" name="admin_member" value="<?= $memberId ?>"><?php endif; ?>
            <div class="lead-filters">
                <select name="size" aria-label="Entries per page" onchange="this.form.requestSubmit()">
                    <?php foreach ($sizes as $n): ?><option value="<?= $n ?>" <?= $size === $n ? 'selected' : '' ?>><?= $n ?> entries</option><?php endforeach; ?>
                </select>
                <select name="status" aria-label="Status" onchange="this.form.requestSubmit()">
                    <option value="">Status</option>
                    <?php foreach ($statuses as $id=>$label): ?><option value="<?= $id ?>" <?= $status === (string)$id ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                </select>
                <input type="search" name="keyword" aria-label="Filter by Keyword" placeholder="Filter by Keyword" value="<?= e($keyword) ?>" onsearch="this.form.requestSubmit()">
                <button hidden type="submit">Filter</button>
            </div>
            <div class="lead-grid">
                <table>
                    <thead><tr><th>Date</th><th>Name</th><th>Title</th><?php if (!$hideRatings): ?><th>Overall Rating</th><?php endif; ?><th>Status</th><th aria-label="Actions"></th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $row):
                        $url = '?'.http_build_query(['view'=>(int)$row['review_id']] + $args);
                        $label = $statuses[$row['review_status']];
                    ?>
                        <tr>
                            <td><?= e(accountReviewDate($row['review_added'], 'd/m/Y')) ?></td>
                            <td title="<?= e($row['review_name']) ?>"><?= e($row['review_name']) ?></td>
                            <td><a href="<?= e($url) ?>"><?= e($row['review_title']) ?></a></td>
                            <?php if (!$hideRatings): ?><td><?= accountReviewStars((int)$row['rating_overall']) ?></td><?php endif; ?>
                            <td><span class="lead-badge" data-status="<?= e($label) ?>"><?= e($label) ?></span></td>
                            <td><a href="<?= e($url) ?>">View More</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php if (!$rows): ?><p class="review-empty">No reviews found.</p><?php endif; ?>
            </div>
            <div class="lead-footer">
                <span>Showing page <?= $page ?> of <?= $pages ?></span>
                <nav class="lead-pages" aria-label="Review pages">
                    <button name="page" value="<?= $page-1 ?>" <?= $page === 1 ? 'disabled' : '' ?>>Previous</button>
                    <?php for ($n=max(1,$page-2); $n<=min($pages,$page+2); $n++): ?>
                        <button name="page" value="<?= $n ?>" <?= $n === $page ? 'aria-current="page" disabled' : '' ?>><?= $n ?></button>
                    <?php endfor; ?>
                    <button name="page" value="<?= $page+1 ?>" <?= $page === $pages ? 'disabled' : '' ?>>Next</button>
                </nav>
            </div>
        </form>
    <?php endif; ?>
    </div>
</section>
<?php memberAccountFooter($config); ?>
