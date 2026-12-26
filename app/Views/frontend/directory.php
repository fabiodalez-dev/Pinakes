<?php
declare(strict_types=1);

use App\Services\CatalogDirectory;
use App\Support\ContributorRoles;

/**
 * @var string $directory
 * @var string $query
 * @var string $initial
 * @var int $page
 * @var list<array<string,mixed>> $items
 */
$tabs = CatalogDirectory::labels();
$title = $tabs[$directory];
$catalogPageStyles = true;
$alphabet = range('A', 'Z');
if (\App\Support\I18n::getLocale() === 'ru_RU') {
    $alphabet = array_merge(mb_str_split('АБВГДЕЁЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯ'), $alphabet);
} elseif (\App\Support\I18n::getLocale() === 'da_DK') {
    $alphabet = array_merge($alphabet, ['Æ', 'Ø', 'Å']);
}
$catalogLink = url(route_path('catalog'));
$seoCanonical = absoluteUrl(route_path('catalog')) . '?' . http_build_query(array_filter([
    'browse' => $directory, 'initial' => $initial, 'page' => $page > 1 ? $page : null,
]), '', '&', PHP_QUERY_RFC3986);
$hasMore = count($items) > CatalogDirectory::SIZE;
if ($hasMore) {
    array_pop($items);
}
$escape = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$href = static fn(array $overrides): string => $escape($catalogLink . '?' . http_build_query(array_filter(
    $overrides + ['browse' => $directory, 'initial' => $initial, 'name' => $query],
    static fn($value) => $value !== ''
), '', '&', PHP_QUERY_RFC3986));
ob_start();
?>
<div class="pk-wrap pk-dir">
    <nav class="pk-dir-nav" aria-label="<?= $escape(__('Catalogo')) ?>">
        <a href="<?= $escape($catalogLink) ?>"><?= $escape(__('Catalogo')) ?></a>
        <?php foreach ($tabs as $tab => $label): ?>
            <a href="<?= $href(['browse' => $tab, 'initial' => '', 'name' => '']) ?>" <?= $tab === $directory ? 'aria-current="page"' : '' ?>><?= $escape($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <div class="pk-page-head">
        <h1 class="pk-h1"><?= $escape($title) ?></h1>
        <form action="<?= $escape($catalogLink) ?>" method="get" role="search">
            <input type="hidden" name="browse" value="<?= $escape($directory) ?>">
            <input type="search" name="name" value="<?= $escape($query) ?>" maxlength="200" aria-label="<?= $escape($title) ?>" placeholder="<?= $escape(__('Cerca')) ?>">
            <button type="submit" class="pk-btn pk-btn--ghost"><?= $escape(__('Cerca')) ?></button>
        </form>
    </div>
    <div class="pk-dir-letters">
        <?php foreach (array_merge([''], $alphabet) as $letter): ?>
            <a href="<?= $href(['initial' => $letter]) ?>" <?= $letter === $initial ? 'aria-current="true"' : '' ?>><?= $escape($letter ?: __('Tutti')) ?></a>
        <?php endforeach; ?>
    </div>
    <?php if (!$items): ?>
        <p class="pk-lead"><?= $escape(__('Nessun risultato')) ?></p>
    <?php endif; ?>
    <div class="pk-dir-grid">
        <?php foreach ($items as $item):
            $label = (string) $item['label'];
            $link = $directory === 'series'
                ? $catalogLink . '?search=' . rawurlencode('series:' . $label)
                : url(route_path($directory === 'authors' ? 'author' : 'publisher') . '/' . (int) $item['id']);
            $photo = (string) ($item['photo'] ?? '');
            $src = '';
            if ($directory === 'authors' && str_starts_with($photo, '/uploads/')) {
                $src = url($photo);
            } elseif ($directory === 'publishers' && $photo !== '') {
                $src = 'data:image/png;base64,' . $photo;
            }
            $credits = $item['credits'] ? array_map([ContributorRoles::class, 'label'], explode(',', $item['credits'])) : [];
            $count = (int) $item['titles'];
            ?>
            <a class="pk-dir-entry" href="<?= $escape($link) ?>">
                <span class="pk-dir-icon pk-dir-<?= $escape($directory) ?>" aria-hidden="true">
                    <?php if ($src !== ''): ?><img alt="" src="<?= $escape($src) ?>" loading="lazy">
                    <?php else: ?><?= $escape(mb_strtoupper(mb_substr((string) $item['sort_name'], 0, 1))) ?><?php endif; ?>
                </span>
                <span><strong><?= $escape($label) ?></strong>
                    <small><?= $count ?> <?= $escape(__n('libro', 'libri', $count)) ?><?= $credits ? ' · ' . $escape(implode(', ', $credits)) : '' ?></small>
                </span>
                <i class="fas fa-angle-right" aria-hidden="true"></i>
            </a>
        <?php endforeach; ?>
    </div>
    <div class="pk-dir-nav">
        <?php if ($page > 1): ?><a rel="prev" href="<?= $href(['page' => $page - 1]) ?>"><?= $escape(__('Precedente')) ?></a><?php endif; ?>
        <?php if ($hasMore): ?><a rel="next" href="<?= $href(['page' => $page + 1]) ?>"><?= $escape(__('Successiva')) ?></a><?php endif; ?>
    </div>
</div>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
