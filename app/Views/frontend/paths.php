<?php
use App\Support\HtmlHelper;

if (!isset($all)) {
    throw new LogicException('Missing paths');
}
$current ??= null;
$title = $current['title'] ?? __('Percorsi tematici');
$catalogPageStyles = true;
$base = url(route_path('catalog')) . '?browse=paths';
$seoCanonical = absoluteUrl(route_path('catalog')) . '?browse=paths' . ($current ? '&path=' . (int) $current['id'] : '');
ob_start();
?>
<div class="pk-wrap pk-dir">
    <nav class="pk-dir-nav" aria-label="<?= HtmlHelper::e(__('Catalogo')) ?>">
        <a href="<?= htmlspecialchars(url(route_path('catalog')), ENT_QUOTES, 'UTF-8') ?>"><?= __('Catalogo') ?></a>
        <a href="<?= htmlspecialchars($base, ENT_QUOTES, 'UTF-8') ?>"><?= __('Percorsi tematici') ?></a>
    </nav>
    <div class="pk-page-head"><div class="pk-page-head__text">
        <h1 class="pk-h1"><?= HtmlHelper::e($title) ?></h1>
        <?php if (!empty($current['introduction'])): ?><p class="pk-lead"><?= nl2br(HtmlHelper::e($current['introduction'])) ?></p><?php endif ?>
    </div></div>
    <?php if ($current): ?>
        <div class="books-grid pk-grid pk-grid--catalog">
            <?php foreach ($current['entries'] as $book) {
                if ($book['_record_kind'] === 'article') {
                    include __DIR__ . '/partials/catalog-article-card.php';
                } else {
                    include __DIR__ . '/partials/pk-book-card.php';
                }
            } ?>
        </div>
    <?php else: ?>
        <div class="pk-dir-grid">
        <?php foreach ($all as $item): ?>
            <a class="pk-dir-entry" href="<?= htmlspecialchars($base . '&path=' . (int) $item['id'], ENT_QUOTES, 'UTF-8') ?>">
                <span><strong><?= HtmlHelper::e($item['title']) ?></strong><br><?= HtmlHelper::e(mb_strimwidth($item['introduction'], 0, 170, '…')) ?></span>
                <span aria-hidden="true">→</span>
            </a>
        <?php endforeach ?>
        </div>
    <?php endif ?>
    <?php if (!$all && empty($current['entries'])): ?><p><?= __('Nessun risultato') ?></p><?php endif ?>
</div>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
